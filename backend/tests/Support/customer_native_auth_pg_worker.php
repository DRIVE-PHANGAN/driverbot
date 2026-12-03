<?php

declare(strict_types=1);

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Domain\CustomerAuth\Services\CustomerBotLogin;
use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use App\Domain\Integrations\Bot\Services\TelegramCustomerService;
use App\Models\CustomerAccount;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

if (getenv('CUSTOMER_AUTH_PG_RACE') !== 'isolated-native-auth'
    || getenv('DB_DATABASE') !== 'phangan_auth_native_race_test'
    || getenv('DB_USERNAME') !== 'phangan_auth_native_race_test') {
    fwrite(STDERR, "Dedicated native auth PostgreSQL test opt-in required.\n");
    exit(2);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->useEnvironmentPath(__DIR__.'/no-environment-files');
if ($app->configurationIsCached()) {
    fwrite(STDERR, "Native auth PG worker refuses cached configuration.\n");
    exit(2);
}
$app->make(Kernel::class)->bootstrap();

try {
    $identity = DB::selectOne('SELECT current_database() AS database, current_user AS role, pg_backend_pid() AS pid');
    $role = DB::selectOne('SELECT rolsuper, rolcreatedb, rolcreaterole FROM pg_roles WHERE rolname = current_user');
    if (! $app->environment('testing') || DB::getDriverName() !== 'pgsql'
        || $identity->database !== 'phangan_auth_native_race_test' || $identity->role !== 'phangan_auth_native_race_test'
        || $role->rolsuper || $role->rolcreatedb || $role->rolcreaterole) {
        throw new RuntimeException('Dedicated unprivileged test database and role required.');
    }
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    // The domain's safe-mail gate is enabled only with all real transports replaced above.
    config(['app.url' => 'https://admin.example.invalid', 'website.url' => 'https://rent.example.invalid',
        'website.enabled' => true, 'website.domain' => 'rent.example.invalid', 'website.preview.enabled' => false,
        'website.demo' => false, 'website.block_outbound' => false, 'customer_auth.enabled' => true,
        'customer_auth.email.enabled' => true, 'customer_auth.email.delivery_ready' => true,
        'customer_auth.bot.enabled' => true, 'customer_auth.bot.username' => 'SyntheticFixtureBot',
        'mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp'], 'hashing.bcrypt.rounds' => 4]);
    $input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    DB::statement("SET lock_timeout = '25s'");
    DB::statement("SET statement_timeout = '35s'");
    DB::select("SELECT set_config('application_name', ?, false)", [$input['label']]);
    $request = Request::create('https://rent.example.invalid/en/account', 'POST');
    $session = new Store('synthetic-native-auth', new ArraySessionHandler(120));
    $session->setId($input['session'] ?? str_repeat('s', 40));
    $session->start();
    $request->setLaravelSession($session);
    $app->instance('request', $request);
    $app->instance('session.store', $session);
    Auth::forgetGuards();
    if (isset($input['account_id'])) {
        $account = CustomerAccount::query()->findOrFail($input['account_id']);
        Auth::guard('customer_web')->setUser($account);
        $session->put('customer_session_version', $input['session_version']);
    }
    if (isset($input['challenge_hash'])) {
        $session->put('customer_bot_challenge_hash', $input['challenge_hash']);
    }
    $extra = [];
    switch ($input['mode']) {
        case 'password':
            $app->make(CustomerEmailAuth::class)->choosePassword($request, $input['token'], $input['password']);
            break;
        case 'login':
            $app->make(CustomerEmailAuth::class)->login($request, $input['email'], $input['password']);
            break;
        case 'issue':
            $app->make(CustomerEmailAuth::class)->issue($request, $input['email'], 'reset', 'en');
            break;
        case 'bot':
            $app->make(CustomerBotLogin::class)->consume($request);
            $extra = ['account_id' => Auth::guard('customer_web')->id(), 'session_version' => $session->get('customer_session_version')];
            break;
        case 'sync':
            $customer = $app->make(TelegramCustomerService::class)->sync(['telegram_id' => $input['actor'], 'locale' => 'en']);
            $extra = ['customer_id' => $customer->id];
            break;
        default:
            throw new RuntimeException('Unsupported synthetic race mode.');
    }
    Http::assertNothingSent();
    Mail::assertNothingSent();
    echo json_encode(['result' => 'ok', 'pg_pid' => $identity->pid, ...$extra], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (CustomerAuthException $exception) {
    echo json_encode(['result' => $exception->errorCode, 'http_status' => $exception->httpStatus, 'pg_pid' => $identity->pid], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    // No SQL, DSN, password, token, email or provider payload in process output.
    fwrite(STDERR, 'Synthetic native auth worker stopped: '.$exception::class.PHP_EOL);
    exit(1);
}
