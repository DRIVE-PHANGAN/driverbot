<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Owner-only money facts live apart from the vehicle catalog that the bot and the site read.
        Schema::create('vehicle_finance_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('purchase_price_thb')->nullable();
            $table->date('purchased_on')->nullable();
            $table->timestampsTz();
        });

        Schema::create('vehicle_service_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->date('performed_on');
            $table->string('description', 255);
            $table->unsignedInteger('cost_thb')->default(0);
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['vehicle_id', 'performed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_service_records');
        Schema::dropIfExists('vehicle_finance_profiles');
    }
};
