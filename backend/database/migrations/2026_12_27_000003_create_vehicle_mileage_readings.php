<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Odometer readings taken without a service visit (handover, return, a weekly check).
        // Service entries carry their own odometer; the current mileage is the newest of both.
        Schema::create('vehicle_mileage_readings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->date('read_on');
            $table->unsignedInteger('odometer_km');
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['vehicle_id', 'read_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_mileage_readings');
    }
};
