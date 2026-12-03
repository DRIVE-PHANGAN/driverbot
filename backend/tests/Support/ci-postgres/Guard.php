<?php

declare(strict_types=1);
use Illuminate\Container\Container;

/** CI adaptation of the retained Nov 6 C06 race boundary: disposable service only. */
final class C06PgGuard
{
    public const SOURCE = __DIR__.'/../../..';

    public static function same(string $left, string $right): bool
    {
        return realpath($left) !== false && realpath($left) === realpath($right);
    }

    public static function run(): string
    {
        $run = (string) getenv('C06_PG_RUN');
        $parent = realpath(self::SOURCE.'/storage/framework/testing');
        if ($parent === false || ! preg_match('~^'.preg_quote($parent, '~').'/pg-ci-[a-f0-9]{12}$~D', $run)
            || realpath($run) !== $run || is_link($run)) {
            throw new RuntimeException('An allocated repository-local CI evidence directory is required.');
        }

        return $run;
    }

    public static function assertEnvironment(): array
    {
        if (PHP_SAPI !== 'cli' || ! in_array('pgsql', PDO::getAvailableDrivers(), true)
            || getenv('GITHUB_ACTIONS') !== 'true' || getenv('PHANGAN_DISPOSABLE_PG') !== 'actions-service-v1') {
            throw new RuntimeException('Only the disposable Actions PostgreSQL service is allowed.');
        }
        $run = self::run();
        $raw = file_get_contents($run.'/identity.json', false, null, 0, 8193);
        if (! is_string($raw) || strlen($raw) > 8192) {
            throw new RuntimeException('A bounded CI identity receipt is required.');
        }
        $id = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        $suffix = substr($run, -12);
        if (($id['database'] ?? null) !== 'phangan_validation_'.$suffix.'_test' || ($id['role'] ?? null) !== 'phangan_validation_'.$suffix.'_test'
            || ! preg_match('/^[a-f0-9]{64}$/D', $id['token'] ?? '') || ($id['run'] ?? null) !== $run) {
            throw new RuntimeException('CI identity receipt does not match its allocated run.');
        }
        $expected = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '5432',
            'DB_DATABASE' => $id['database'], 'DB_USERNAME' => $id['role'], 'DB_PASSWORD' => $id['token'],
            'DB_URL' => '', 'DATABASE_URL' => '', 'DB_SSLMODE' => 'disable', 'C06_PG_PORT' => '5432',
            'C06_PG_DATABASE' => $id['database'], 'C06_PG_ROLE' => $id['role'], 'C06_PG_PASSWORD' => $id['token'],
            'C06_PG_WORKER_BOOTSTRAP' => __DIR__.'/bootstrap.php'];
        foreach ($expected as $key => $value) {
            if ((string) getenv($key) !== $value) {
                throw new RuntimeException('Unsafe disposable PostgreSQL environment key: '.$key);
            }
        }
        if (! in_array(getenv('C06_PG_ROLE_KIND'), ['parent', 'worker'], true)) {
            throw new RuntimeException('An explicit parent/worker role is required.');
        }

        return $id;
    }

    public static function assertDatabase(): array
    {
        $id = self::assertEnvironment();
        $pdo = new PDO('pgsql:host=127.0.0.1;port=5432;dbname='.$id['database'].';sslmode=disable;connect_timeout=3',
            $id['role'], $id['token'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $row = $pdo->query("SELECT current_database() db, current_user usr, current_setting('port') port,
            r.rolsuper, r.rolcreatedb, r.rolcreaterole, (SELECT token FROM ci_guard.identity) token
            FROM pg_roles r WHERE rolname=current_user")->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row) || $row['db'] !== $id['database'] || $row['usr'] !== $id['role'] || $row['port'] !== '5432'
            || $row['rolsuper'] || $row['rolcreatedb'] || $row['rolcreaterole'] || ! hash_equals($id['token'], $row['token'])) {
            throw new RuntimeException('Independent SQL identity or restricted role check failed.');
        }
        if (class_exists(Container::class, false)) {
            $container = Container::getInstance();
            if ($container->bound('config')) {
                $config = $container->make('config');
                foreach (['database.default' => 'pgsql', 'database.connections.pgsql.host' => '127.0.0.1',
                    'database.connections.pgsql.port' => '5432', 'database.connections.pgsql.database' => $id['database'],
                    'database.connections.pgsql.username' => $id['role'], 'database.connections.pgsql.password' => $id['token']] as $key => $value) {
                    if ((string) $config->get($key) !== $value) {
                        throw new RuntimeException('Effective disposable PostgreSQL configuration mismatch: '.$key);
                    }
                }
                if ($config->get('database.connections.pgsql.url')) {
                    throw new RuntimeException('Database URLs are forbidden in isolated race tests.');
                }
            }
        }

        return $id;
    }

    public static function processDirectory(): string
    {
        $run = self::run();
        $directory = getenv('C06_PG_ROLE_KIND') === 'parent' ? $run.'/parent' : (string) getenv('C06_PG_PROCESS_DIRECTORY');
        if (($directory !== $run.'/parent' && ! preg_match('~^'.preg_quote($run, '~').'/processes/[a-f0-9]{24}$~D', $directory))
            || realpath($directory) !== $directory || is_link($directory)) {
            throw new RuntimeException('An owned CI process directory is required.');
        }

        return $directory;
    }
}
