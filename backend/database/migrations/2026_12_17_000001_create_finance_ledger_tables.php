<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whose rows: the owner's own fleet counts in his balance, partner groups do not.
        Schema::create('finance_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->boolean('in_owner_balance')->default(true);
            $table->unsignedTinyInteger('owner_share_percent')->default(100);
            $table->string('color', 16)->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestampsTz();
        });

        // The rows of the owner's sheets: fleet vehicles, sold bikes no longer in the fleet, and EXTRA-type rows.
        Schema::create('finance_assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_group_id')->constrained('finance_groups')->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('kind', 16)->default('vehicle');
            $table->string('label', 120);
            $table->string('fleet_number', 16)->nullable();
            $table->string('row_color', 16)->nullable();
            $table->unsignedInteger('purchase_price_thb')->nullable();
            $table->date('purchased_on')->nullable();
            $table->unsignedInteger('appraised_value_thb')->nullable();
            $table->date('sold_on')->nullable();
            $table->unsignedInteger('sold_price_thb')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestampsTz();

            $table->index(['finance_group_id', 'sort_order']);
        });

        // Every amount of every cell; a cell can hold several entries, each with its own note.
        Schema::create('finance_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_asset_id')->constrained('finance_assets')->restrictOnDelete();
            $table->date('entry_on');
            $table->string('direction', 8);
            $table->string('category', 32);
            $table->unsignedInteger('amount_thb');
            $table->unsignedInteger('odometer_km')->nullable();
            $table->string('note', 500)->nullable();
            $table->string('source', 16)->default('manual');
            $table->foreignId('legacy_service_record_id')->nullable()->unique();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['finance_asset_id', 'entry_on']);
            $table->index('entry_on');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE finance_groups ADD CONSTRAINT finance_groups_share_check CHECK (owner_share_percent <= 100)');
            DB::statement("ALTER TABLE finance_assets ADD CONSTRAINT finance_assets_kind_check CHECK (kind IN ('vehicle', 'general'))");
            DB::statement("ALTER TABLE finance_entries ADD CONSTRAINT finance_entries_direction_check CHECK (direction IN ('income', 'expense'))");
            DB::statement('ALTER TABLE finance_entries ADD CONSTRAINT finance_entries_amount_check CHECK (amount_thb <= 100000000)');
        }

        $this->copyExistingFacts();
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_entries');
        Schema::dropIfExists('finance_assets');
        Schema::dropIfExists('finance_groups');
    }

    /**
     * One "My fleet" group with a row for every vehicle, the purchase facts and the service log.
     * The old tables stay untouched (read by the previous release if it is ever restored).
     */
    private function copyExistingFacts(): void
    {
        $now = now();
        $groupId = DB::table('finance_groups')->insertGetId([
            'name' => 'My fleet',
            'in_owner_balance' => true,
            'owner_share_percent' => 100,
            'sort_order' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $profiles = DB::table('vehicle_finance_profiles')->get()->keyBy('vehicle_id');
        $assetByVehicle = [];
        foreach (DB::table('vehicles')->orderBy('sort_order')->orderBy('id')->get() as $index => $vehicle) {
            $profile = $profiles->get($vehicle->id);
            $assetByVehicle[(int) $vehicle->id] = DB::table('finance_assets')->insertGetId([
                'finance_group_id' => $groupId,
                'vehicle_id' => $vehicle->id,
                'kind' => 'vehicle',
                'label' => mb_substr((string) $vehicle->name, 0, 120),
                'purchase_price_thb' => $profile?->purchase_price_thb,
                'purchased_on' => $profile?->purchased_on,
                'sort_order' => ($index + 1) * 10,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach (DB::table('vehicle_service_records')->orderBy('id')->get() as $record) {
            $assetId = $assetByVehicle[(int) $record->vehicle_id] ?? null;
            if ($assetId === null) {
                continue;
            }
            DB::table('finance_entries')->insert([
                'finance_asset_id' => $assetId,
                'entry_on' => $record->performed_on,
                'direction' => 'expense',
                'category' => 'service',
                'amount_thb' => $record->cost_thb,
                'note' => mb_substr((string) $record->description, 0, 500),
                'source' => 'manual',
                'legacy_service_record_id' => $record->id,
                'created_by_admin_id' => $record->created_by_admin_id,
                'created_at' => $record->created_at ?? $now,
                'updated_at' => $record->updated_at ?? $now,
            ]);
        }
    }
};
