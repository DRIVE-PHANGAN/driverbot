<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row: the theme every visitor sees. Empty JSON means the built-in Drive Phangan look.
        Schema::create('website_theme_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('theme');
            $table->unsignedInteger('revision')->default(0);
            $table->timestampsTz();
        });
        DB::table('website_theme_settings')->insert(['id' => 1, 'theme' => '{}']);

        Schema::create('website_theme_presets', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 40);
            $table->json('theme');
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_theme_presets');
        Schema::dropIfExists('website_theme_settings');
    }
};
