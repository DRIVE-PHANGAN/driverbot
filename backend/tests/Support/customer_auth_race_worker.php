<?php

declare(strict_types=1);

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Domain\CustomerAuth\Services\CustomerIdentityService;
use App\Domain\CustomerAuth\Services\CustomerOidcFlow;
use App\Domain\CustomerAuth\Services\OidcTransport;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$script, $mode, $subject, $barrier] = $argv;
if (! $app->environment('testing') || ! str_starts_with((string) config('database.connections.pgsql.database'), 'phangan_validation_')) {
    exit(2);
}
$delay = max(0, (int) (((float) $barrier - microtime(true)) * 1_000_000));
if ($delay > 0) {
    usleep($delay);
}
try {
    if ($mode === 'identity') {
        $account = $app->make(CustomerIdentityService::class)->resolve([
            'provider' => 'google', 'issuer' => 'https://accounts.google.com', 'subject' => $subject,
            'name' => 'Synthetic race account', 'email' => 'synthetic@example.invalid', 'phone_e164' => null,
        ], 'en');
        echo json_encode(['account_id' => $account->id], JSON_THROW_ON_ERROR);
    } else {
        $app->instance(OidcTransport::class, new class extends OidcTransport
        {
            public function token(string $provider, string $code, string $verifier, string $redirectUri): string
            {
                // No real HTTP/provider. Only the winner of state consumption reaches this boundary.
                throw new CustomerAuthException('synthetic_exchange_reached');
            }
        });
        $request = Request::create('https://rent.example.invalid/en/auth/google/callback', 'GET', [
            'state' => getenv('SYNTHETIC_AUTH_STATE'), 'code' => 'synthetic-code',
        ]);
        $session = new Store('synthetic-customer', new ArraySessionHandler(120));
        $session->setId((string) getenv('SYNTHETIC_AUTH_SESSION'));
        $session->start();
        $request->setLaravelSession($session);
        $app->make(CustomerOidcFlow::class)->complete($request, 'google', 'en');
        exit(3);
    }
} catch (CustomerAuthException $exception) {
    echo json_encode(['result' => $exception->errorCode], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class);
    exit(1);
}
