<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Providers\ProviderError;
use PHPUnit\Framework\TestCase;

/**
 * Quota is not a 429. These are the shapes that decide whether the next visitor
 * is allowed to call the provider at all.
 *
 * @covers \CloudCatch\StatamicTranslator\Providers\ProviderError
 */
final class ProviderErrorTest extends TestCase
{
    public function test_deepl_quota_is_quota(): void
    {
        $this->assertSame(ProviderError::QUOTA, ProviderError::classify(456, 'Quota exceeded'));
    }

    public function test_google_daily_limit_is_quota(): void
    {
        $this->assertSame(
            ProviderError::QUOTA,
            ProviderError::classify(403, 'dailyLimitExceeded')
        );
    }

    public function test_google_resource_exhausted_is_quota(): void
    {
        $this->assertSame(
            ProviderError::QUOTA,
            ProviderError::classify(429, 'RESOURCE_EXHAUSTED')
        );
    }

    public function test_microsofts_spent_free_tier_is_quota(): void
    {
        $this->assertSame(
            ProviderError::QUOTA,
            ProviderError::classify(403, "The operation isn't allowed because the subscription has exceeded its free quota.")
        );
    }

    public function test_a_plain_429_is_a_throttle(): void
    {
        $this->assertSame(ProviderError::THROTTLED, ProviderError::classify(429, 'Too many requests'));
    }

    public function test_a_rate_limit_message_is_still_a_throttle(): void
    {
        // The word "limit" on its own must not promote a 429 into a monthly pause.
        $this->assertSame(ProviderError::THROTTLED, ProviderError::classify(429, 'Rate limit exceeded'));
    }

    public function test_a_503_is_unavailable(): void
    {
        $this->assertSame(ProviderError::UNAVAILABLE, ProviderError::classify(503, 'Service Unavailable'));
    }

    public function test_a_transport_failure_is_unavailable(): void
    {
        $this->assertSame(ProviderError::UNAVAILABLE, ProviderError::classify(0, 'Operation timed out', true));
    }

    public function test_an_ordinary_400_does_not_trip_anything(): void
    {
        $this->assertSame('', ProviderError::classify(400, 'Bad request'));
    }

    public function test_a_200_is_not_an_error(): void
    {
        $this->assertSame('', ProviderError::classify(200, ''));
    }

    public function test_a_rejected_key_is_an_auth_error(): void
    {
        $this->assertSame(ProviderError::AUTH, ProviderError::classify(403, 'Forbidden'));
        $this->assertSame(ProviderError::AUTH, ProviderError::classify(401, 'Access denied due to invalid subscription key.'));
        $this->assertSame(ProviderError::AUTH, ProviderError::classify(400, 'API key not valid. Please pass a valid API key.'));
        $this->assertSame('', ProviderError::classify(400, 'Bad request'));
    }
}
