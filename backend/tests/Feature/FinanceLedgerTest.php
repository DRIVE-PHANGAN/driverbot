<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FinanceAsset;
use App\Models\FinanceEntry;
use App\Models\FinanceGroup;
use App\Models\FinanceRecurring;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FinanceLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_other_administrators_cannot_reach_any_ledger_route(): void
    {
        $vehicle = Vehicle::factory()->create();
        $this->owner();
        $group = FinanceGroup::query()->firstOrFail();
        $asset = FinanceAsset::query()->create(['finance_group_id' => $group->id, 'kind' => 'general', 'label' => 'EXTRA']);
        $entry = FinanceEntry::query()->create(['finance_asset_id' => $asset->id, 'entry_on' => '2027-01-01', 'direction' => 'expense', 'category' => 'ads', 'amount_thb' => 1]);
        $plan = FinanceRecurring::query()->create(['finance_asset_id' => $asset->id, 'category' => 'instalment', 'amount_thb' => 1, 'day_of_month' => 1, 'starts_on' => '2027-01-01']);
        $planData = ['finance_asset_id' => $asset->id, 'category' => 'instalment', 'amount_thb' => 2, 'day_of_month' => 1, 'starts_on' => '2027-01-01'];

        $admin = User::factory()->create();
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $reviewer->forceFill(['can_view_finance' => true])->save();

        foreach ([$admin, $reviewer] as $user) {
            $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
            $this->get('/finance/settings')->assertForbidden();
            $this->post('/finance/groups', ['name' => 'X', 'in_owner_balance' => true, 'owner_share_percent' => 100])->assertForbidden();
            $this->put("/finance/groups/{$group->id}", ['name' => 'X', 'in_owner_balance' => true, 'owner_share_percent' => 100])->assertForbidden();
            $this->delete("/finance/groups/{$group->id}")->assertForbidden();
            $this->post('/finance/rows', ['finance_group_id' => $group->id, 'kind' => 'general', 'label' => 'X'])->assertForbidden();
            $this->put("/finance/rows/{$asset->id}", ['finance_group_id' => $group->id, 'kind' => 'general', 'label' => 'X'])->assertForbidden();
            $this->post("/finance/rows/{$asset->id}/move", ['step' => 1])->assertForbidden();
            $this->delete("/finance/rows/{$asset->id}")->assertForbidden();
            $this->post("/finance/rows/{$asset->id}/entries", ['entry_on' => '2027-01-01', 'category' => 'ads', 'amount_thb' => 1])->assertForbidden();
            $this->put("/finance/entries/{$entry->id}", ['entry_on' => '2027-01-01', 'category' => 'ads', 'amount_thb' => 2])->assertForbidden();
            $this->delete("/finance/entries/{$entry->id}")->assertForbidden();
            $this->put("/finance/vehicles/{$vehicle->id}/purchase", ['purchase_price_thb' => 1])->assertForbidden();
            $this->post('/finance/recurring', $planData)->assertForbidden();
            $this->put("/finance/recurring/{$plan->id}", $planData)->assertForbidden();
            $this->delete("/finance/recurring/{$plan->id}")->assertForbidden();
        }
        $this->assertSame(1, $plan->fresh()?->amount_thb);

        $this->assertSame(1, FinanceGroup::query()->count());
        $this->assertSame('EXTRA', $asset->fresh()?->label);
        $this->assertSame(1, $entry->fresh()?->amount_thb);
    }

    public function test_the_owner_sets_up_groups_and_rows_and_every_change_is_logged(): void
    {
        $owner = $this->owner();
        $scooter = Vehicle::factory()->create(['name' => 'PCX Blue']);

        $this->get('/finance/settings')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('finance/Settings')
            ->has('groups', 1)
            ->where('groups.0.in_owner_balance', true)
            ->has('rows', 1)
            ->where('rows.0.label', 'PCX Blue')
            ->where('rows.0.vehicle.id', $scooter->id));
        $mine = FinanceGroup::query()->firstOrFail();
        $fleetRow = FinanceAsset::query()->where('vehicle_id', $scooter->id)->firstOrFail();

        $this->post('/finance/groups', ['name' => 'Partner', 'in_owner_balance' => false, 'owner_share_percent' => 0, 'color' => '#AA3300'])->assertRedirect();
        $partner = FinanceGroup::query()->where('name', 'Partner')->firstOrFail();
        $this->post('/finance/groups', ['name' => '', 'in_owner_balance' => true, 'owner_share_percent' => 101, 'color' => 'red'])
            ->assertSessionHasErrors(['name', 'owner_share_percent', 'color']);
        $this->put("/finance/groups/{$partner->id}", ['name' => 'Partner company', 'in_owner_balance' => false, 'owner_share_percent' => 30])->assertRedirect();
        $this->assertSame(30, $partner->fresh()?->owner_share_percent);

        // The fleet row moves to the partner group and stays a vehicle row.
        $this->put("/finance/rows/{$fleetRow->id}", ['finance_group_id' => $partner->id, 'kind' => 'general', 'label' => 'PCX Blue 2023', 'fleet_number' => '7', 'row_color' => '#00ff00'])->assertRedirect();
        $fleetRow->refresh();
        $this->assertSame($partner->id, $fleetRow->finance_group_id);
        $this->assertSame('vehicle', $fleetRow->kind->value);
        $this->assertSame($scooter->id, $fleetRow->vehicle_id);

        // A group with rows cannot be removed; an empty one can.
        $this->delete("/finance/groups/{$partner->id}")->assertSessionHasErrors('group');
        $this->post('/finance/rows', ['finance_group_id' => $mine->id, 'kind' => 'general', 'label' => 'EXTRA'])->assertRedirect();
        $this->post('/finance/rows', ['finance_group_id' => $mine->id, 'kind' => 'vehicle', 'label' => 'GPX Legend SOLD', 'sold_on' => '2025-06-01', 'vehicle_id' => $scooter->id])->assertRedirect();
        $extra = FinanceAsset::query()->where('label', 'EXTRA')->firstOrFail();
        $sold = FinanceAsset::query()->where('label', 'GPX Legend SOLD')->firstOrFail();
        // A new row can never take over a fleet vehicle.
        $this->assertNull($sold->vehicle_id);

        $this->post("/finance/rows/{$sold->id}/move", ['step' => -1])->assertRedirect();
        $this->assertSame(['GPX Legend SOLD', 'EXTRA'], FinanceAsset::query()->where('finance_group_id', $mine->id)->orderBy('sort_order')->pluck('label')->all());

        $this->post("/finance/rows/{$extra->id}/entries", ['entry_on' => '2027-02-01', 'category' => 'ads', 'amount_thb' => 900, 'note' => 'Flyers'])->assertRedirect();
        $this->post("/finance/rows/{$extra->id}/entries", ['entry_on' => '2027-02-01', 'category' => 'purchase', 'amount_thb' => -1])->assertSessionHasErrors(['category', 'amount_thb']);
        $entry = FinanceEntry::query()->where('finance_asset_id', $extra->id)->firstOrFail();
        $this->assertSame('expense', $entry->direction->value);
        $this->put("/finance/entries/{$entry->id}", ['entry_on' => '2027-02-03', 'category' => 'rental_offline', 'amount_thb' => 950])->assertRedirect();
        $this->assertSame('income', $entry->fresh()?->direction->value);

        $this->delete("/finance/rows/{$extra->id}")->assertSessionHasErrors('row');
        $this->delete("/finance/rows/{$fleetRow->id}")->assertSessionHasErrors('row');
        $this->delete("/finance/entries/{$entry->id}")->assertRedirect();
        $this->delete("/finance/rows/{$extra->id}")->assertRedirect();
        $this->assertModelMissing($extra);

        $this->move($mine);
        $this->delete("/finance/groups/{$mine->id}")->assertRedirect();
        $this->assertModelMissing($mine);
        $this->delete("/finance/groups/{$partner->id}")->assertSessionHasErrors('group');

        $actions = AuditLog::query()->where('actor_admin_id', $owner->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame([
            'finance.group.created', 'finance.group.updated', 'finance.row.updated', 'finance.row.created', 'finance.row.created',
            'finance.row.moved', 'finance.entry.created', 'finance.entry.updated', 'finance.entry.deleted', 'finance.row.deleted',
            'finance.row.updated', 'finance.group.deleted',
        ], $actions);
        $update = AuditLog::query()->where('action', 'finance.entry.updated')->firstOrFail();
        $this->assertSame(900, $update->old_values['amount_thb'] ?? null);
        $this->assertSame(950, $update->new_values['amount_thb'] ?? null);
    }

    public function test_an_administrator_who_cannot_delete_cannot_delete_finance_rows_either(): void
    {
        $owner = $this->owner();
        $owner->forceFill(['can_delete_records' => false])->save();
        $asset = FinanceAsset::query()->create(['finance_group_id' => FinanceGroup::query()->value('id'), 'kind' => 'general', 'label' => 'EXTRA']);

        $this->actingAs($owner->fresh())->delete("/finance/rows/{$asset->id}")->assertForbidden();
        $this->assertModelExists($asset);
    }

    public function test_the_migration_copies_purchases_and_service_records(): void
    {
        $vehicle = Vehicle::factory()->create(['name' => 'Click']);
        DB::table('vehicle_finance_profiles')->insert(['vehicle_id' => $vehicle->id, 'purchase_price_thb' => 45000, 'purchased_on' => '2024-03-01']);
        DB::table('vehicle_service_records')->insert(['vehicle_id' => $vehicle->id, 'performed_on' => '2025-01-02', 'description' => 'Oil', 'cost_thb' => 400]);

        // The monthly payments table depends on these tables: it goes first and comes back last.
        $recurring = require database_path('migrations/2026_12_18_000001_create_finance_recurring_table.php');
        $migration = require database_path('migrations/2026_12_17_000001_create_finance_ledger_tables.php');
        $recurring->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('finance_assets'));
        $migration->up();
        $recurring->up();

        $asset = FinanceAsset::query()->where('vehicle_id', $vehicle->id)->firstOrFail();
        $this->assertSame(['Click', 45000, '2024-03-01'], [$asset->label, (int) $asset->purchase_price_thb, substr((string) $asset->getRawOriginal('purchased_on'), 0, 10)]);
        $this->assertTrue($asset->group?->in_owner_balance);
        $entry = FinanceEntry::query()->where('finance_asset_id', $asset->id)->firstOrFail();
        $this->assertSame(['service', 'expense', 400, 'Oil'], [$entry->category->value, $entry->direction->value, $entry->amount_thb, $entry->note]);
        // The old tables are left as they were.
        $this->assertSame(1, DB::table('vehicle_service_records')->count());
    }

    private function owner(): User
    {
        $owner = User::factory()->create();
        $owner->forceFill(['can_view_finance' => true])->save();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);

        return $owner;
    }

    private function move(FinanceGroup $from): void
    {
        $target = FinanceGroup::query()->whereKeyNot($from->id)->firstOrFail();
        foreach (FinanceAsset::query()->where('finance_group_id', $from->id)->get() as $row) {
            $this->put("/finance/rows/{$row->id}", ['finance_group_id' => $target->id, 'kind' => $row->kind->value, 'label' => $row->label])->assertRedirect();
        }
    }
}
