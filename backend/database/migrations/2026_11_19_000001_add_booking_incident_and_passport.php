<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->boolean('passport_held_as_deposit')->default(false);
            $table->decimal('incident_amount_thb', 11, 2)->nullable();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE bookings ADD CONSTRAINT bookings_incident_amount_check CHECK (incident_amount_thb >= 0 AND incident_amount_thb <= 100000000)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE bookings IN ACCESS EXCLUSIVE MODE');
        }
        if (DB::table('bookings')->where('passport_held_as_deposit', true)->orWhereNotNull('incident_amount_thb')->exists()) {
            throw new RuntimeException('Rollback would discard saved passport or incident details. Use a reviewed forward fix.');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_incident_amount_check');
        }
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn(['passport_held_as_deposit', 'incident_amount_thb']));
    }
};
