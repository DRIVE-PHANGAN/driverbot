<?php

declare(strict_types=1);
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

C06PgGuard::assertDatabase();
Request::setTrustedHosts([]);
$directory = C06PgGuard::processDirectory();
$app = require C06PgGuard::SOURCE.'/bootstrap/app.php';
$app->useEnvironmentPath($directory.'/empty-environment');
$app->loadEnvironmentFrom('.env.not-present');
$app->useStoragePath($directory.'/storage');
$app->booted(function (): void {
    C06PgGuard::assertDatabase();
    if (! app()->environment('testing')) {
        throw new RuntimeException('Only a testing application is allowed.');
    }
    $http = new class extends Factory
    {
        protected function newPendingRequest()
        {
            return parent::newPendingRequest()->setHandler(static fn () => throw new RuntimeException('HTTP transport forbidden in CI PostgreSQL races.'));
        }
    };
    $http->preventStrayRequests();
    Http::swap($http);
});

return $app;
