<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Additive, and the defaults keep every existing administrator exactly as before:
        // the previous release ignores both columns.
        Schema::table('admin_users', function (Blueprint $table): void {
            $table->boolean('can_delete_records')->default(true);
            $table->boolean('requires_two_factor')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('admin_users', function (Blueprint $table): void {
            $table->dropColumn(['can_delete_records', 'requires_two_factor']);
        });
    }
};
