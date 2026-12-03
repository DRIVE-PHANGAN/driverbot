<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained('customers')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('session_version')->default(0);
            $table->timestampsTz();
        });
        Schema::create('customer_account_identities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_account_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('issuer', 128);
            $table->string('subject', 255);
            $table->string('email', 254)->nullable();
            $table->string('phone_e164', 20)->nullable();
            $table->timestampTz('phone_verified_at')->nullable();
            $table->timestampsTz();
            $table->unique(['provider', 'issuer', 'subject'], 'customer_account_identity_subject_unique');
            $table->unique(['customer_account_id', 'provider'], 'customer_account_provider_unique');
        });
        Schema::create('customer_account_bookings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('source', 32);
            $table->timestampsTz();
        });
        Schema::create('customer_auth_challenges', function (Blueprint $table): void {
            $table->id();
            $table->char('state_hash', 64)->unique();
            $table->char('nonce_hash', 64);
            $table->char('session_hash', 64)->index();
            $table->string('provider', 32);
            $table->string('intent', 16);
            $table->foreignId('customer_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('account_session_version')->nullable();
            $table->text('verifier')->nullable();
            $table->string('redirect_uri', 512);
            $table->string('locale', 2);
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampsTz();
        });
        Schema::table('website_booking_requests', function (Blueprint $table): void {
            $table->foreignId('customer_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['customer_account_id', 'idempotency_key'], 'customer_account_booking_request_key_unique');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE customer_account_identities ADD CONSTRAINT customer_account_identity_provider_check CHECK (provider IN ('google', 'telegram'))");
            DB::statement("ALTER TABLE customer_auth_challenges ADD CONSTRAINT customer_auth_challenge_provider_check CHECK (provider IN ('google', 'telegram'))");
            DB::statement("ALTER TABLE customer_auth_challenges ADD CONSTRAINT customer_auth_challenge_intent_check CHECK ((intent = 'login' AND customer_account_id IS NULL) OR (intent = 'link' AND customer_account_id IS NOT NULL AND account_session_version IS NOT NULL))");
            DB::statement("ALTER TABLE customer_account_bookings ADD CONSTRAINT customer_account_booking_source_check CHECK (source IN ('authenticated_create', 'guest_session_claim'))");
        }
    }

    public function down(): void
    {
        Schema::table('website_booking_requests', function (Blueprint $table): void {
            $table->dropUnique('customer_account_booking_request_key_unique');
            $table->dropConstrainedForeignId('customer_account_id');
        });
        Schema::dropIfExists('customer_auth_challenges');
        Schema::dropIfExists('customer_account_bookings');
        Schema::dropIfExists('customer_account_identities');
        Schema::dropIfExists('customer_accounts');
    }
};
