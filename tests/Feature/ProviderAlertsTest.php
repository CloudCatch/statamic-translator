<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Providers\ProviderAlerts;
use CloudCatch\StatamicTranslator\Providers\ProviderCircuit;
use CloudCatch\StatamicTranslator\Providers\ProviderError;
use CloudCatch\StatamicTranslator\Tests\TestCase;

final class ProviderAlertsTest extends TestCase
{
    public function test_a_rejected_key_or_spent_quota_is_reported_but_an_outage_is_not(): void
    {
        $provider = $this->useMockProvider();
        $id       = $provider->getId();
        $circuit  = app(ProviderCircuit::class);

        $this->assertSame([], app(ProviderAlerts::class)->all());

        $circuit->trip($id, ProviderError::UNAVAILABLE);
        $this->assertSame([], app(ProviderAlerts::class)->all());

        $circuit->trip($id, ProviderError::AUTH);
        $alerts = app(ProviderAlerts::class)->all();
        $this->assertCount(1, $alerts);
        $this->assertSame('auth', $alerts[0]['reason']);
        $this->assertStringContainsString('rejected the API key', $alerts[0]['message']);

        $circuit->trip($id, ProviderError::QUOTA);
        $this->assertStringContainsString('quota', app(ProviderAlerts::class)->all()[0]['message']);
    }

    public function test_a_rejected_key_stops_counting_once_the_key_changes(): void
    {
        $id = $this->useMockProvider()->getId();

        config(['translator.providers.' . $id . '.api_key' => 'old']);
        app(ProviderCircuit::class)->trip($id, ProviderError::AUTH);
        $this->assertTrue(app(ProviderCircuit::class)->isOpen($id));

        config(['translator.providers.' . $id . '.api_key' => 'new']);
        $this->assertFalse(app(ProviderCircuit::class)->isOpen($id));
    }
}
