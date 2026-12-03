<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RollbackCompatibilityGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $legacyBackend;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();

        $this->legacyBackend = storage_path('framework/testing/rollback-guard-'.bin2hex(random_bytes(6)));
        mkdir($this->legacyBackend, 0777, true);
        touch($this->legacyBackend.'/artisan');
    }

    protected function tearDown(): void
    {
        // Keep synthetic target files under the isolated QA storage receipt.
        // This suite never deletes files; all guard assertions remain unchanged.
        parent::tearDown();
    }

    public function test_current_policy_target_is_compatible_without_legacy_data_restrictions(): void
    {
        $booking = Booking::factory()->create();
        DB::table('bookings')->where('id', $booking->id)->update([
            'request_policy_version' => 2,
            'status' => 'cancelled_unavailable',
        ]);

        $this->rollbackGuard(base_path())
            ->expectsOutputToContain('supports the current booking request policy')
            ->assertSuccessful();
    }

    public function test_pristine_additive_schema_allows_a_legacy_target(): void
    {
        $this->rollbackGuard($this->legacyBackend)
            ->expectsOutputToContain('legacy rollback is compatible')
            ->assertSuccessful();
    }

    public function test_target_without_session_revocation_is_denied_after_password_reset(): void
    {
        User::factory()->create(['session_version' => 1]);
        $this->rollbackGuard($this->legacyBackend)
            ->expectsOutputToContain('restore sessions invalidated')->assertFailed();
        $this->rollbackGuard(base_path())->assertSuccessful();
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('incompatibleLegacyDataProvider')]
    public function test_legacy_target_is_rejected_after_current_generation_data_exists(string $table, array $attributes): void
    {
        if ($table === 'customers') {
            $record = Customer::factory()->create();
        } else {
            $record = Booking::factory()->create();
        }
        DB::table($table)->where('id', $record->id)->update($attributes);

        $this->rollbackGuard($this->legacyBackend)
            ->expectsOutputToContain('incompatible with current data')
            ->assertFailed();
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function incompatibleLegacyDataProvider(): iterable
    {
        yield 'request policy v2' => ['bookings', ['request_policy_version' => 2]];
        yield 'new terminal status' => ['bookings', ['status' => 'cancelled_unavailable']];
        yield 'financial detail' => ['bookings', ['prepayment_amount' => 1500, 'prepayment_currency' => 'THB']];
        yield 'booking-local detail' => ['bookings', ['details_version' => 2, 'contact_name' => 'Local contact']];
        yield 'persistent terms acceptance' => ['customers', ['terms_version' => '2026-10', 'terms_accepted_at' => '2026-10-18 00:00:00']];
    }

    public function test_unavailable_database_schema_denies_legacy_rollback(): void
    {
        Schema::drop('bookings');

        $this->rollbackGuard($this->legacyBackend)
            ->expectsOutputToContain('Security-generation schema inspection failed')
            ->assertFailed();
    }

    public function test_policy_filename_cannot_bypass_customer_or_reviewer_prohibition_and_guard_does_not_modify_data(): void
    {
        CustomerAccount::query()->create(['customer_id' => Customer::factory()->create()->id]);
        User::factory()->create(['role' => 'booking_reviewer']);
        $before = [DB::table('customer_accounts')->get()->toArray(), DB::table('admin_users')->get()->toArray()];

        foreach ([$this->policyTarget(), base_path()] as $target) {
            $this->rollbackGuard($target)->expectsOutputToContain('Code rollback is prohibited')->assertFailed();
        }

        $this->assertEquals($before, [DB::table('customer_accounts')->get()->toArray(), DB::table('admin_users')->get()->toArray()]);
    }

    public function test_inactive_revoked_customer_account_alone_prohibits_rollback(): void
    {
        CustomerAccount::query()->create(['customer_id' => Customer::factory()->create()->id, 'is_active' => false, 'session_version' => 4]);

        $this->rollbackGuard($this->policyTarget())->expectsOutputToContain('customer_accounts')->assertFailed();
    }

    public function test_inactive_booking_reviewer_alone_prohibits_rollback(): void
    {
        User::factory()->create(['role' => 'booking_reviewer', 'is_active' => false]);

        $this->rollbackGuard($this->policyTarget())->expectsOutputToContain('booking reviewers')->assertFailed();
    }

    #[DataProvider('independentAccountDataProvider')]
    public function test_independent_account_data_prohibits_rollback_even_with_empty_accounts(string $table): void
    {
        $attributes = match ($table) {
            'customer_account_identities' => ['customer_account_id' => 999, 'provider' => 'google', 'issuer' => 'https://synthetic.invalid', 'subject' => 'synthetic'],
            'customer_account_bookings' => ['customer_account_id' => 999, 'booking_id' => 999, 'source' => 'guest_session_claim'],
            'customer_auth_challenges' => ['state_hash' => str_repeat('a', 64), 'nonce_hash' => str_repeat('b', 64), 'session_hash' => str_repeat('c', 64), 'provider' => 'google', 'intent' => 'login', 'redirect_uri' => 'https://synthetic.invalid/callback', 'locale' => 'en', 'expires_at' => '2020-01-01 00:00:00', 'consumed_at' => '2020-01-01 00:00:00'],
            'website_booking_requests' => ['customer_account_id' => 999, 'owner_hash' => str_repeat('d', 64), 'idempotency_key' => 'synthetic', 'payload_hash' => str_repeat('e', 64), 'contact_channel' => 'phone'],
        };
        // SQLite-only synthetic corruption fixture: prove orphan rows are inspected
        // independently, rather than treating an empty parent table as safe.
        $this->assertSame('sqlite', DB::getDriverName());
        // RefreshDatabase wraps this fixture in a transaction that is rolled back;
        // defer the orphan constraint until that rollback, never a real commit.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table($table)->insert($attributes);
        $this->assertDatabaseCount('customer_accounts', 0);

        $this->rollbackGuard($this->policyTarget())->expectsOutputToContain('Code rollback is prohibited')->assertFailed();
        $this->assertDatabaseCount($table, 1);
    }

    public static function independentAccountDataProvider(): iterable
    {
        foreach (['customer_account_identities', 'customer_account_bookings', 'customer_auth_challenges', 'website_booking_requests'] as $table) {
            yield $table => [$table];
        }
    }

    public function test_unknown_administrator_role_fails_closed(): void
    {
        User::factory()->create(['role' => 'future_role']);

        $this->rollbackGuard($this->policyTarget())->expectsOutputToContain('Security-generation schema inspection failed')->assertFailed();
    }

    #[DataProvider('missingSecuritySchemaProvider')]
    public function test_missing_security_schema_fails_closed_for_policy_target(string $table, ?string $column): void
    {
        if ($column === null) {
            Schema::drop($table);
        } elseif ($table === 'website_booking_requests') {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropUnique('customer_account_booking_request_key_unique');
                $blueprint->dropConstrainedForeignId('customer_account_id');
            });
        } else {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
        }

        $this->rollbackGuard($this->policyTarget())->expectsOutputToContain('Security-generation schema inspection failed')->assertFailed();
    }

    public static function missingSecuritySchemaProvider(): iterable
    {
        yield 'core bookings' => ['bookings', null];
        yield 'admin role' => ['admin_users', 'role'];
        yield 'account table' => ['customer_accounts', null];
        yield 'identity table' => ['customer_account_identities', null];
        yield 'ownership table' => ['customer_account_bookings', null];
        yield 'challenge table' => ['customer_auth_challenges', null];
        yield 'request account column' => ['website_booking_requests', 'customer_account_id'];
        yield 'account revocation column' => ['customer_accounts', 'session_version'];
        yield 'migration history' => ['migrations', null];
    }

    public function test_database_inspection_exception_fails_closed_for_policy_target(): void
    {
        Schema::shouldReceive('hasColumn')->with('admin_users', 'session_version')->once()->andReturn(false);
        Schema::shouldReceive('hasColumn')->with('bookings', 'status')->once()->andThrow(new \RuntimeException('Synthetic schema inspection failure'));

        $this->rollbackGuard($this->policyTarget())->expectsOutputToContain('Security-generation schema inspection failed')->assertFailed();
    }

    public function test_fully_pre_account_schema_retains_legacy_compatibility(): void
    {
        $this->removeSyntheticAccountSchema();
        DB::table('migrations')->where('migration', '2026_11_04_000003_create_customer_accounts')->delete();

        $this->rollbackGuard($this->legacyBackend)->assertSuccessful();
        $this->rollbackGuard($this->policyTarget())->assertSuccessful();
    }

    public function test_entirely_missing_account_schema_is_not_pre_migration_when_recorded_applied(): void
    {
        $this->removeSyntheticAccountSchema();

        $this->rollbackGuard($this->policyTarget())->expectsOutputToContain('Security-generation schema inspection failed')->assertFailed();
    }

    public function test_account_schema_without_completed_migration_record_fails_closed(): void
    {
        DB::table('migrations')->where('migration', '2026_11_04_000003_create_customer_accounts')->delete();

        $this->rollbackGuard($this->policyTarget())->expectsOutputToContain('Security-generation schema inspection failed')->assertFailed();
    }

    private function removeSyntheticAccountSchema(): void
    {
        Schema::table('website_booking_requests', function (Blueprint $table): void {
            $table->dropUnique('customer_account_booking_request_key_unique');
            $table->dropConstrainedForeignId('customer_account_id');
        });
        foreach (['customer_auth_challenges', 'customer_account_bookings', 'customer_account_identities', 'customer_accounts'] as $table) {
            Schema::drop($table);
        }
    }

    public function test_policy_target_does_not_bypass_session_revocation_guard(): void
    {
        User::factory()->create(['session_version' => 1]);

        $this->rollbackGuard($this->policyTarget())->expectsOutputToContain('restore sessions invalidated')->assertFailed();
    }

    public function test_missing_or_uninspectable_target_is_denied(): void
    {
        $this->rollbackGuard($this->legacyBackend.'/absent')->expectsOutputToContain('cannot be inspected')->assertFailed();
        $this->rollbackGuard(dirname($this->legacyBackend))->expectsOutputToContain('cannot be inspected')->assertFailed();
    }

    private function policyTarget(): string
    {
        $directory = $this->legacyBackend.'/app/Domain/Bookings/Services';
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
            // Deliberately non-executable: the guard must never load target code.
            file_put_contents($directory.'/PendingRequestPolicy.php', 'not a capability declaration');
        }

        return $this->legacyBackend;
    }

    private function rollbackGuard(string $targetBackend): PendingCommand
    {
        $command = $this->artisan('operations:rollback-guard', ['target_backend' => $targetBackend]);
        if (! $command instanceof PendingCommand) {
            self::fail('The rollback guard did not return a pending Artisan command.');
        }

        return $command;
    }
}
