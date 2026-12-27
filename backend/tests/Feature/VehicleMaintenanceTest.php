<?php

namespace Tests\Feature;

use App\Domain\Finance\Services\FinanceLedger;
use App\Models\AuditLog;
use App\Models\FinanceAsset;
use App\Models\FinanceEntry;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCoverage;
use App\Models\VehicleMileageReading;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class VehicleMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_service_records_go_to_the_finance_ledger_and_show_in_the_fleet(): void
    {
        CarbonImmutable::setTestNow('2027-03-10 12:00:00');
        $admin = User::factory()->create();
        $vehicle = Vehicle::factory()->create();

        $this->actingAs($admin)->post("/vehicles/{$vehicle->id}/maintenance", [
            'entry_on' => '2027-03-01', 'item' => 'oil', 'amount_thb' => 450, 'odometer_km' => 12500,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post("/vehicles/{$vehicle->id}/maintenance", [
            'entry_on' => '2026-12-01', 'item' => 'oil', 'amount_thb' => 400, 'odometer_km' => 10000,
        ])->assertSessionHasNoErrors();
        $this->post("/vehicles/{$vehicle->id}/maintenance", [
            'entry_on' => '2027-01-15', 'item' => 'tire_rear', 'amount_thb' => 900, 'note' => 'IRC',
        ])->assertSessionHasNoErrors();
        $this->post("/vehicles/{$vehicle->id}/maintenance", [
            'entry_on' => '2027-02-01', 'item' => 'brakes', 'amount_thb' => 300, 'note' => 'Brake pads',
        ])->assertSessionHasNoErrors();

        $asset = FinanceAsset::query()->where('vehicle_id', $vehicle->id)->firstOrFail();
        $entries = FinanceEntry::query()->where('finance_asset_id', $asset->id)->get();
        $this->assertCount(4, $entries);
        $this->assertSame(2050, (int) $entries->sum('amount_thb'));
        // The part decides the finance category; Finance keeps reading only the category.
        $this->assertSame('tires', $entries->firstWhere('maintenance_item', 'tire_rear')?->category->value);
        $this->assertSame('repair', $entries->firstWhere('maintenance_item', 'brakes')?->category->value);
        $this->assertSame(4, AuditLog::query()->where('action', 'finance.entry.created')->count());

        $this->get('/vehicles')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('vehicles/Index')
            ->where('vehicles.data.0.maintenance.records_count', 4)
            ->where('vehicles.data.0.maintenance.items.oil.entry_on', '2027-03-01')
            ->where('vehicles.data.0.maintenance.items.oil.odometer_km', 12500)
            ->where('vehicles.data.0.maintenance.items.tire_rear.entry_on', '2027-01-15')
            ->where('vehicles.data.0.maintenance.items.tire_front', null)
            ->where('vehicles.data.0.maintenance.last_other.item', 'brakes')
            ->where('vehicles.data.0.maintenance.last_other.note', 'Brake pads')
            // Fleet lists only the three newest records; the full log is on the vehicle page.
            ->has('vehicles.data.0.maintenance.recent', 3)
            ->where('vehicles.data.0.maintenance.recent.0.item', 'oil')
            ->where('vehicles.data.0.maintenance.recent.1.item', 'brakes')
            ->where('vehicles.data.0.maintenance.recent.2.item', 'tire_rear'));
    }

    public function test_finance_sheet_edits_keep_the_part_and_old_entries_fall_back_to_their_category(): void
    {
        $owner = User::factory()->create();
        $owner->forceFill(['can_view_finance' => true])->save();
        $vehicle = Vehicle::factory()->create();
        $this->actingAs($owner)->post("/vehicles/{$vehicle->id}/maintenance", [
            'entry_on' => '2027-03-01', 'item' => 'tire_front', 'amount_thb' => 800,
        ]);
        $entry = FinanceEntry::query()->firstOrFail();

        app(FinanceLedger::class)->updateEntry($owner, $entry, [
            'entry_on' => '2027-03-02', 'category' => 'tires', 'amount_thb' => 850, 'odometer_km' => null, 'note' => null,
        ]);
        $this->assertSame('tire_front', $entry->fresh()?->maintenance_item);

        FinanceEntry::query()->create([
            'finance_asset_id' => $entry->finance_asset_id, 'entry_on' => '2027-01-01',
            'direction' => 'expense', 'category' => 'oil', 'amount_thb' => 350,
        ]);
        $this->get("/vehicles/{$vehicle->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('maintenance.records.0.item', 'tire_front')
            ->where('maintenance.records.1.item', 'oil')
            ->where('maintenance.summary.items.oil.entry_on', '2027-01-01'));
    }

    public function test_a_record_of_another_vehicle_or_another_category_cannot_be_changed_here(): void
    {
        $admin = User::factory()->create();
        $first = Vehicle::factory()->create();
        $second = Vehicle::factory()->create();
        $this->actingAs($admin)->post("/vehicles/{$first->id}/maintenance", [
            'entry_on' => '2027-03-01', 'item' => 'service', 'amount_thb' => 100, 'note' => 'Check',
        ]);
        $entry = FinanceEntry::query()->firstOrFail();
        $rental = FinanceEntry::query()->create([
            'finance_asset_id' => $entry->finance_asset_id, 'entry_on' => '2027-03-02',
            'direction' => 'income', 'category' => 'rental', 'amount_thb' => 5000,
        ]);
        $payload = ['entry_on' => '2027-03-01', 'item' => 'service', 'amount_thb' => 1, 'note' => 'X'];

        $this->put("/vehicles/{$second->id}/maintenance/{$entry->id}", $payload)->assertNotFound();
        $this->delete("/vehicles/{$second->id}/maintenance/{$entry->id}")->assertNotFound();
        $this->put("/vehicles/{$first->id}/maintenance/{$rental->id}", $payload)->assertNotFound();
        $this->delete("/vehicles/{$first->id}/maintenance/{$rental->id}")->assertNotFound();
        $this->post("/vehicles/{$first->id}/maintenance", [...$payload, 'item' => 'rental'])->assertSessionHasErrors('item');

        $this->assertSame(100, $entry->fresh()?->amount_thb);
        $this->assertNotNull($rental->fresh());
    }

    public function test_coverage_keeps_its_dates_and_mirrors_its_price_in_finance(): void
    {
        CarbonImmutable::setTestNow('2027-03-10 12:00:00');
        $admin = User::factory()->create();
        $vehicle = Vehicle::factory()->create();

        $this->actingAs($admin)->post("/vehicles/{$vehicle->id}/coverages", [
            'kind' => 'insurance',
            'provider' => 'Viriyah',
            'policy_number' => 'P-123',
            'starts_on' => '2026-04-01',
            'valid_until' => '2027-03-31',
            'cost_thb' => 2500,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post("/vehicles/{$vehicle->id}/coverages", [
            'kind' => 'tax',
            'valid_until' => '2027-01-31',
        ])->assertSessionHasNoErrors();

        $insurance = VehicleCoverage::query()->where('kind', 'insurance')->firstOrFail();
        $entry = FinanceEntry::query()->findOrFail($insurance->finance_entry_id);
        $this->assertSame('insurance_tax', $entry->category->value);
        $this->assertSame(2500, $entry->amount_thb);
        $this->assertSame('2026-04-01', substr((string) $entry->getAttributes()['entry_on'], 0, 10));
        $this->assertNull(VehicleCoverage::query()->where('kind', 'tax')->value('finance_entry_id'));

        $this->get('/vehicles')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('vehicles.data.0.maintenance.coverages.0.kind', 'insurance')
            ->where('vehicles.data.0.maintenance.coverages.0.status', 'soon')
            ->where('vehicles.data.0.maintenance.coverages.0.days_left', 21)
            ->where('vehicles.data.0.maintenance.coverages.1.kind', 'tax')
            ->where('vehicles.data.0.maintenance.coverages.1.status', 'expired'));

        // A new price updates the same ledger entry; no price removes it.
        $this->put("/vehicles/{$vehicle->id}/coverages/{$insurance->id}", [
            'kind' => 'insurance', 'starts_on' => '2026-04-01', 'valid_until' => '2027-03-31', 'cost_thb' => 2800,
        ])->assertSessionHasNoErrors();
        $this->assertSame(2800, $entry->fresh()?->amount_thb);
        $this->put("/vehicles/{$vehicle->id}/coverages/{$insurance->id}", [
            'kind' => 'insurance', 'starts_on' => '2026-04-01', 'valid_until' => '2027-03-31', 'cost_thb' => 0,
        ])->assertSessionHasNoErrors();
        $this->assertNull($entry->fresh());
        $this->assertNull($insurance->fresh()?->finance_entry_id);

        $this->put("/vehicles/{$vehicle->id}/coverages/{$insurance->id}", [
            'kind' => 'insurance', 'starts_on' => '2026-04-01', 'valid_until' => '2027-03-31', 'cost_thb' => 3000,
        ]);
        $entryId = $insurance->fresh()?->finance_entry_id;
        $this->assertNotNull($entryId);
        $this->delete("/vehicles/{$vehicle->id}/coverages/{$insurance->id}")->assertRedirect();
        $this->assertNull($insurance->fresh());
        $this->assertNull(FinanceEntry::query()->find($entryId));
        $this->assertSame(1, AuditLog::query()->where('action', 'vehicle.coverage.deleted')->count());
    }

    public function test_mileage_readings_and_service_kilometres_give_the_current_mileage(): void
    {
        $admin = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['sort_order' => 1]);
        $other = Vehicle::factory()->create(['sort_order' => 2]);

        $this->actingAs($admin)->post("/vehicles/{$vehicle->id}/mileage", [
            'read_on' => '2027-02-01', 'odometer_km' => 11000, 'note' => 'Returned',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post("/vehicles/{$vehicle->id}/maintenance", [
            'entry_on' => '2027-03-01', 'item' => 'oil', 'amount_thb' => 400, 'odometer_km' => 12500,
        ])->assertSessionHasNoErrors();
        $this->post("/vehicles/{$vehicle->id}/mileage", ['read_on' => '2027-01-01', 'odometer_km' => 9000]);

        $this->get('/vehicles')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('vehicles.data.0.maintenance.mileage', ['km' => 12500, 'on' => '2027-03-01']));

        $this->post("/vehicles/{$vehicle->id}/mileage", ['read_on' => '2027-03-20', 'odometer_km' => 13100])->assertSessionHasNoErrors();
        $this->get("/vehicles/{$vehicle->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page
            ->has('maintenance.mileage_readings', 3)
            ->where('maintenance.mileage_readings.0.odometer_km', 13100)
            ->where('maintenance.mileage_readings.1.note', 'Returned')
            ->where('maintenance.summary.mileage', ['km' => 13100, 'on' => '2027-03-20']));
        $this->assertSame(3, AuditLog::query()->where('action', 'vehicle.mileage.created')->count());

        $reading = VehicleMileageReading::query()->where('odometer_km', 13100)->firstOrFail();
        $this->put("/vehicles/{$other->id}/mileage/{$reading->id}", ['read_on' => '2027-03-20', 'odometer_km' => 1])->assertNotFound();
        $this->delete("/vehicles/{$other->id}/mileage/{$reading->id}")->assertNotFound();
        $this->post("/vehicles/{$vehicle->id}/mileage", ['read_on' => 'bad', 'odometer_km' => -5])->assertSessionHasErrors(['read_on', 'odometer_km']);

        $this->put("/vehicles/{$vehicle->id}/mileage/{$reading->id}", ['read_on' => '2027-03-21', 'odometer_km' => 13200])->assertSessionHasNoErrors();
        $this->assertSame(13200, $reading->fresh()?->odometer_km);
        $this->delete("/vehicles/{$vehicle->id}/mileage/{$reading->id}")->assertRedirect();
        $this->assertNull($reading->fresh());
    }

    public function test_coverage_validation(): void
    {
        $admin = User::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $other = Vehicle::factory()->create();

        $this->actingAs($admin)->post("/vehicles/{$vehicle->id}/coverages", [
            'kind' => 'parking', 'starts_on' => '2027-05-01', 'valid_until' => '2027-04-01',
        ])->assertSessionHasErrors(['kind', 'valid_until']);

        $coverage = VehicleCoverage::query()->create(['vehicle_id' => $vehicle->id, 'kind' => 'tax', 'valid_until' => '2027-04-01']);
        $this->put("/vehicles/{$other->id}/coverages/{$coverage->id}", ['kind' => 'tax', 'valid_until' => '2028-04-01'])->assertNotFound();
        $this->delete("/vehicles/{$other->id}/coverages/{$coverage->id}")->assertNotFound();
        $this->assertNotNull($coverage->fresh());
    }

    public function test_registration_numbers_are_saved_logged_searchable_and_shown_on_the_vehicle_page(): void
    {
        $admin = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['name' => 'Click White']);
        Vehicle::factory()->create(['name' => 'PCX Blue']);

        $this->actingAs($admin)->put("/vehicles/{$vehicle->id}/plate", [
            'plate_number' => '  1KK   1234  ',
            'plate_number_th' => ' 1กข  1234 สุราษฎร์ธานี ',
            'chassis_number' => ' mlhjf 1234 ab ',
            'engine_number' => 'jf12e-5678',
        ])->assertRedirect();
        $this->assertSame('1KK 1234', $vehicle->fresh()?->plate_number);
        $this->assertSame('1กข 1234 สุราษฎร์ธานี', $vehicle->fresh()?->plate_number_th);
        $this->assertSame('MLHJF1234AB', $vehicle->fresh()?->chassis_number);
        $this->assertSame('JF12E-5678', $vehicle->fresh()?->engine_number);
        $this->assertSame(1, AuditLog::query()->where('action', 'vehicle.registration_updated')->count());

        $this->get('/vehicles?search=MLHJF')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('vehicles.data', 1)
            ->where('vehicles.data.0.chassis_number', 'MLHJF1234AB')
            ->where('vehicles.data.0.engine_number', 'JF12E-5678'));

        $this->get('/vehicles?search=1234')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('vehicles.data', 1)
            ->where('vehicles.data.0.plate_number', '1KK 1234')
            ->where('vehicles.data.0.plate_number_th', '1กข 1234 สุราษฎร์ธานี'));
        $this->get('/vehicles?search='.urlencode('กข'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('vehicles.data', 1));
        $this->get("/vehicles/{$vehicle->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('maintenance.plate_number', '1KK 1234')
            ->where('maintenance.plate_number_th', '1กข 1234 สุราษฎร์ธานี')
            ->where('maintenance.chassis_number', 'MLHJF1234AB')
            ->where('maintenance.records', [])
            ->where('maintenance.coverages', []));

        $this->put("/vehicles/{$vehicle->id}/plate", ['plate_number' => '', 'plate_number_th' => ''])->assertRedirect();
        $this->assertNull($vehicle->fresh()?->plate_number);
        $this->assertNull($vehicle->fresh()?->plate_number_th);
    }

    public function test_operators_keep_the_service_log_but_not_documents_catalog_or_deleting(): void
    {
        $vehicle = Vehicle::factory()->create(['name' => 'Click Red']);
        $archived = Vehicle::factory()->create(['name' => 'Old PCX', 'archived_at' => now()]);
        $coverage = VehicleCoverage::query()->create(['vehicle_id' => $vehicle->id, 'kind' => 'tax', 'valid_until' => '2027-04-01']);
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);

        $this->actingAs($reviewer);
        // Their own Fleet: every vehicle in service, with documents and service state, read only.
        $this->get('/fleet-maintenance')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('fleet-maintenance/Index')
            ->has('vehicles', 1)
            ->where('vehicles.0.name', 'Click Red')
            ->missing('vehicles.0.pricing')
            ->where('vehicles.0.maintenance.coverages.0.kind', 'tax'));
        $this->get("/fleet-maintenance/{$vehicle->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('fleet-maintenance/Show')
            ->where('vehicle.id', $vehicle->id)
            ->has('maintenance.coverages', 1)
            ->where('maintenance.coverages.0.valid_until', '2027-04-01')
            ->missing('maintenance.coverages.0.cost_thb'));
        $this->assertNotNull($archived->id);

        // Service records and mileage: add and correct.
        $this->post("/vehicles/{$vehicle->id}/maintenance", ['entry_on' => '2027-01-01', 'item' => 'oil', 'amount_thb' => 350, 'odometer_km' => 9000])
            ->assertRedirect()->assertSessionHasNoErrors();
        $entry = FinanceEntry::query()->where('maintenance_item', 'oil')->firstOrFail();
        $this->put("/vehicles/{$vehicle->id}/maintenance/{$entry->id}", ['entry_on' => '2027-01-02', 'item' => 'oil', 'amount_thb' => 380])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(380, (int) $entry->fresh()?->amount_thb);
        $this->post("/vehicles/{$vehicle->id}/mileage", ['read_on' => '2027-01-03', 'odometer_km' => 9100])->assertRedirect();
        $reading = VehicleMileageReading::query()->firstOrFail();
        $this->put("/vehicles/{$vehicle->id}/mileage/{$reading->id}", ['read_on' => '2027-01-03', 'odometer_km' => 9150])->assertRedirect();
        $this->assertSame(9150, (int) $reading->fresh()?->odometer_km);

        // Not theirs: deleting, documents, the catalog and Finance.
        $this->delete("/vehicles/{$vehicle->id}/maintenance/{$entry->id}")->assertForbidden();
        $this->delete("/vehicles/{$vehicle->id}/mileage/{$reading->id}")->assertForbidden();
        $this->assertNotNull($entry->fresh());
        $this->put("/vehicles/{$vehicle->id}/plate", ['plate_number' => 'X'])->assertForbidden();
        $this->post("/vehicles/{$vehicle->id}/coverages", ['kind' => 'tax', 'valid_until' => '2027-01-01'])->assertForbidden();
        $this->put("/vehicles/{$vehicle->id}/coverages/{$coverage->id}", ['kind' => 'tax', 'valid_until' => '2027-01-01'])->assertForbidden();
        $this->get('/vehicles')->assertForbidden();
        $this->get("/vehicles/{$vehicle->id}/edit")->assertForbidden();
        $this->get('/finance')->assertForbidden();

        $partner = User::factory()->create();
        $partner->forceFill(['can_delete_records' => false])->save();
        $this->actingAs($partner)->delete("/vehicles/{$vehicle->id}/coverages/{$coverage->id}");
        $this->assertNotNull($coverage->fresh());
    }
}
