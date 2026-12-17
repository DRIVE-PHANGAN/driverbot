<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row: the design pictures the owner replaced and the footer picture of each page.
        // Empty JSON means every picture is the built-in file in public/website/images/v2.
        Schema::create('website_design_images', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('slots');
            $table->json('footer');
            $table->unsignedInteger('revision')->default(0);
            $table->timestampsTz();
        });
        DB::table('website_design_images')->insert(['id' => 1, 'slots' => '{}', 'footer' => '{}']);
    }

    public function down(): void
    {
        Schema::dropIfExists('website_design_images');
    }
};
