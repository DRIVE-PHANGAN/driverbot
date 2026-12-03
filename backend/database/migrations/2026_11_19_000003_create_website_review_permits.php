<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_review_permits', function (Blueprint $table): void {
            $table->string('scope', 16);
            $table->string('period', 7);
            $table->unsignedInteger('used')->default(0);
            // Bounded random nonce hashes only: no IP, user ID, key or review data.
            $table->json('nonce_hashes');
            $table->timestampTz('updated_at');
            $table->primary(['scope', 'period']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE website_review_permits ADD CONSTRAINT website_review_permits_bounds CHECK (scope IN ('production','test') AND period ~ '^[0-9]{4}-[0-9]{2}$' AND used >= 0 AND used <= CASE WHEN scope='test' THEN 5 ELSE 895 END)");
        }
    }

    public function down(): void
    {
        if (DB::table('website_review_permits')->where('used', '>', 0)->exists()) {
            throw new RuntimeException('Monthly admission history must be retained; disable cards instead of resetting its counter.');
        }
        Schema::drop('website_review_permits');
    }
};
