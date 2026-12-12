<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vehicle;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VehicleCardDesignTest extends TestCase
{
    use RefreshDatabase;

    public function test_fleet_saves_and_shows_the_new_car_card_details(): void
    {
        $this->seed();
        $admin = User::factory()->create();
        $payload = [
            'external_code' => 'honda-hrv-test', 'type' => 'car', 'category_id' => null, 'name' => 'Honda HR-V, 1.5, Red, 2023',
            'inventory_code' => 'HRV-T', 'year' => 2023, 'brand' => 'Honda', 'model' => 'HR-V', 'trim' => 'RS', 'bags' => 4,
            'bluetooth' => true, 'rear_camera' => false, 'hybrid' => true, 'is_active' => true, 'is_visible_for_booking' => false, 'sort_order' => 10,
        ];

        $this->actingAs($admin)->post(route('vehicles.store'), $payload)->assertSessionHasNoErrors();
        $vehicle = Vehicle::query()->sole();
        $this->assertSame(['RS', 4, true, false, true], [$vehicle->trim, $vehicle->bags, $vehicle->bluetooth, $vehicle->rear_camera, $vehicle->hybrid]);
        $this->get(route('vehicles.edit', $vehicle))->assertInertia(fn (Assert $page) => $page
            ->where('vehicle.trim', 'RS')->where('vehicle.bags', 4)->where('vehicle.rear_camera', false));

        $this->patch(route('vehicles.update', $vehicle), [...$payload, 'trim' => str_repeat('x', 21), 'bags' => 21, 'hybrid' => 'maybe'])
            ->assertSessionHasErrors(['trim', 'bags', 'hybrid']);
        $this->patch(route('vehicles.update', $vehicle), [...$payload, 'trim' => null, 'bags' => null, 'bluetooth' => null])->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], [$vehicle->refresh()->trim, $vehicle->bags, $vehicle->bluetooth]);
    }

    public function test_new_design_car_card_shows_only_known_details(): void
    {
        config(['website.design' => 'v2']);
        $full = $this->card([
            'brand' => 'Honda', 'model' => 'HR-V', 'trim' => 'RS', 'category' => 'Midsize SUV', 'transmission' => 'automatic',
            'engine_cc' => 1598, 'seats' => 5, 'bags' => 4, 'bluetooth' => true, 'rear_camera' => true, 'hybrid' => true,
            'pricePreview' => ['day' => ['average_daily' => 1500, 'currency' => 'THB', 'total_days' => 5], 'month' => ['final_total' => 26000, 'currency' => 'THB']],
        ]);

        // The RS trim shows the owner's RS badge artwork; any other trim stays as text.
        $this->assertSame('Honda HR-V', $full->evaluate('string(//h3)'));
        $this->assertSame('RS', $full->evaluate('string(//h3/img[@class="car-card-trim-logo"]/@alt)'));
        $this->assertSame('/website/images/v2/trim-rs.webp', $full->evaluate('string(//h3/img/@src)'));
        $this->assertFileExists(public_path('website/images/v2/trim-rs.webp'));
        $sport = $this->card(['brand' => 'Toyota', 'model' => 'Yaris', 'trim' => 'Sport']);
        $this->assertSame('Sport', $sport->evaluate('string(//h3/span[@class="car-card-trim"])'));
        $this->assertSame(0.0, $sport->evaluate('count(//h3/img)'));
        $this->assertSame('Midsize SUV · Automatic', $full->evaluate('string(//p[@class="car-card-sub"]/span)'));
        $this->assertSame('Hybrid', $full->evaluate('string(//b[@class="car-card-hybrid"])'));
        $this->assertSame('1.598 cc', $full->evaluate('string((//dl[@class="car-card-chips"]//dd)[2])'));
        $features = [];
        foreach ($full->query('//ul[@class="car-card-features"]/li') as $item) {
            $features[] = trim($item->textContent);
        }
        $this->assertSame(['5 Seats', '4 Bags', 'Automatic', 'Bluetooth', 'Rear camera', 'Hybrid'], $features);
        $this->assertStringContainsString('1,500', $full->evaluate('string((//p[contains(@class,"car-card-price")])[1])'));
        $this->assertStringContainsString('26,000', $full->evaluate('string((//p[contains(@class,"car-card-price")])[2])'));

        $bare = $this->card(['name' => 'Toyota Corolla', 'rear_camera' => false]);
        $this->assertSame('Toyota Corolla', $bare->evaluate('string(//h3)'));
        $this->assertSame(0.0, $bare->evaluate('count(//ul[@class="car-card-features"])'));
        $this->assertSame(0.0, $bare->evaluate('count(//b[@class="car-card-hybrid"])'));
        $this->assertSame(2.0, $bare->evaluate('count(//p[contains(@class,"is-empty")])'));
    }

    public function test_classic_design_keeps_the_previous_car_card(): void
    {
        config(['website.design' => 'classic']);
        $card = $this->card(['brand' => 'Honda', 'model' => 'HR-V', 'trim' => 'RS', 'hybrid' => true]);

        $this->assertSame(0.0, $card->evaluate('count(//*[contains(@class,"car-card-v2")])'));
        $this->assertSame(1.0, $card->evaluate('count(//*[contains(@class,"source-catalog-card")])'));
    }

    public function test_new_design_keeps_scooter_cards_fixed_and_lets_car_cards_scale(): void
    {
        $css = (string) file_get_contents(resource_path('css/website-v2.css'));

        $this->assertStringContainsString('grid-template-columns: repeat(auto-fill, 430px);', $css);
        $this->assertStringContainsString('height: 227px;', $css);
        $this->assertStringContainsString('@container (min-width: 500px)', $css);
        $this->assertStringContainsString('grid-template-columns: repeat(3, minmax(0, 1fr));', $css);
        $this->assertStringContainsString('.catalog-mobile-grid {', $css);
    }

    /** @param  array<string, mixed>  $vehicle */
    private function card(array $vehicle): DOMXPath
    {
        $html = view('website.partials.card', [
            'vehicle' => array_replace([
                'id' => 1, 'type' => 'car', 'name' => 'Honda HR-V', 'brand' => null, 'model' => null, 'url' => '/en/vehicles/1-honda',
                'category' => null, 'primary_photo' => null, 'engine_cc' => null, 'year' => 2020, 'color' => null,
                'seats' => null, 'transmission' => null,
            ], $vehicle),
            't' => fn (string $key, array $replace = []) => __('website.'.$key, $replace, 'en'),
        ])->render();
        $document = new DOMDocument;
        $prior = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prior);

        return new DOMXPath($document);
    }
}
