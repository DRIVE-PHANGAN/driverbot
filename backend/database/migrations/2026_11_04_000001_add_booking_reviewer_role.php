<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE admin_users DROP CONSTRAINT IF EXISTS admin_users_role_check');
            DB::statement("ALTER TABLE admin_users ADD CONSTRAINT admin_users_role_check CHECK (role IN ('full_admin', 'booking_reviewer'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // Deliberately fail rather than silently promote/delete existing reviewers.
            DB::statement('ALTER TABLE admin_users DROP CONSTRAINT IF EXISTS admin_users_role_check');
            DB::statement("ALTER TABLE admin_users ADD CONSTRAINT admin_users_role_check CHECK (role IN ('full_admin'))");
        }
    }
};
