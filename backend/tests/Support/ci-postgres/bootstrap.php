<?php

declare(strict_types=1);

require_once __DIR__.'/Guard.php';
C06PgGuard::assertDatabase();
$directory = C06PgGuard::processDirectory();
foreach (['storage/framework/views', 'storage/framework/sessions', 'storage/framework/cache/data', 'storage/framework/testing', 'storage/logs', 'cache', 'empty-environment'] as $relative) {
    if (! is_dir($directory.'/'.$relative) && ! mkdir($directory.'/'.$relative, 0700, true)) {
        throw new RuntimeException('Cannot allocate isolated CI process storage.');
    }
}
$values = ['APP_BASE_PATH' => __DIR__.'/test-app', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('g', 32)),
    'APP_DEBUG' => 'false', 'APP_URL' => 'http://localhost', 'APP_CONFIG_CACHE' => $directory.'/config.not-present.php',
    'APP_ROUTES_CACHE' => $directory.'/routes.not-present.php', 'APP_PACKAGES_CACHE' => $directory.'/cache/packages.php',
    'APP_SERVICES_CACHE' => $directory.'/cache/services.php', 'APP_EVENTS_CACHE' => $directory.'/events.not-present.php',
    'LARAVEL_STORAGE_PATH' => $directory.'/storage', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array',
    'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'WEBSITE_BLOCK_OUTBOUND' => 'true',
    'CUSTOMER_AUTH_ENABLED' => 'false', 'CUSTOMER_GOOGLE_ENABLED' => 'false', 'CUSTOMER_TELEGRAM_ENABLED' => 'false',
    'TELEGRAM_BOT_TOKEN' => '', 'TELEGRAM_ADMIN_CHAT_ID' => '', 'GOOGLE_CALENDAR_ENABLED' => 'false',
    'GOOGLE_CALENDAR_DRIVER' => 'disabled', 'GOOGLE_CALENDAR_PICKUP_ID' => '', 'GOOGLE_CALENDAR_RETURN_ID' => '',
    'GOOGLE_CALENDAR_CREDENTIALS_PATH' => '', 'GOOGLE_CALENDAR_CREDENTIALS_JSON' => '', 'BCRYPT_ROUNDS' => '4'];
foreach ($values as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require_once C06PgGuard::SOURCE.'/vendor/autoload.php';
if (getenv('C06_PG_ROLE_KIND') === 'parent') {
    require_once __DIR__.'/DirectPhpProcess.php';
}
