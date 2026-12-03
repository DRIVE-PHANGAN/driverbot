<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class AssertRollbackCompatible extends Command
{
    protected $signature = 'operations:rollback-guard
        {target_backend : Absolute path to the backend directory of the rollback target}';

    protected $description = 'Fail closed when a legacy release cannot safely read the current booking data';

    public function handle(): int
    {
        $argument = $this->argument('target_backend');
        if (! is_string($argument) || trim($argument) === '') {
            $this->error('Rollback compatibility check requires a target backend directory.');

            return self::FAILURE;
        }

        $targetBackend = realpath($argument);
        if ($targetBackend === false || ! is_dir($targetBackend) || ! is_file($targetBackend.DIRECTORY_SEPARATOR.'artisan')) {
            $this->error('Rollback target backend cannot be inspected; rollback denied.');

            return self::FAILURE;
        }

        try {
            if (! is_file($targetBackend.'/app/Http/Middleware/EnsureAdminSessionVersion.php')
                && Schema::hasColumn('admin_users', 'session_version')
                && DB::table('admin_users')->where('session_version', '>', 0)->exists()) {
                $this->error('Rollback denied: target would restore sessions invalidated by Telegram password recovery.');

                return self::FAILURE;
            }
        } catch (Throwable) {
            $this->error('Session compatibility inspection failed; rollback denied.');

            return self::FAILURE;
        }

        try {
            $securityReasons = $this->securityGenerationReasons();
        } catch (Throwable) {
            $this->error('Security-generation schema inspection failed; rollback denied.');

            return self::FAILURE;
        }

        if ($securityReasons !== []) {
            // A policy filename cannot prove account ownership, session isolation or
            // reviewer authorization. Until an audited compatibility protocol exists,
            // this generation permits forward fixes only, even for a current-code target.
            $this->error('Rollback denied: customer/reviewer security-generation data exists ('.implode(', ', $securityReasons).'). Code rollback is prohibited; use a reviewed forward fix.');

            return self::FAILURE;
        }

        try {
            if ($this->googleCalendarGenerationExists()) {
                $this->error('Rollback denied: persisted Google Calendar intent/outbox/verification data exists. Use a reviewed forward fix.');

                return self::FAILURE;
            }
        } catch (Throwable) {
            $this->error('Google Calendar schema/migration compatibility inspection failed; rollback denied.');

            return self::FAILURE;
        }

        try {
            // A filename in the rollback target cannot prove support for immutable
            // calendar authority, extension agreements or physical handover intervals.
            if (! Schema::hasTable('audit_logs') || ! Schema::hasColumns('audit_logs', ['id', 'action', 'subject_type', 'subject_id', 'old_values', 'new_values', 'created_at'])) {
                throw new \RuntimeException('Pricing activation history cannot be inspected.');
            }
            $calendarActivated = DB::table('audit_logs')->where('action', 'pricing_calendar.global_activated')->exists();
            $generationData = $this->intervalGenerationExists();
            $handover = DB::table('vehicle_occupancies as first')->join('vehicle_occupancies as second', function ($join): void {
                $join->on('first.vehicle_id', '=', 'second.vehicle_id')->whereColumn('first.id', '<', 'second.id');
            })->where('first.blocks_availability', true)->where('second.blocks_availability', true)
                ->whereColumn('first.starts_on', '<=', 'second.ends_on')->whereColumn('first.ends_on', '>=', 'second.starts_on')->exists();
            if ($calendarActivated || $generationData || $handover) {
                $this->error('Rollback denied: global pricing authority or historical/extension/same-day handover data exists. Use a reviewed forward fix.');

                return self::FAILURE;
            }
        } catch (Throwable) {
            $this->error('Pricing/interval generation inspection failed; rollback denied.');

            return self::FAILURE;
        }

        if (is_file($targetBackend.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Domain'.DIRECTORY_SEPARATOR.'Bookings'.DIRECTORY_SEPARATOR.'Services'.DIRECTORY_SEPARATOR.'PendingRequestPolicy.php')) {
            $this->info('Rollback target supports the current booking request policy.');

            return self::SUCCESS;
        }

        try {
            $reasons = $this->legacyIncompatibilityReasons();
        } catch (Throwable) {
            $this->error('Database compatibility inspection failed; rollback to the legacy release is denied.');

            return self::FAILURE;
        }

        if ($reasons !== []) {
            $this->error('Rollback to the legacy release is incompatible with current data: '.implode(', ', $reasons).'.');

            return self::FAILURE;
        }

        $this->info('No current-generation booking data was found; legacy rollback is compatible.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function securityGenerationReasons(): array
    {
        if (! Schema::hasColumn('bookings', 'status') || ! Schema::hasColumn('admin_users', 'role')) {
            throw new \RuntimeException('Core booking/admin schema is unavailable.');
        }

        if (DB::table('admin_users')->whereNull('role')->orWhereNotIn('role', ['full_admin', 'booking_reviewer'])->exists()) {
            throw new \RuntimeException('Unknown administrator role.');
        }

        $reasons = [];
        if (DB::table('admin_users')->where('role', 'booking_reviewer')->exists()) {
            $reasons[] = 'booking reviewers';
        }

        $accountSchema = [
            'customer_accounts' => ['id', 'customer_id', 'is_active', 'session_version'],
            'customer_account_identities' => ['id', 'customer_account_id', 'provider', 'issuer', 'subject'],
            'customer_account_bookings' => ['id', 'customer_account_id', 'booking_id'],
            'customer_auth_challenges' => ['id', 'customer_account_id', 'account_session_version', 'session_hash', 'state_hash'],
        ];
        $presentTables = array_filter(array_keys($accountSchema), fn (string $table): bool => Schema::hasTable($table));
        $accountRequestColumn = Schema::hasColumn('website_booking_requests', 'customer_account_id');
        if (! Schema::hasColumn('migrations', 'migration')) {
            throw new \RuntimeException('Migration history is unavailable.');
        }
        $accountMigrationApplied = DB::table('migrations')
            ->where('migration', '2026_11_04_000003_create_customer_accounts')->exists();

        // A genuinely pre-account database has none of these additive objects.
        // A partially applied/damaged schema is not evidence that account data is absent.
        if ($presentTables === [] && ! $accountRequestColumn && ! $accountMigrationApplied) {
            return $reasons;
        }
        if (count($presentTables) !== count($accountSchema) || ! $accountRequestColumn || ! $accountMigrationApplied) {
            throw new \RuntimeException('Incomplete customer-account schema.');
        }

        foreach ($accountSchema as $table => $columns) {
            if (! Schema::hasColumns($table, $columns)) {
                throw new \RuntimeException('Incomplete customer-account table.');
            }
            // Inspect every table independently, including orphaned links and
            // consumed/expired challenges; do not infer absence from an empty account table.
            if (DB::table($table)->exists()) {
                $reasons[] = $table;
            }
        }
        if (DB::table('website_booking_requests')->whereNotNull('customer_account_id')->exists()) {
            $reasons[] = 'account-owned website requests';
        }

        return $reasons;
    }

    private function intervalGenerationExists(): bool
    {
        $applied = DB::table('migrations')->where('migration', '2026_11_06_000001_booking_intervals_history_and_extensions')->exists();
        $schema = [
            'bookings' => ['historical_entry', 'historical_recorded_at'],
            'vehicle_occupancies' => ['starts_at', 'ends_at', 'interval_precision'],
            'booking_extensions' => ['id', 'booking_id', 'idempotency_key', 'request_hash', 'base_price_snapshot_id',
                'result_price_snapshot_id', 'previous_ends_on', 'previous_return_time', 'ends_on', 'return_time',
                'surcharge', 'reason', 'actor_admin_id', 'actor_name', 'created_at', 'updated_at'],
        ];
        $present = Schema::hasTable('booking_extensions');
        foreach ($schema as $table => $columns) {
            foreach ($columns as $column) {
                if (($table !== 'booking_extensions' || $present) && Schema::hasColumn($table, $column)) {
                    $present = true;
                }
            }
        }
        // Inspect snapshots independently: a damaged/missing ledger does not
        // establish that its extension price generation has never been used.
        $extensionSnapshot = DB::table('booking_price_snapshots')->where('pricing_source', 'extension')->exists();
        if (! $present && ! $applied) {
            return $extensionSnapshot;
        }
        if (! $applied) {
            throw new \RuntimeException('Interval-generation objects exist without the migration record.');
        }
        foreach ($schema as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                throw new \RuntimeException('Incomplete interval/extension generation.');
            }
        }

        return $extensionSnapshot || DB::table('booking_extensions')->exists()
            || DB::table('bookings')->where('historical_entry', true)->exists();
    }

    private function googleCalendarGenerationExists(): bool
    {
        $schema = [
            'google_calendar_events' => ['id', 'booking_id', 'event_type', 'calendar_id', 'last_requested_revision', 'last_desired_fingerprint', 'last_remote_verified_at'],
            'google_calendar_outbox' => ['id', 'booking_id', 'event_type', 'operation', 'idempotency_key', 'status'],
            'google_calendar_reconciliations' => ['id', 'booking_id', 'event_type', 'requested_generation', 'completed_generation', 'uncertain_since', 'last_convergence_at'],
        ];
        $migrations = [
            '2026_11_05_000001_create_google_calendar_events_table',
            '2026_11_05_000002_create_google_calendar_outbox_table',
            '2026_11_05_000003_create_google_calendar_reconciliations_table',
            '2026_11_05_000004_add_google_calendar_convergence_tracking',
            '2026_11_05_000005_add_google_calendar_remote_verification',
        ];
        $present = array_filter(array_keys($schema), fn ($table) => Schema::hasTable($table));
        $applied = DB::table('migrations')->whereIn('migration', $migrations)->count();
        if ($present === [] && $applied === 0) {
            return false;
        }
        if (count($present) !== count($schema) || $applied !== count($migrations)) {
            throw new \RuntimeException('Partial Google Calendar migration generation.');
        }
        $data = false;
        foreach ($schema as $table => $columns) {
            if (! Schema::hasColumns($table, $columns)) {
                throw new \RuntimeException('Incomplete Google Calendar schema.');
            }
            $data = DB::table($table)->exists() || $data;
        }

        return $data;
    }

    /** @return list<string> */
    private function legacyIncompatibilityReasons(): array
    {
        if (! Schema::hasTable('bookings') || ! Schema::hasColumn('bookings', 'status')) {
            throw new \RuntimeException('Bookings schema is unavailable.');
        }

        $reasons = [];
        if (DB::table('bookings')->where('status', 'cancelled_unavailable')->exists()) {
            $reasons[] = 'cancelled_unavailable bookings exist';
        }

        if ($this->bookingDataExists('request_policy_version', fn (Builder $query): Builder => $query->where('request_policy_version', '>=', 2))) {
            $reasons[] = 'request policy v2 bookings exist';
        }

        if ($this->bookingDataExists('details_version', fn (Builder $query): Builder => $query->where('details_version', '>', 1))
            || $this->anyBookingColumnHasValue(['contact_name', 'contact_phone', 'contact_telegram'])) {
            $reasons[] = 'booking-local contact or detail changes exist';
        }

        if ($this->anyBookingColumnHasValue([
            'prepayment_amount',
            'prepayment_currency',
            'prepayment_received_at',
            'prepayment_received_by_admin_id',
            'deposit_amount',
            'deposit_currency',
            'deposit_received_at',
            'deposit_received_by_admin_id',
        ])) {
            $reasons[] = 'prepayment or deposit data exists';
        }

        if (Schema::hasTable('customers') && $this->anyColumnHasValue('customers', ['terms_version', 'terms_accepted_at'])) {
            $reasons[] = 'versioned customer terms acceptance exists';
        }

        return $reasons;
    }

    /** @param callable(Builder): Builder $constraint */
    private function bookingDataExists(string $column, callable $constraint): bool
    {
        if (! Schema::hasColumn('bookings', $column)) {
            return false;
        }

        return $constraint(DB::table('bookings'))->exists();
    }

    /** @param list<string> $columns */
    private function anyBookingColumnHasValue(array $columns): bool
    {
        return $this->anyColumnHasValue('bookings', $columns);
    }

    /** @param list<string> $columns */
    private function anyColumnHasValue(string $table, array $columns): bool
    {
        $present = array_values(array_filter(
            $columns,
            fn (string $column): bool => Schema::hasColumn($table, $column),
        ));
        if ($present === []) {
            return false;
        }

        return DB::table($table)
            ->where(function (Builder $query) use ($present): void {
                foreach ($present as $column) {
                    $query->orWhereNotNull($column);
                }
            })
            ->exists();
    }
}
