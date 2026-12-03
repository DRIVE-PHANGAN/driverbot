<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', fn (Blueprint $table) => $table->text('incident_reason')->nullable());
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE bookings IN ACCESS EXCLUSIVE MODE');
        }
        if (DB::table('bookings')->whereNotNull('incident_reason')->exists()) {
            throw new RuntimeException('Rollback would discard saved incident reasons. Use a reviewed forward fix.');
        }
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn('incident_reason'));
    }
};
