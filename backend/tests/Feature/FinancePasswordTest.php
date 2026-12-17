<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireFinancePassword;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_asks_for_the_password_again_even_after_login(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->get('/finance/year?year=2027')
            ->assertRedirect(route('password.confirm'))
            ->assertSessionHas('url.intended', url('/finance/year?year=2027'));

        // The right is checked first: other administrators are refused, not asked for a password.
        $this->actingAs(User::factory()->create())->get('/finance')->assertForbidden();
    }

    public function test_the_password_opens_finance_for_fifteen_minutes(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->post(route('password.confirm.store'), ['password' => 'wrong'])
            ->assertSessionHasErrors('password');
        $this->get('/finance')->assertRedirect(route('password.confirm'));

        $this->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertRedirect(url('/finance'));
        $this->get('/finance')->assertOk();
        $this->get('/finance/year')->assertOk();

        $this->travel(RequireFinancePassword::TIMEOUT_SECONDS + 1)->seconds();
        $this->get('/finance')->assertRedirect(route('password.confirm'));
        // Other admin pages keep the standard, longer confirmation.
        $this->get('/dashboard')->assertOk();
    }

    public function test_a_form_sent_after_the_time_ran_out_is_not_saved_or_replayed(): void
    {
        $owner = $this->owner();
        $scooter = Vehicle::factory()->create();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time() - RequireFinancePassword::TIMEOUT_SECONDS - 5])
            ->put("/finance/vehicles/{$scooter->id}/purchase", ['purchase_price_thb' => 40000])
            ->assertRedirect(route('password.confirm'))
            ->assertSessionHas('url.intended', route('finance.index'));
        $this->assertDatabaseMissing('vehicle_finance_profiles', ['vehicle_id' => $scooter->id]);

        $this->putJson("/finance/vehicles/{$scooter->id}/purchase", ['purchase_price_thb' => 40000])->assertStatus(423);
    }

    private function owner(): User
    {
        $owner = User::factory()->create();
        $owner->forceFill(['can_view_finance' => true])->save();

        return $owner;
    }
}
