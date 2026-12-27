<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The plate exactly as issued, in Thai script with the province (1กข 1234 สุราษฎร์ธานี).
        // plate_number stays the Latin form used in lists and search.
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->string('plate_number_th', 80)->nullable()->after('plate_number');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropColumn('plate_number_th');
        });
    }
};
