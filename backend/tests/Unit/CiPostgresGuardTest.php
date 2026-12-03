<?php

declare(strict_types=1);

namespace Tests\Unit;

use C06PgGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../Support/ci-postgres/Guard.php';

final class CiPostgresGuardTest extends TestCase
{
    public function test_a_developer_environment_is_rejected_before_any_database_connection(): void
    {
        $before = getenv('GITHUB_ACTIONS');
        try {
            putenv('GITHUB_ACTIONS=false');
            $this->expectException(RuntimeException::class);
            C06PgGuard::assertEnvironment();
        } finally {
            $this->restore('GITHUB_ACTIONS', $before);
        }
    }

    public function test_an_arbitrary_existing_directory_cannot_be_a_disposable_run(): void
    {
        $before = getenv('C06_PG_RUN');
        try {
            putenv('C06_PG_RUN='.__DIR__);
            $this->expectException(RuntimeException::class);
            C06PgGuard::run();
        } finally {
            $this->restore('C06_PG_RUN', $before);
        }
    }

    public function test_a_missing_process_directory_is_rejected(): void
    {
        $before = getenv('C06_PG_RUN');
        try {
            putenv('C06_PG_RUN='.__DIR__.'/../storage/framework/testing/pg-ci-000000000000');
            $this->expectException(RuntimeException::class);
            C06PgGuard::processDirectory();
        } finally {
            $this->restore('C06_PG_RUN', $before);
        }
    }

    private function restore(string $key, string|false $before): void
    {
        putenv($before === false ? $key : $key.'='.$before);
    }
}
