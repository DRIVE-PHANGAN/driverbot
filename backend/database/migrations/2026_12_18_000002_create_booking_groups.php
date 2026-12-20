<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Several bikes for one customer on the same dates: each bike stays an
        // ordinary booking (so availability and the no-overlap guard keep working),
        // and the group ties them together for one offer link and one confirmation.
        Schema::create('booking_groups', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('bookings', function (Blueprint $table): void {
            $table->foreignId('booking_group_id')->nullable()->constrained('booking_groups')->nullOnDelete();
            $table->index('booking_group_id');
        });

        Schema::table('booking_offer_links', function (Blueprint $table): void {
            $table->foreignId('booking_group_id')->nullable()->constrained('booking_groups')->nullOnDelete();
            $table->index(['booking_group_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::table('booking_offer_links', function (Blueprint $table): void {
            $table->dropIndex(['booking_group_id', 'revoked_at']);
            $table->dropConstrainedForeignId('booking_group_id');
        });
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropIndex(['booking_group_id']);
            $table->dropConstrainedForeignId('booking_group_id');
        });
        Schema::dropIfExists('booking_groups');
    }
};
