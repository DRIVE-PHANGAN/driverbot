<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real independent PostgreSQL connections; never uses retained test transactions or production data. */
class PostgresCustomerNativeAuthConcurrencyTest extends TestCase
{
    private array $workers = [];

    private array $labels = [];

    protected function setUp(): void
    {
        if (getenv('CUSTOMER_AUTH_PG_RACE') !== 'isolated-native-auth') {
            $this->markTestSkipped('Explicit isolated native auth PostgreSQL race opt-in required.');
        }
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('pgsql', DB::getDriverName());
        $this->assertContains(config('database.connections.pgsql.host'), ['127.0.0.1', 'localhost', '/var/run/postgresql']);
        $identity = DB::selectOne('SELECT current_database() AS database, current_user AS role');
        $this->assertSame('phangan_auth_native_race_test', $identity->database);
        $this->assertSame('phangan_auth_native_race_test', $identity->role);
        $role = DB::selectOne('SELECT rolsuper, rolcreatedb, rolcreaterole FROM pg_roles WHERE rolname = current_user');
        $this->assertFalse((bool) $role->rolsuper);
        $this->assertFalse((bool) $role->rolcreatedb);
        $this->assertFalse((bool) $role->rolcreaterole);
        $this->assertSame(0, DB::transactionLevel());
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['hashing.bcrypt.rounds' => 4]);
        $this->workers = [];
        $this->labels = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        parent::tearDown();
    }

    public function test_parallel_registration_consumes_one_email_proof_and_creates_one_account(): void
    {
        $email = $this->email();
        $token = $this->emailToken($email, 'register');
        $gate = 'customer-email:'.$this->emailHash($email);
        DB::select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$gate]);
        try {
            $first = $this->worker(['mode' => 'password', 'token' => $token, 'password' => 'first synthetic passphrase']);
            $second = $this->worker(['mode' => 'password', 'token' => $token, 'password' => 'second synthetic passphrase']);
            $this->waitForLock($first, 'advisory');
            $this->waitForLock($second, 'advisory');
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$gate]);
        }
        $left = $this->workerResult($first);
        $right = $this->workerResult($second);
        $this->assertNotSame($left['pg_pid'], $right['pg_pid']);
        $results = [$left['result'], $right['result']];
        sort($results);
        $this->assertSame(['customer_auth_failed', 'ok'], $results);
        $this->assertSame(1, DB::table('customer_email_credentials')->where('email', $email)->count());
        $this->assertNotNull(DB::table('customer_email_tokens')->where('token_hash', hash('sha256', $token))->value('consumed_at'));
    }

    public function test_reset_serializes_old_password_login_and_new_issue_without_lock_order_deadlock(): void
    {
        $email = $this->email();
        $account = $this->credential($email);
        $token = $this->emailToken($email, 'reset');
        DB::beginTransaction();
        try {
            CustomerAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $reset = $this->worker(['mode' => 'password', 'token' => $token, 'password' => 'replacement synthetic passphrase']);
            $this->waitForLock($reset, 'transactionid');
            $login = $this->worker(['mode' => 'login', 'email' => $email, 'password' => 'original synthetic passphrase']);
            $issue = $this->worker(['mode' => 'issue', 'email' => $email]);
            $this->waitForLock($login, 'transactionid');
            $this->waitForLock($issue, 'advisory');
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $this->assertSame('ok', $this->workerResult($reset)['result']);
        $this->assertSame('customer_auth_failed', $this->workerResult($login)['result']);
        $this->assertSame('ok', $this->workerResult($issue)['result']);
        $this->assertSame(1, $account->fresh()->session_version);
        $this->assertTrue(Hash::check('replacement synthetic passphrase', DB::table('customer_email_credentials')->where('email', $email)->value('password')));
        $this->assertSame(1, DB::table('customer_email_tokens')->where('email_hash', $this->emailHash($email))->whereNull('consumed_at')->count());
    }

    public function test_bot_link_cannot_upgrade_a_browser_revoked_while_waiting_on_telegram_lock(): void
    {
        $account = $this->credential($this->email());
        $actor = $this->actor();
        $session = Str::random(40);
        $hash = $this->botChallenge($actor, $session, $account);
        $gate = 'telegram:'.$actor;
        DB::select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$gate]);
        try {
            $bot = $this->worker(['mode' => 'bot', 'account_id' => $account->id, 'session_version' => 0, 'session' => $session, 'challenge_hash' => $hash]);
            $this->waitForLock($bot, 'advisory');
            // Committed in this independent PG connection after the worker's current()/version check.
            CustomerAccount::query()->whereKey($account->id)->increment('session_version');
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$gate]);
        }
        $result = $this->workerResult($bot);
        $this->assertSame('customer_sign_in_required', $result['result']);
        $this->assertSame(401, $result['http_status']);
        $this->assertSame(1, $account->fresh()->session_version);
        $this->assertSame(0, DB::table('customer_bot_account_identities')->where('telegram_user_id', $actor)->count());
        $this->assertSame(0, DB::table('customer_identities')->where('provider', 'telegram')->where('external_id', $actor)->count());
        $this->assertNull(DB::table('customer_bot_login_challenges')->where('token_hash', $hash)->value('consumed_at'));
    }

    public function test_parallel_first_bot_logins_and_legacy_sync_converge_on_one_telegram_customer(): void
    {
        $actor = $this->actor();
        $firstSession = Str::random(40);
        $secondSession = Str::random(40);
        $firstHash = $this->botChallenge($actor, $firstSession);
        $secondHash = $this->botChallenge($actor, $secondSession);
        $beforeCustomers = Customer::query()->count();
        $beforeAccounts = CustomerAccount::query()->count();
        $gate = 'telegram:'.$actor;
        DB::select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$gate]);
        try {
            $first = $this->worker(['mode' => 'bot', 'session' => $firstSession, 'challenge_hash' => $firstHash]);
            $second = $this->worker(['mode' => 'bot', 'session' => $secondSession, 'challenge_hash' => $secondHash]);
            $sync = $this->worker(['mode' => 'sync', 'actor' => $actor]);
            $this->waitForLock($first, 'advisory');
            $this->waitForLock($second, 'advisory');
            $this->waitForLock($sync, 'advisory');
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$gate]);
        }
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);
        $legacy = $this->workerResult($sync);
        $this->assertSame(['ok', 'ok', 'ok'], [$one['result'], $two['result'], $legacy['result']]);
        $this->assertCount(3, array_unique([$one['pg_pid'], $two['pg_pid'], $legacy['pg_pid']]));
        $this->assertSame($one['account_id'], $two['account_id']);
        $this->assertSame($legacy['customer_id'], CustomerAccount::query()->findOrFail($one['account_id'])->customer_id);
        $this->assertSame($beforeCustomers + 1, Customer::query()->count());
        $this->assertSame($beforeAccounts + 1, CustomerAccount::query()->count());
        $this->assertSame(1, DB::table('customer_identities')->where('provider', 'telegram')->where('external_id', $actor)->count());
        $this->assertSame(1, DB::table('customer_bot_account_identities')->where('telegram_user_id', $actor)->count());
    }

    private function email(): string
    {
        return 'native-race-'.bin2hex(random_bytes(8)).'@example.invalid';
    }

    private function actor(): string
    {
        return (string) random_int(1000000000000, 8999999999999);
    }

    private function emailHash(string $email): string
    {
        return hash_hmac('sha256', $email, (string) config('app.key'));
    }

    private function credential(string $email): CustomerAccount
    {
        $customer = Customer::query()->create(['name' => 'Synthetic PG race only', 'locale' => 'en']);
        $account = CustomerAccount::query()->create(['customer_id' => $customer->id]);
        DB::table('customer_email_credentials')->insert(['customer_account_id' => $account->id, 'email' => $email,
            'password' => Hash::make('original synthetic passphrase'), 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $account;
    }

    private function emailToken(string $email, string $purpose): string
    {
        $token = bin2hex(random_bytes(32));
        DB::table('customer_email_tokens')->insert(['token_hash' => hash('sha256', $token), 'email_hash' => $this->emailHash($email),
            'email_ciphertext' => Crypt::encryptString($email), 'purpose' => $purpose, 'locale' => 'en',
            'expires_at' => now()->addMinutes(15), 'created_at' => now(), 'updated_at' => now()]);

        return $token;
    }

    private function botChallenge(string $actor, string $session, ?CustomerAccount $account = null): string
    {
        $hash = hash('sha256', random_bytes(32));
        DB::table('customer_bot_login_challenges')->insert(['token_hash' => $hash,
            'session_hash' => hash_hmac('sha256', $session, (string) config('app.key')), 'confirmation_code' => 'ABC123',
            'intent' => $account === null ? 'login' : 'link', 'locale' => 'en', 'customer_account_id' => $account?->id,
            'account_session_version' => $account?->session_version, 'telegram_user_id' => $actor, 'confirmed_at' => now(),
            'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now()]);

        return $hash;
    }

    private function worker(array $input): Process
    {
        $connection = config('database.connections.pgsql');
        $input['label'] = 'native-auth-race-'.bin2hex(random_bytes(8));
        $environment = ['CUSTOMER_AUTH_PG_RACE' => 'isolated-native-auth', 'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'),
            'APP_CONFIG_CACHE' => base_path('storage/framework/testing/native-auth-no-config.php'), 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
            'DB_HOST' => (string) $connection['host'], 'DB_PORT' => (string) $connection['port'], 'DB_DATABASE' => 'phangan_auth_native_race_test',
            'DB_USERNAME' => 'phangan_auth_native_race_test', 'DB_PASSWORD' => (string) $connection['password'], 'DB_SEARCH_PATH' => 'public', 'DB_SSLMODE' => 'disable',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'null', 'MAIL_MAILER' => 'array',
            'WEBSITE_BLOCK_OUTBOUND' => 'true', 'NIGHTWATCH_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'PULSE_ENABLED' => 'false'];
        $process = new Process([PHP_BINARY, base_path('tests/Support/customer_native_auth_pg_worker.php')], base_path(), $environment, timeout: 45);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        // The label is used only for observing this unprivileged role's own PG lock waits.
        $process->start();
        $this->labels[spl_object_id($process)] = $input['label'];
        $this->workers[] = $process;

        return $process;
    }

    private function waitForLock(Process $process, string $event): void
    {
        $deadline = microtime(true) + 12;
        do {
            // A test deliberately holds a row lock in its parent transaction;
            // refresh PG's statistics snapshot rather than polling a frozen view.
            DB::select('SELECT pg_stat_clear_snapshot()');
            $row = DB::selectOne('SELECT wait_event, pid FROM pg_stat_activity WHERE datname = current_database() AND application_name = ?', [$this->labels[spl_object_id($process)]]);
            if (($row->wait_event ?? null) === $event) {
                $this->assertNotSame((int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, (int) $row->pid);

                return;
            }
            if (! $process->isRunning()) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('Independent PG worker did not reach expected '.$event.' lock wait; observed '.($row->wait_event ?? 'none').'. '.$process->getErrorOutput().$process->getOutput());
    }

    private function workerResult(Process $process): array
    {
        $process->wait();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
    }
}
