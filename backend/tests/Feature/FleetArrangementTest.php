<?php

namespace Tests\Feature;

use App\Domain\Pricing\Enums\PricingSeasonKey;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Models\Category;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class FleetArrangementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->admin = User::factory()->create();
    }

    public function test_dragged_order_is_saved_and_the_fleet_is_renumbered(): void
    {
        Vehicle::query()->update(['sort_order' => 999]);
        $a = Vehicle::factory()->create(['name' => 'A bike', 'sort_order' => 0]);
        $b = Vehicle::factory()->create(['name' => 'B bike', 'sort_order' => 0]);
        $c = Vehicle::factory()->create(['name' => 'C bike', 'sort_order' => 0]);

        $this->actingAs($this->admin)
            ->patchJson(route('vehicles.order'), ['ids' => [$c->id, $a->id, $b->id]])
            ->assertOk();

        $this->assertSame(
            [$c->id, $a->id, $b->id],
            Vehicle::query()->orderBy('sort_order')->orderBy('id')->limit(3)->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );
        $this->assertSame(
            Vehicle::query()->count(),
            Vehicle::query()->distinct()->count('sort_order'),
            'Every vehicle gets its own place so the order is never ambiguous.',
        );
        $this->assertDatabaseHas('audit_logs', ['action' => 'vehicle.reordered', 'subject_id' => $c->id]);
        $this->assertTrue($a->updated_at->equalTo($a->fresh()->updated_at), 'Reordering does not change "Updated".');
    }

    public function test_reordering_one_page_keeps_other_vehicles_in_place(): void
    {
        Vehicle::query()->update(['sort_order' => 100000]);
        $first = Vehicle::factory()->create(['sort_order' => 10]);
        $second = Vehicle::factory()->create(['sort_order' => 20]);
        $outside = Vehicle::factory()->create(['sort_order' => 30]);
        $third = Vehicle::factory()->create(['sort_order' => 40]);

        $this->actingAs($this->admin)
            ->patchJson(route('vehicles.order'), ['ids' => [$third->id, $first->id]])
            ->assertOk();

        $this->assertSame(
            [$third->id, $second->id, $outside->id, $first->id],
            Vehicle::query()->orderBy('sort_order')->limit(4)->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );
    }

    public function test_reorder_rejects_unknown_or_duplicate_vehicles(): void
    {
        $vehicle = Vehicle::factory()->create();

        $this->actingAs($this->admin)
            ->patchJson(route('vehicles.order'), ['ids' => [$vehicle->id, $vehicle->id]])
            ->assertUnprocessable();
        $this->patchJson(route('vehicles.order'), ['ids' => [$vehicle->id, 999999]])
            ->assertUnprocessable();
    }

    public function test_fleet_page_lists_presets_and_vehicles_in_saved_order(): void
    {
        Vehicle::factory()->create();

        $this->actingAs($this->admin)->get(route('vehicles.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('options.pricing_presets')
                ->has('vehicles.data.0.pricing_preset_id'));
    }

    public function test_quick_edit_changes_only_name_and_category(): void
    {
        $category = Category::factory()->create(['vehicle_type' => VehicleType::Scooter]);
        $vehicle = Vehicle::factory()->create([
            'type' => VehicleType::Scooter,
            'name' => 'Old name',
            'description' => 'Keep this text',
            'color' => 'Red',
            'is_visible_for_booking' => false,
        ]);

        $this->actingAs($this->admin)
            ->patchJson(route('vehicles.quick-update', $vehicle), [
                'name' => '  New name  ',
                'category_id' => $category->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'New name')
            ->assertJsonPath('data.category.id', $category->id);

        $vehicle->refresh();
        $this->assertSame('New name', $vehicle->name);
        $this->assertSame($category->id, (int) $vehicle->category_id);
        $this->assertSame('Keep this text', $vehicle->description);
        $this->assertSame('Red', $vehicle->color);
        $this->assertFalse((bool) $vehicle->is_visible_for_booking);
        $this->assertDatabaseHas('audit_logs', ['action' => 'vehicle.updated', 'subject_id' => $vehicle->id]);
    }

    public function test_quick_edit_saves_the_short_details_and_state_in_one_go(): void
    {
        $other = Vehicle::factory()->create(['type' => VehicleType::Scooter, 'inventory_code' => 'TAKEN-1']);
        $vehicle = Vehicle::factory()->create([
            'type' => VehicleType::Scooter,
            'name' => 'Click',
            'description' => 'Keep this text',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)
            ->patchJson(route('vehicles.quick-update', $vehicle), [
                'name' => 'Click',
                'category_id' => null,
                'inventory_code' => 'LIST-9',
                'year' => 2024,
                'brand' => 'Honda',
                'model' => 'Click',
                'color' => 'Black',
                'engine_cc' => 125,
                'seats' => 2,
                'abs' => true,
                'transmission' => 'automatic',
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.inventory_code', 'LIST-9')
            ->assertJsonPath('data.year', 2024)
            ->assertJsonPath('data.is_active', false);

        $vehicle->refresh();
        $this->assertSame(['Honda', 'Click', 'Black', 125, 2, true, 'automatic'], [$vehicle->brand, $vehicle->model, $vehicle->color, (int) $vehicle->engine_cc, (int) $vehicle->seats, (bool) $vehicle->abs, $vehicle->transmission]);
        $this->assertSame('Keep this text', $vehicle->description);

        $this->actingAs($this->admin)
            ->patchJson(route('vehicles.quick-update', $vehicle), ['name' => 'Click', 'inventory_code' => $other->inventory_code, 'year' => 1800, 'transmission' => 'robot'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['inventory_code', 'year', 'transmission']);
    }

    public function test_quick_edit_rejects_a_category_for_another_vehicle_type(): void
    {
        $carCategory = Category::factory()->create(['vehicle_type' => VehicleType::Car]);
        $vehicle = Vehicle::factory()->create(['type' => VehicleType::Scooter]);

        $this->actingAs($this->admin)
            ->patchJson(route('vehicles.quick-update', $vehicle), [
                'name' => 'Any',
                'category_id' => $carCategory->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category_id');

        $this->assertNotSame($carCategory->id, $vehicle->refresh()->category_id);
    }

    public function test_icon_can_be_uploaded_and_deleted_from_the_fleet_without_leaving_the_page(): void
    {
        Storage::fake('public');
        $vehicle = Vehicle::factory()->create();

        $url = $this->actingAs($this->admin)
            ->post(route('vehicles.icon.store', $vehicle), [
                'icon' => UploadedFile::fake()->image('bike.png', 300, 200),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('data.icon_url');

        $this->assertIsString($url);
        Storage::disk('public')->assertExists((string) $vehicle->refresh()->icon_path);

        $this->deleteJson(route('vehicles.icon.destroy', $vehicle))
            ->assertOk()
            ->assertJsonPath('data.icon_url', null);
        $this->assertNull($vehicle->refresh()->icon_path);
    }

    public function test_pricing_preset_can_be_attached_and_detached_from_the_fleet(): void
    {
        PricingCalendarSetup::activate();
        $vehicle = Vehicle::factory()->create(['type' => VehicleType::Scooter])->refresh();
        $presetId = (int) $this->actingAs($this->admin)->postJson(route('pricing-presets.store'), PricingCalendarSetup::payload([
            'name' => 'Fleet preset',
            'vehicle_type' => 'scooter',
            'prices' => $this->matrix(),
        ]))->assertCreated()->json('data.id');

        $this->putJson(route('vehicles.pricing-preset.attach', $vehicle), PricingCalendarSetup::payload([
            'preset_id' => $presetId,
            'preset_version' => 1,
            'expected_pricing_preset_id' => null,
            'expected_vehicle_pricing_revision' => $vehicle->pricing_version,
        ]))->assertOk()->assertJsonPath('data.pricing_preset_id', $presetId);

        $vehicle->refresh();
        $this->assertSame($presetId, (int) $vehicle->pricing_preset_id);

        $this->deleteJson(route('vehicles.pricing-preset.detach', $vehicle), PricingCalendarSetup::payload([
            'preset_version' => 1,
            'expected_pricing_preset_id' => $presetId,
            'expected_vehicle_pricing_revision' => $vehicle->pricing_version,
        ]))->assertOk()->assertJsonPath('data.pricing_preset_id', null);

        $this->assertNull($vehicle->refresh()->pricing_preset_id);
        $this->assertSame(15, $vehicle->priceTiers()->where('is_active', true)->count());
    }

    /** @return array<string, array<string, int>> */
    private function matrix(): array
    {
        $prices = [];

        foreach (PricingSeasonKey::cases() as $seasonOffset => $season) {
            foreach (PricingTier::cases() as $tierOffset => $tier) {
                $prices[$season->value][$tier->value] = 100 + ($seasonOffset * 101) + ($tierOffset * 17);
            }
        }

        return $prices;
    }
}
