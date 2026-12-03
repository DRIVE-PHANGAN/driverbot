<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgresBookingReviewerRoleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Role CHECK requires isolated PostgreSQL validation.');
        }
        // Never insert fixtures into an arbitrary configured PostgreSQL database.
        if (! app()->environment('testing') || ! str_starts_with((string) DB::connection()->getDatabaseName(), 'phangan_validation_')) {
            $this->markTestSkipped('Only an explicitly named phangan_validation_* synthetic database is allowed.');
        }
    }

    public function test_additive_role_check_accepts_reviewer_without_updating_existing_owner(): void
    {
        DB::beginTransaction();
        try {
            $owner = User::factory()->create();
            $before = $owner->fresh()->getAttributes();
            $migration = require database_path('migrations/2026_11_04_000001_add_booking_reviewer_role.php');
            $migration->up();
            $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
            $this->assertSame('booking_reviewer', $reviewer->fresh()->role);
            // Compare the complete account without ever rendering credentials on failure.
            $this->assertSame(hash('sha256', serialize($before)), hash('sha256', serialize($owner->fresh()->getAttributes())));
            $constraint = DB::selectOne("SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conname = 'admin_users_role_check'");
            $this->assertStringContainsString('booking_reviewer', $constraint->definition);
        } finally {
            DB::rollBack();
        }
    }

    public function test_unknown_role_is_rejected_by_postgresql_not_only_application_code(): void
    {
        $this->expectException(QueryException::class);
        DB::transaction(fn () => User::factory()->create(['role' => 'unrecognized_role']));
    }
}
