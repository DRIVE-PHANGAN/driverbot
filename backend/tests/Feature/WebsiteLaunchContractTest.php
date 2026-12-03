<?php

namespace Tests\Feature;

use App\Domain\CustomerAuth\Services\CustomerAuthContext;
use App\Domain\CustomerAuth\Services\CustomerBotLogin;
use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use App\Domain\Website\WebsitePolicies;
use Illuminate\Contracts\View\Factory;
use Tests\TestCase;

class WebsiteLaunchContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance('env', 'production');
        config([
            'app.url' => 'https://admin.drivephangan.com',
            'website.domain' => 'drivephangan.com',
            'website.url' => 'https://drivephangan.com',
            'website.demo' => false,
            'website.block_outbound' => false,
            'website.preview.enabled' => false,
            'website.accepting_requests' => true,
            'website.policy_mode' => 'terms-only',
            'website.terms_version' => '2026-11-19',
            'website.rental_terms_release' => '2026-11-19',
            'website.policies' => [],
            'customer_auth.enabled' => true,
            'customer_auth.email.enabled' => true,
            'customer_auth.email.delivery_ready' => true,
            'customer_auth.bot.enabled' => true,
            'customer_auth.bot.username' => 'DrivePhangan_BookingsBot',
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'url' => null, 'scheme' => 'smtps'],
        ]);
    }

    public function test_bundled_terms_open_each_locale_without_asserting_privacy_approval(): void
    {
        foreach (['en', 'ru', 'uk'] as $locale) {
            $this->assertTrue(WebsitePolicies::bundledTerms($locale));
            $this->assertFalse(WebsitePolicies::privacyAvailable($locale));
            $this->assertTrue(WebsitePolicies::acceptingRequests($locale));
        }
    }

    public function test_closed_flag_and_wrong_version_keep_admission_closed(): void
    {
        config(['website.accepting_requests' => false]);
        $this->assertFalse(WebsitePolicies::acceptingRequests('en'));

        config(['website.accepting_requests' => true, 'website.terms_version' => 'unexpected']);
        $this->assertFalse(WebsitePolicies::bundledTerms('en'));
        $this->assertFalse(WebsitePolicies::acceptingRequests('en'));
    }

    public function test_missing_terms_view_keeps_admission_closed(): void
    {
        $view = $this->createMock(Factory::class);
        $view->method('exists')->willReturn(false);
        $this->app->instance('view', $view);

        $this->assertFalse(WebsitePolicies::acceptingRequests('en'));
    }

    public function test_default_privacy_requirement_and_unknown_mode_fail_closed(): void
    {
        config(['website.policy_mode' => 'terms-and-privacy']);
        $this->assertFalse(WebsitePolicies::acceptingRequests('en'));

        config(['website.policies.privacy.en' => 'fixture privacy']);
        $this->assertTrue(WebsitePolicies::acceptingRequests('en'));

        config(['website.policy_mode' => 'unknown']);
        $this->assertFalse(WebsitePolicies::acceptingRequests('en'));
    }

    public function test_production_mail_origin_is_apex_and_delivery_readiness_is_required(): void
    {
        $this->assertSame('https://drivephangan.com', (new CustomerAuthContext)->origin());
        $this->assertTrue((new CustomerEmailAuth)->enabled());
        $this->assertTrue((new CustomerBotLogin)->enabled());

        config(['customer_auth.email.delivery_ready' => false]);
        $this->assertFalse((new CustomerEmailAuth)->enabled());
    }
}
