<?php

namespace Tests\Feature;

use App\Domain\Integrations\Bot\Presenters\BotApiPresenter;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VehicleIconTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_uploads_replaces_and_deletes_the_vehicle_icon(): void
    {
        Storage::fake('public');
        $this->seed();
        $admin = User::factory()->create();
        $vehicle = Vehicle::factory()->create();

        $this->actingAs($admin)->post(route('vehicles.icon.store', $vehicle), [
            'icon' => UploadedFile::fake()->image('bike.png', 620, 350),
        ])->assertRedirect(route('vehicles.edit', $vehicle));

        $first = (string) $vehicle->refresh()->icon_path;
        Storage::disk('public')->assertExists($first);
        [$width, $height] = (array) getimagesizefromstring((string) Storage::disk('public')->get($first));
        $this->assertSame([320, 181], [$width, $height]);
        $this->assertSame(0, $vehicle->photos()->count());

        $this->get(route('vehicles.edit', $vehicle))->assertInertia(fn (Assert $page) => $page
            ->where('vehicle.icon_url', Storage::disk('public')->url($first)));
        $this->assertStringNotContainsString($first, (string) json_encode(app(BotApiPresenter::class)->vehicle($vehicle)));

        $this->post(route('vehicles.icon.store', $vehicle), [
            'icon' => UploadedFile::fake()->image('bike2.png', 200, 100),
        ])->assertRedirect();

        $second = (string) $vehicle->refresh()->icon_path;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $this->delete(route('vehicles.icon.destroy', $vehicle))->assertRedirect(route('vehicles.edit', $vehicle));
        $this->assertNull($vehicle->refresh()->icon_path);
        Storage::disk('public')->assertMissing($second);
    }

    public function test_icon_upload_rejects_files_that_are_not_images(): void
    {
        Storage::fake('public');
        $this->seed();
        $vehicle = Vehicle::factory()->create();

        $this->actingAs(User::factory()->create())->post(route('vehicles.icon.store', $vehicle), [
            'icon' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('icon');

        $this->assertNull($vehicle->refresh()->icon_path);
    }
}
