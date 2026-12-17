<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Additive: a new table that the previous release never reads.
        Schema::create('admin_trusted_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('admin_user_id')->constrained('admin_users')->cascadeOnDelete();
            $table->string('name', 120);
            // SHA-256 of the random device secret kept in the encrypted cookie; never the secret itself.
            $table->char('token_hash', 64)->unique();
            // A password hash of the 8-digit PIN; null when no PIN is set or it was turned off.
            $table->string('pin_hash')->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('pin_disabled_at')->nullable();
            // The account's session_version at enrolment: a password reset or "sign out everywhere" ends the trust.
            $table->unsignedInteger('session_version');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index('admin_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_trusted_devices');
    }
};
