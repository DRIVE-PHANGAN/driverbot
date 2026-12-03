<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_email_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_account_id')->unique()->constrained()->restrictOnDelete();
            $table->string('email', 254)->unique();
            $table->string('password');
            $table->timestampTz('verified_at');
            $table->timestampsTz();
        });
        Schema::create('customer_email_tokens', function (Blueprint $table): void {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->char('email_hash', 64)->index();
            $table->text('email_ciphertext');
            $table->string('purpose', 16);
            $table->string('locale', 2);
            $table->foreignId('customer_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('account_session_version')->nullable();
            $table->char('session_hash', 64)->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampsTz();
        });
        Schema::create('customer_auth_mail_outbox', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_email_token_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('token_ciphertext')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('next_attempt_at')->index();
            $table->timestampsTz();
        });
        Schema::create('customer_bot_login_challenges', function (Blueprint $table): void {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->char('session_hash', 64)->index();
            $table->char('confirmation_code', 6);
            $table->string('intent', 16);
            $table->string('locale', 2);
            $table->foreignId('customer_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('account_session_version')->nullable();
            $table->string('telegram_user_id', 20)->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampsTz();
        });
        // Bot API identity is deliberately separate from the OIDC telegram namespace.
        Schema::create('customer_bot_account_identities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_account_id')->unique()->constrained()->restrictOnDelete();
            $table->string('telegram_user_id', 20)->unique();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        if (DB::table('customer_email_credentials')->exists()
            || DB::table('customer_bot_account_identities')->exists()) {
            throw new RuntimeException('Customer sign-in methods exist. Roll back runtime flags/code while retaining this additive schema.');
        }
        Schema::dropIfExists('customer_bot_account_identities');
        Schema::dropIfExists('customer_bot_login_challenges');
        Schema::dropIfExists('customer_auth_mail_outbox');
        Schema::dropIfExists('customer_email_tokens');
        Schema::dropIfExists('customer_email_credentials');
    }
};
