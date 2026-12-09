<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The admin-only icon is separate from the photos customers see in the bot and on the site.
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->string('icon_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropColumn('icon_path');
        });
    }
};
