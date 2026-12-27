<?php

namespace Tests\Feature\Settings;

use App\Domain\Availability\Services\TimelineColors;
use App\Models\AuditLog;
use App\Models\TimelineColorSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TimelineColorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_colors_are_global_audited_and_reset_to_defaults(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $otherAdmin = User::factory()->create();
        $this->actingAs($owner)->get(route('timeline-colors.edit'))
            ->assertRedirect(route('appearance.edit').'#timeline-colors');
        $this->get(route('appearance.edit'))->assertInertia(fn (Assert $page) => $page
            ->component('settings/Appearance')
            ->where('timeline_colors.revision', 0)
            ->where('timeline_colors.colors', TimelineColors::DEFAULTS)
            ->where('timeline_colors.defaults', TimelineColors::DEFAULTS)
            ->where('timeline_colors.themes', TimelineColors::THEME_DEFAULTS));

        $colors = array_replace(TimelineColors::DEFAULTS, ['completed' => '#123abc']);
        $this->patch(route('timeline-colors.update'), ['colors' => $colors, 'revision' => 0])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('appearance.edit');

        $this->actingAs($otherAdmin)->get(route('timeline.index'))->assertInertia(fn (Assert $page) => $page
            ->component('timeline/Index')
            ->where('status_colors.completed', '#123ABC')
            ->missing('status_colors.pending'));

        $audit = AuditLog::query()->where('action', 'timeline_colors_updated')->sole();
        $this->assertSame($owner->id, $audit->actor_admin_id);
        $this->assertSame(['colors' => TimelineColors::DEFAULTS, 'revision' => 0], $audit->old_values);
        $this->assertSame('#123ABC', $audit->new_values['colors']['completed']);
        $this->assertSame(1, $audit->new_values['revision']);

        $this->patch(route('timeline-colors.update'), ['colors' => TimelineColors::DEFAULTS, 'revision' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame([], app(TimelineColors::class)->overrides());
        $this->assertSame(['colors' => TimelineColors::DEFAULTS, 'revision' => 2], app(TimelineColors::class)->configuration());
    }

    public function test_each_design_style_keeps_its_own_palette(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $midnight = array_replace(TimelineColors::THEME_DEFAULTS['midnight'], ['active' => '#00ffaa']);

        $this->actingAs($owner)
            ->patch(route('timeline-colors.update'), ['colors' => $midnight, 'revision' => 0, 'theme' => 'midnight'])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('appearance.edit');

        $classic = array_replace(TimelineColors::DEFAULTS, ['pending' => '#111111']);
        $this->patch(route('timeline-colors.update'), ['colors' => $classic, 'revision' => 1])
            ->assertSessionHasNoErrors();

        $service = app(TimelineColors::class);
        $this->assertSame(['pending' => '#111111'], $service->overrides());
        $this->assertSame('#00FFAA', $service->themeColors()['midnight']['active']);
        $this->assertSame(TimelineColors::THEME_DEFAULTS['silver'], $service->themeColors()['silver']);

        $this->get(route('timeline.index'))->assertInertia(fn (Assert $page) => $page
            ->component('timeline/Index')
            ->where('status_colors.pending', '#111111')
            ->missing('status_colors.themes')
            ->where('theme_status_colors.midnight.active', '#00FFAA')
            ->where('theme_status_colors.obsidian', TimelineColors::THEME_DEFAULTS['obsidian']));

        $audit = AuditLog::query()->where('action', 'timeline_colors_updated')->orderBy('id')->first();
        $this->assertSame('midnight', $audit->new_values['theme']);

        // Restoring a style's starting palette removes its stored overrides.
        $this->patch(route('timeline-colors.update'), [
            'colors' => TimelineColors::THEME_DEFAULTS['midnight'], 'revision' => 2, 'theme' => 'midnight',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['pending' => '#111111'], TimelineColorSetting::query()->sole()->colors);

        $this->patch(route('timeline-colors.update'), [
            'colors' => TimelineColors::DEFAULTS, 'revision' => 3, 'theme' => 'neon',
        ])->assertSessionHasErrors('theme');
    }

    public function test_invalid_payload_and_stale_edits_do_not_change_colors(): void
    {
        $this->actingAs(User::factory()->create())->from(route('timeline-colors.edit'));
        $this->patch(route('timeline-colors.update'), [
            'colors' => array_replace(TimelineColors::DEFAULTS, ['active' => '#FFF', 'unknown' => '#123456']),
            'revision' => 0,
        ])->assertSessionHasErrors(['colors', 'colors.active']);
        $this->assertSame(0, TimelineColorSetting::query()->sole()->revision);

        $colors = array_replace(TimelineColors::DEFAULTS, ['active' => '#654321']);
        $this->patch(route('timeline-colors.update'), ['colors' => $colors, 'revision' => 0])
            ->assertSessionHasNoErrors();
        $this->patch(route('timeline-colors.update'), ['colors' => TimelineColors::DEFAULTS, 'revision' => 0])
            ->assertSessionHasErrors('revision');
        $this->assertSame(['active' => '#654321'], app(TimelineColors::class)->overrides());
        $this->assertSame(1, AuditLog::query()->where('action', 'timeline_colors_updated')->count());
    }

    public function test_guest_reviewer_and_unverified_admin_cannot_change_the_palette(): void
    {
        $payload = ['colors' => TimelineColors::DEFAULTS, 'revision' => 0];
        $this->get(route('timeline-colors.edit'))->assertRedirectToRoute('login');
        $this->patch(route('timeline-colors.update'), $payload)->assertRedirectToRoute('login');

        $this->actingAs(User::factory()->create(['role' => 'booking_reviewer']));
        $this->get(route('timeline-colors.edit'))->assertForbidden();
        $this->patch(route('timeline-colors.update'), $payload)->assertForbidden();

        $this->actingAs(User::factory()->unverified()->create());
        $this->get(route('timeline-colors.edit'))->assertRedirectToRoute('verification.notice');
        $this->patch(route('timeline-colors.update'), $payload)->assertRedirectToRoute('verification.notice');
    }
}
