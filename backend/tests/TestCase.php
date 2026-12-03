<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        // Symfony retains trusted-host patterns statically. Each disposable
        // Laravel application must start without the previous fixture's hosts;
        // the real TrustHosts middleware still installs this fixture's policy.
        SymfonyRequest::setTrustedHosts([]);
        parent::setUp();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
