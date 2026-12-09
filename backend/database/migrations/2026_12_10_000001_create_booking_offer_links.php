<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A link the team sends to a customer so they can confirm a booking prepared for them.
        // Only a hash of the secret is stored; the link itself is shown to the admin once.
        Schema::create('booking_offer_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('locale', 5);
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['booking_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_offer_links');
    }
};
