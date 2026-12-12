<?php

namespace Tests\Feature;

use App\Models\AdminDisplayPreference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class DisplayPreferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_save_preferences(): void
    {
        $this->putJson('/display-preferences/finance_palette', ['value' => ['accent' => '#112233']])->assertUnauthorized();
    }

    public function test_each_administrator_saves_and_sees_only_their_own_preferences(): void
    {
        $owner = User::factory()->create();
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);

        $this->actingAs($owner)->putJson('/display-preferences/finance_palette', ['value' => ['accent' => '#112233']])->assertOk();
        $this->putJson('/display-preferences/finance_palette', ['value' => ['accent' => '#445566']])->assertOk();
        $this->putJson('/display-preferences/pricing_table_color_schemes', [
            'value' => [['name' => 'Night', 'values' => ['highlight' => '#ffd27a', 'row' => 22]]],
        ])->assertOk();
        $this->actingAs($reviewer)->putJson('/display-preferences/pricing_panel_order', ['value' => ['sheet', 'colors']])->assertOk();

        $this->assertSame(1, AdminDisplayPreference::query()->where('key', 'finance_palette')->count());

        $this->actingAs($owner)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('displayPreferences.finance_palette.accent', '#445566')
            ->where('displayPreferences.pricing_table_color_schemes.0.name', 'Night')
            ->missing('displayPreferences.pricing_panel_order'));
        $this->actingAs($reviewer)->get('/bookings')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('displayPreferences.pricing_panel_order', ['sheet', 'colors'])
            ->missing('displayPreferences.finance_palette'));
    }

    public function test_booking_page_panel_order_is_saved_per_administrator(): void
    {
        $owner = User::factory()->create();
        $order = ['main' => ['price', 'photos', 'contacts', 'details', 'history'], 'aside' => ['documents', 'customer', 'notes']];

        $this->actingAs($owner)->putJson('/display-preferences/booking_panel_order', ['value' => $order])->assertOk();

        $this->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('displayPreferences.booking_panel_order.main.0', 'price')
            ->where('displayPreferences.booking_panel_order.aside.0', 'documents'));
    }

    public function test_unknown_keys_and_oversized_or_scalar_values_are_refused(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->putJson('/display-preferences/something_else', ['value' => ['a' => 1]])->assertNotFound();
        $this->putJson('/display-preferences/finance_palette', ['value' => 'red'])->assertUnprocessable();
        $this->putJson('/display-preferences/finance_palette', ['value' => ['blob' => str_repeat('x', 20000)]])->assertUnprocessable();
        $this->assertSame(0, AdminDisplayPreference::query()->count());
    }
}
