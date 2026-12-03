<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_text_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(0);
            $table->json('draft_content');
            $table->json('published_content');
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
        });

        DB::table('bot_text_settings')->insert([
            'id' => 1,
            'draft_content' => '{}',
            'published_content' => '{}',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_text_settings');
    }
};
