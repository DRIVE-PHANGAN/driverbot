<?php

namespace Tests\Unit;

use App\Domain\CustomerAuth\Services\CustomerAuthReturn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CustomerAuthReturnTest extends TestCase
{
    #[DataProvider('unsafePaths')]
    public function test_rejects_external_private_and_auth_destinations(mixed $path): void
    {
        $this->assertNull((new CustomerAuthReturn)->safe($path));
    }

    public static function unsafePaths(): array
    {
        return array_map(fn ($path) => [$path], [null, [], '', '//evil.invalid/en', 'https://evil.invalid/en',
            'https://rent.example.invalid/en/book/1', '/\\evil.invalid/en', '/en/%2f%2fevil.invalid',
            '/en/%252f%252fevil.invalid', '/en/../admin', '/en/%2e%2e/admin', '/admin', '/en/admin',
            '/en/account/login', '/en/auth/google', '/en/auth/google/callback', '/en/account/telegram/poll',
            '/en/account/email/token/'.str_repeat('a', 64), "/en\r\nLocation:https://evil.invalid",
            '/en/book/1?x=%0d%0aLocation:evil', '/en/book/1?x=%5c', '/en/book/1#auth', '/en/book/1?x=with space']);
    }

    public function test_preserves_public_page_dates_and_filters_exactly(): void
    {
        $service = new CustomerAuthReturn;
        foreach (['/ru', '/en/', '/uk/account', '/ru/cars?sort=price&starts_on=2026-12-10&ends_on=2026-12-15',
            '/ru/vehicles/123-honda-click?starts_on=2026-12-10', '/en/book/23?starts_on=2026-12-10&ends_on=2026-12-15',
            '/en/requests/12345678-1234-1234-1234-123456789abc', '/uk/policies/terms'] as $path) {
            $this->assertSame($path, $service->safe($path));
        }
    }
}
