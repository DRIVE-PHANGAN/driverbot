<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerAccountIdentity;
use App\Models\CustomerAuthChallenge;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PostgresCustomerAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Customer account PostgreSQL constraints/races require pgsql.');
        }
        if (! app()->environment('testing') || ! str_starts_with((string) DB::connection()->getDatabaseName(), 'phangan_validation_')) {
            $this->markTestSkipped('Only an explicitly named phangan_validation_* synthetic database is allowed.');
        }
    }

    public function test_unique_identity_and_booking_ownership_are_database_constraints_not_profile_matching(): void
    {
        DB::beginTransaction();
        try {
            $first = CustomerAccount::query()->create(['customer_id' => Customer::factory()->create()->id]);
            $second = CustomerAccount::query()->create(['customer_id' => Customer::factory()->create()->id]);
            $identity = ['provider' => 'google', 'issuer' => 'https://accounts.google.com', 'subject' => 'synthetic-unique'];
            $first->identities()->create($identity);
            $this->assertUniqueViolation(fn () => $second->identities()->create($identity));
            $this->assertUniqueViolation(fn () => $first->identities()->create([...$identity, 'subject' => 'another-subject']));
            $this->assertUniqueViolation(fn () => $second->identities()->create([...$identity, 'provider' => 'unrecognized-provider']));
            $booking = Booking::factory()->create();
            DB::table('customer_account_bookings')->insert(['customer_account_id' => $first->id, 'booking_id' => $booking->id,
                'source' => 'guest_session_claim', 'created_at' => now(), 'updated_at' => now()]);
            $this->assertUniqueViolation(fn () => DB::table('customer_account_bookings')->insert([
                'customer_account_id' => $second->id, 'booking_id' => $booking->id, 'source' => 'guest_session_claim',
                'created_at' => now(), 'updated_at' => now()]));
            $key = (string) Str::uuid();
            $request = ['customer_account_id' => $first->id, 'owner_hash' => hash('sha256', 'one-owner'), 'idempotency_key' => $key,
                'payload_hash' => hash('sha256', 'payload'), 'contact_channel' => 'phone', 'created_at' => now(), 'updated_at' => now()];
            DB::table('website_booking_requests')->insert($request);
            $this->assertUniqueViolation(fn () => DB::table('website_booking_requests')->insert([...$request, 'owner_hash' => hash('sha256', 'other-owner')]));
            $this->assertSame(1, $first->identities()->count());
        } finally {
            DB::rollBack();
        }
    }

    public function test_parallel_first_logins_for_one_provider_subject_converge_to_one_account(): void
    {
        $subject = 'synthetic-race-'.Str::uuid();
        $before = CustomerAccount::query()->count();
        try {
            $barrier = (string) (microtime(true) + 0.7);
            $first = $this->worker('identity', $subject, $barrier);
            $second = $this->worker('identity', $subject, $barrier);
            $first->start();
            $second->start();
            $first->wait();
            $second->wait();
            $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
            $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());
            $left = json_decode(trim($first->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            $right = json_decode(trim($second->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($left['account_id'], $right['account_id']);
            $this->assertSame($before + 1, CustomerAccount::query()->count());
            $this->assertSame(1, CustomerAccountIdentity::query()->where('subject', $subject)->count());
        } finally {
            $identity = CustomerAccountIdentity::query()->where('subject', $subject)->first();
            if ($identity !== null) {
                $account = CustomerAccount::query()->findOrFail($identity->customer_account_id);
                $customerId = $account->customer_id;
                $identity->delete();
                $account->delete();
                Customer::query()->whereKey($customerId)->delete();
            }
        }
    }

    public function test_parallel_callbacks_consume_one_state_before_a_single_code_exchange(): void
    {
        $state = bin2hex(random_bytes(32));
        $session = Str::random(40);
        $challenge = CustomerAuthChallenge::query()->create([
            'state_hash' => hash('sha256', $state), 'nonce_hash' => hash('sha256', 'synthetic-nonce'),
            'session_hash' => hash_hmac('sha256', $session, (string) config('app.key')), 'provider' => 'google', 'intent' => 'login',
            'verifier' => 'synthetic-verifier', 'redirect_uri' => 'https://rent.example.invalid/en/auth/google/callback',
            'locale' => 'en', 'expires_at' => now()->addMinutes(5),
        ]);
        try {
            $barrier = (string) (microtime(true) + 0.7);
            $environment = ['SYNTHETIC_AUTH_STATE' => $state, 'SYNTHETIC_AUTH_SESSION' => $session];
            $first = $this->worker('consume', '', $barrier, $environment);
            $second = $this->worker('consume', '', $barrier, $environment);
            $first->start();
            $second->start();
            $first->wait();
            $second->wait();
            $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
            $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());
            $results = [json_decode(trim($first->getOutput()), true, flags: JSON_THROW_ON_ERROR)['result'],
                json_decode(trim($second->getOutput()), true, flags: JSON_THROW_ON_ERROR)['result']];
            sort($results);
            $this->assertSame(['customer_auth_failed', 'synthetic_exchange_reached'], $results);
            $this->assertNull($challenge->fresh()->verifier);
            $this->assertNotNull($challenge->fresh()->consumed_at);
        } finally {
            $challenge->delete();
        }
    }

    private function assertUniqueViolation(callable $operation): void
    {
        try {
            DB::transaction($operation);
            $this->fail('Expected a PostgreSQL constraint violation.');
        } catch (QueryException $exception) {
            $this->assertContains((string) $exception->getCode(), ['23505', '23514']);
        }
    }

    private function worker(string $mode, string $subject, string $barrier, array $extra = []): Process
    {
        $connection = config('database.connections.pgsql');

        return new Process([PHP_BINARY, base_path('tests/Support/customer_auth_race_worker.php'), $mode, $subject, $barrier], base_path(), [
            'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'APP_URL' => 'https://admin.example.invalid',
            'WEBSITE_URL' => 'https://rent.example.invalid', 'WEBSITE_ENABLED' => 'true',
            'WEBSITE_DOMAIN' => 'rent.example.invalid', 'WEBSITE_PREVIEW_MODE' => 'false', 'WEBSITE_DEMO' => 'false', 'WEBSITE_BLOCK_OUTBOUND' => 'true',
            'CUSTOMER_AUTH_ENABLED' => 'true', 'CUSTOMER_GOOGLE_ENABLED' => 'true',
            'CUSTOMER_GOOGLE_CLIENT_ID' => 'synthetic-client', 'CUSTOMER_GOOGLE_CLIENT_SECRET' => 'synthetic-secret',
            'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'], 'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'], 'DB_PASSWORD' => (string) $connection['password'],
            'DB_SEARCH_PATH' => (string) $connection['search_path'], 'DB_SSLMODE' => 'disable',
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', ...$extra,
        ], timeout: 20);
    }
}
