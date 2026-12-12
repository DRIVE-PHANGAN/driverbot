<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Car details shown on the website card. Every column is optional: an empty value is simply not shown.
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->string('trim', 20)->nullable()->after('model');
            $table->unsignedTinyInteger('bags')->nullable()->after('seats');
            $table->boolean('bluetooth')->nullable()->after('bags');
            $table->boolean('rear_camera')->nullable()->after('bluetooth');
            $table->boolean('hybrid')->nullable()->after('rear_camera');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropColumn(['trim', 'bags', 'bluetooth', 'rear_camera', 'hybrid']);
        });
    }
};
