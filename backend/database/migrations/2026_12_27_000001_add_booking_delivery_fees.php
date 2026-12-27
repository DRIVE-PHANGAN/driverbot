<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the customer pays for bringing the bike (at the start of the rental)
        // and for collecting it (at the end), in whole baht. Editable at any status,
        // also after completion, and counted as booking income in Finance.
        Schema::table('bookings', function (Blueprint $table): void {
            $table->unsignedInteger('delivery_start_fee_thb')->nullable();
            $table->unsignedInteger('delivery_finish_fee_thb')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE bookings ADD CONSTRAINT bookings_delivery_fees_check CHECK ((delivery_start_fee_thb IS NULL OR delivery_start_fee_thb <= 1000000) AND (delivery_finish_fee_thb IS NULL OR delivery_finish_fee_thb <= 1000000))');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE bookings DROP CONSTRAINT IF EXISTS bookings_delivery_fees_check');
        }

        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropColumn(['delivery_start_fee_thb', 'delivery_finish_fee_thb']);
        });
    }
};
