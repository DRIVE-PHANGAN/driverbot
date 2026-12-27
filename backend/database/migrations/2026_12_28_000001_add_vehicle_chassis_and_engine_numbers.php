<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Numbers from the green book (เล่มทะเบียน), admin only.
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->string('chassis_number', 40)->nullable()->after('plate_number_th');
            $table->string('engine_number', 40)->nullable()->after('chassis_number');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropColumn(['chassis_number', 'engine_number']);
        });
    }
};
