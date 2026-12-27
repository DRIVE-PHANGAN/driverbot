<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The registration plate is an admin-only fact: the bot and the website never read it.
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->string('plate_number', 40)->nullable();
        });

        // Which part a service entry was about (oil, front tire, rear tire...), so the Fleet page can
        // say when each was last done. Finance keeps reading only the category and the amount.
        Schema::table('finance_entries', function (Blueprint $table): void {
            $table->string('maintenance_item', 24)->nullable();
        });

        // Insurance and road tax with their validity periods. The money goes to the finance ledger
        // as an insurance_tax entry, linked here so a change in one place updates the other.
        Schema::create('vehicle_coverages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('provider', 120)->nullable();
            $table->string('policy_number', 80)->nullable();
            $table->date('starts_on')->nullable();
            $table->date('valid_until');
            $table->unsignedInteger('cost_thb')->default(0);
            $table->string('note', 500)->nullable();
            $table->foreignId('finance_entry_id')->nullable()->unique()->constrained('finance_entries')->nullOnDelete();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['vehicle_id', 'kind', 'valid_until']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE vehicle_coverages ADD CONSTRAINT vehicle_coverages_kind_check CHECK (kind IN ('insurance', 'compulsory', 'tax'))");
            DB::statement('ALTER TABLE vehicle_coverages ADD CONSTRAINT vehicle_coverages_cost_check CHECK (cost_thb <= 100000000)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_coverages');
        Schema::table('finance_entries', function (Blueprint $table): void {
            $table->dropColumn('maintenance_item');
        });
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropColumn('plate_number');
        });
    }
};
