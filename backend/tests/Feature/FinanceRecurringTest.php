<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FinanceAsset;
use App\Models\FinanceEntry;
use App\Models\FinanceGroup;
use App\Models\FinanceRecurring;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FinanceRecurringTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_monthly_payment_is_added_on_its_day_once_and_only_from_the_day_it_was_set_up(): void
    {
        $this->at('2026-12-16 10:00');
        $owner = $this->owner();
        $row = $this->row('Wave instalment');

        // Started in November, but set up on 16 December: November and 5 December are history.
        $this->post('/finance/recurring', ['finance_asset_id' => $row->id, 'category' => 'instalment', 'amount_thb' => 3200, 'day_of_month' => 5, 'starts_on' => '2026-11-01', 'note' => 'Bank'])
            ->assertRedirect();
        $plan = FinanceRecurring::query()->firstOrFail();
        $this->assertSame(0, FinanceEntry::query()->count());

        $this->at('2027-01-04 23:00');
        $this->artisan('finance:post-recurring')->assertSuccessful();
        $this->assertSame(0, FinanceEntry::query()->count());

        $this->at('2027-01-05 00:15');
        $this->artisan('finance:post-recurring')->assertSuccessful();
        $this->artisan('finance:post-recurring')->assertSuccessful();
        $entry = FinanceEntry::query()->sole();
        $this->assertSame(
            ['2027-01-05', 'instalment', 'expense', 3200, 'Bank', 'recurring', $plan->id],
            [substr((string) $entry->getRawOriginal('entry_on'), 0, 10), $entry->category->value, $entry->direction->value, $entry->amount_thb, $entry->note, $entry->source, $entry->recurring_id],
        );
        $log = AuditLog::query()->where('action', 'finance.entry.created')->sole();
        $this->assertSame('system', $log->getRawOriginal('actor_type'));

        // A changed plan changes the next months only.
        $this->put("/finance/recurring/{$plan->id}", ['finance_asset_id' => $row->id, 'category' => 'instalment', 'amount_thb' => 3500, 'day_of_month' => 5, 'starts_on' => '2026-11-01', 'ends_on' => '2027-02-28'])
            ->assertRedirect();
        $this->at('2027-04-10 09:00');
        $this->artisan('finance:post-recurring')->assertSuccessful();
        $this->assertSame(
            ['2027-01-05' => 3200, '2027-02-05' => 3500],
            FinanceEntry::query()->orderBy('entry_on')->get()
                ->mapWithKeys(fn (FinanceEntry $item): array => [substr((string) $item->getRawOriginal('entry_on'), 0, 10) => $item->amount_thb])
                ->all(),
        );

        // The row keeps its plan, so it cannot be removed; removing the plan keeps its amounts.
        $this->delete("/finance/rows/{$row->id}")->assertSessionHasErrors('row');
        $this->delete("/finance/recurring/{$plan->id}")->assertRedirect();
        $this->assertModelMissing($plan);
        $this->assertSame(2, FinanceEntry::query()->whereNull('recurring_id')->count());

        $this->assertSame(
            ['finance.recurring.created', 'finance.recurring.updated', 'finance.recurring.deleted'],
            AuditLog::query()->where('actor_admin_id', $owner->id)->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_a_day_past_the_end_of_a_short_month_falls_on_its_last_day(): void
    {
        $this->at('2027-01-20 10:00');
        $this->owner();
        $row = $this->row('Shop rent');

        $this->post('/finance/recurring', ['finance_asset_id' => $row->id, 'category' => 'rent', 'amount_thb' => 15000, 'day_of_month' => 31, 'starts_on' => '2027-01-01'])
            ->assertRedirect();
        $this->assertSame(0, FinanceEntry::query()->count());

        $this->at('2027-02-28 08:00');
        $this->artisan('finance:post-recurring')->assertSuccessful();
        $this->assertSame(['2027-01-31', '2027-02-28'], $this->dates());

        $this->at('2027-03-31 08:00');
        $this->artisan('finance:post-recurring')->assertSuccessful();
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], $this->dates());
    }

    public function test_plans_are_validated_and_listed_and_their_amounts_are_marked_on_the_year_sheet(): void
    {
        $this->at('2027-03-01 10:00');
        $this->owner();
        $row = $this->row('EXTRA');

        $this->post('/finance/recurring', ['finance_asset_id' => 999, 'category' => 'purchase', 'amount_thb' => 0, 'day_of_month' => 32, 'starts_on' => '2027-03-01', 'ends_on' => '2027-02-01'])
            ->assertSessionHasErrors(['finance_asset_id', 'category', 'amount_thb', 'day_of_month', 'ends_on']);

        // Saving a plan whose day is today adds today's payment straight away.
        $this->post('/finance/recurring', ['finance_asset_id' => $row->id, 'category' => 'ads', 'amount_thb' => 700, 'day_of_month' => 1, 'starts_on' => '2027-03-01'])
            ->assertRedirect();
        $this->assertSame(['2027-03-01'], $this->dates());

        $this->get('/finance/settings')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('recurring', 1)
            ->where('recurring.0.row_id', $row->id)
            ->where('recurring.0.day_of_month', 1)
            ->where('recurring.0.ends_on', null)
            ->where('rows.0.plans', 1));

        $this->get('/finance/year?year=2027&group=all')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sheet.rows.0.cells.2.service', 700)
            ->where('sheet.rows.0.cells.2.records.0.recurring', true));
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, (string) config('business.timezone')));
        // The finance password stays fresh for 15 minutes; every jump in time counts as typing it again.
        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    private function owner(): User
    {
        $owner = User::factory()->create();
        $owner->forceFill(['can_view_finance' => true])->save();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => now()->unix()]);

        return $owner;
    }

    private function row(string $label): FinanceAsset
    {
        $group = FinanceGroup::query()->firstOrCreate(['name' => 'My fleet'], ['in_owner_balance' => true, 'owner_share_percent' => 100]);

        return FinanceAsset::query()->create(['finance_group_id' => $group->id, 'kind' => 'general', 'label' => $label]);
    }

    /** @return list<string> */
    private function dates(): array
    {
        return FinanceEntry::query()->orderBy('entry_on')->get()
            ->map(fn (FinanceEntry $entry): string => substr((string) $entry->getRawOriginal('entry_on'), 0, 10))
            ->values()->all();
    }
}
