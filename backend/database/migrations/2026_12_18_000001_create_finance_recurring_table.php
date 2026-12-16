<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Monthly repeats such as instalments: on its day of the month a plan adds one entry by itself.
        Schema::create('finance_recurring', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_asset_id')->constrained('finance_assets')->restrictOnDelete();
            $table->string('category', 32);
            $table->unsignedInteger('amount_thb');
            $table->unsignedTinyInteger('day_of_month');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('finance_asset_id');
        });

        Schema::table('finance_entries', function (Blueprint $table): void {
            // Removing a plan keeps the entries it already made.
            $table->foreignId('recurring_id')->nullable()->constrained('finance_recurring')->nullOnDelete();
            // One entry per plan and day, so a repeated or parallel run cannot post twice.
            $table->unique(['recurring_id', 'entry_on']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE finance_recurring ADD CONSTRAINT finance_recurring_day_check CHECK (day_of_month BETWEEN 1 AND 31)');
            DB::statement('ALTER TABLE finance_recurring ADD CONSTRAINT finance_recurring_amount_check CHECK (amount_thb <= 100000000)');
        }
    }

    public function down(): void
    {
        Schema::table('finance_entries', function (Blueprint $table): void {
            $table->dropUnique(['recurring_id', 'entry_on']);
            $table->dropConstrainedForeignId('recurring_id');
        });
        Schema::dropIfExists('finance_recurring');
    }
};
