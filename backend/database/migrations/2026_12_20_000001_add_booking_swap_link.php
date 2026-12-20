<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A bike swap in the middle of a rental: the rental is split into a chain
        // of ordinary bookings (each with its own bike and dates, so availability,
        // the no-overlap guard and the timeline keep working) and every next piece
        // points to the piece it continues.
        Schema::table('bookings', function (Blueprint $table): void {
            $table->foreignId('swapped_from_booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->index('swapped_from_booking_id');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropIndex(['swapped_from_booking_id']);
            $table->dropConstrainedForeignId('swapped_from_booking_id');
        });
    }
};
