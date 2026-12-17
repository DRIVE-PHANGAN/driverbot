<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PartnerAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private function partner(bool $twoFactorConfirmed = true): User
    {
        $partner = User::factory()->create();
        $partner->forceFill([
            'can_delete_records' => false,
            'requires_two_factor' => true,
            'two_factor_secret' => $twoFactorConfirmed ? encrypt('secret') : null,
            'two_factor_confirmed_at' => $twoFactorConfirmed ? now() : null,
        ])->save();

        return $partner->fresh();
    }

    public function test_existing_administrators_keep_the_right_to_delete(): void
    {
        $owner = User::factory()->create();

        $this->assertTrue($owner->fresh()->can_delete_records);
        $this->assertFalse($owner->fresh()->requires_two_factor);
        $this->actingAs($owner)->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('adminCapabilities.delete_records', true));
    }

    public function test_partner_keeps_full_access_but_not_deletion(): void
    {
        $partner = $this->partner();

        $this->actingAs($partner)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('adminCapabilities.manage', true)
                ->where('adminCapabilities.delete_records', false));
        $this->actingAs($partner)->get('/vehicles')->assertOk();
        $this->actingAs($partner)->get('/bookings')->assertOk();
        $this->actingAs($partner)->get('/customers')->assertOk();
    }

    public function test_every_admin_delete_route_is_refused_for_the_partner(): void
    {
        $partner = $this->partner();
        $allowed = ['telegram.binding.destroy', 'passkey.destroy', 'trusted-devices.destroy', 'trusted-devices.destroy-all', 'vehicles.pricing-preset.detach'];
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            if (! in_array('DELETE', $route->methods(), true) || $name === null || in_array($name, $allowed, true)) {
                continue;
            }
            $uri = preg_replace('/\{[^}]+\}/', '1', $route->uri());
            if ($route->getName() === 'admin.website.media.destroy') {
                $uri = 'website/media/00000000-0000-4000-8000-000000000000';
            }
            if ($route->getName() === 'website-design.images.destroy') {
                $uri = 'settings/website-design/images/hero';
            }
            $status = $this->actingAs($partner)->delete('/'.ltrim((string) $uri, '/'))->status();
            $this->assertSame(403, $status, "{$name} answered {$status}");
            $checked++;
        }

        $this->assertGreaterThanOrEqual(10, $checked);
    }

    public function test_an_archived_vehicle_cannot_be_deleted_by_the_partner_but_can_by_the_owner(): void
    {
        $partner = $this->partner();
        $owner = User::factory()->create();
        $vehicle = Vehicle::factory()->create(['is_active' => false]);
        $vehicle->forceFill(['archived_at' => now()])->save();

        $this->actingAs($partner)->delete("/vehicles/{$vehicle->id}", ['confirmation' => $vehicle->name])->assertForbidden();
        $this->assertDatabaseHas('vehicles', ['id' => $vehicle->id]);

        $this->actingAs($owner)->delete("/vehicles/{$vehicle->id}", ['confirmation' => $vehicle->name])
            ->assertStatus(302);
    }

    public function test_a_partner_without_two_factor_sees_only_the_security_setup(): void
    {
        $partner = $this->partner(twoFactorConfirmed: false);

        $this->actingAs($partner)->get('/dashboard')->assertRedirect(route('security.edit'));
        $this->actingAs($partner)->get('/vehicles')->assertRedirect(route('security.edit'));
        $this->actingAs($partner)->post('/vehicles', [])->assertForbidden();
        $this->actingAs($partner)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))->assertOk();
    }

    public function test_the_partner_cannot_turn_two_factor_off(): void
    {
        $partner = $this->partner();

        $this->actingAs($partner)->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('two-factor.disable'))->assertForbidden();
        $this->assertNotNull($partner->fresh()->two_factor_confirmed_at);
    }

    public function test_the_flags_cannot_be_mass_assigned(): void
    {
        $partner = $this->partner();
        $partner->fill(['can_delete_records' => true, 'requires_two_factor' => false])->save();

        $this->assertFalse($partner->fresh()->can_delete_records);
        $this->assertTrue($partner->fresh()->requires_two_factor);
    }

    public function test_the_command_creates_a_partner_account(): void
    {
        $this->artisan('admin:partner', ['email' => 'partner@gmail.com', '--name' => 'Pi Cha', '--finance' => true])
            ->expectsQuestion('Password (minimum 12 characters)', 'Partner-Pass-2026!')
            ->assertSuccessful();

        $partner = User::query()->where('email', 'partner@gmail.com')->firstOrFail();
        $this->assertSame('full_admin', $partner->role);
        $this->assertSame('Pi Cha', $partner->name);
        $this->assertTrue($partner->is_active);
        $this->assertTrue($partner->can_view_finance);
        $this->assertFalse($partner->can_delete_records);
        $this->assertTrue($partner->requires_two_factor);
        $this->assertNotNull($partner->email_verified_at);
    }

    public function test_the_command_never_changes_an_existing_account(): void
    {
        $owner = User::factory()->create(['email' => 'owner@gmail.com']);

        $this->artisan('admin:partner', ['email' => 'owner@gmail.com'])->assertFailed();
        $this->assertTrue($owner->fresh()->can_delete_records);
    }
}
