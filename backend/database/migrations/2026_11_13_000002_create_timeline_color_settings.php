<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('timeline_color_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('colors');
            $table->unsignedInteger('revision')->default(0);
            $table->timestampsTz();
        });

        DB::table('timeline_color_settings')->insert(['id' => 1, 'colors' => '{}']);
    }

    public function down(): void
    {
        Schema::dropIfExists('timeline_color_settings');
    }
};
