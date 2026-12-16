<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;

/**
 * The Azure region is stored the way the header wants it, or not at all.
 *
 * @covers \CloudCatch\StatamicTranslator\Language\LanguageConfigRepository
 */
final class LanguageConfigRegionTest extends TestCase
{
    /**
     * The stored region after saving one.
     *
     * @param  mixed  $region  What was submitted.
     */
    private function stored(mixed $region): string
    {
        Options::set(['source' => 'en']);

        $config = new LanguageConfigRepository;
        $config->save(['microsoft_region' => $region]);

        return $config->all()['microsoft_region'];
    }

    public function test_a_global_resource_has_no_region(): void
    {
        Options::set(['source' => 'en']);

        $this->assertSame('', (new LanguageConfigRepository)->all()['microsoft_region']);
    }

    public function test_the_portal_spelling_becomes_the_wire_spelling(): void
    {
        $this->assertSame('westeurope', $this->stored(' West Europe '));
        $this->assertSame('eastus2', $this->stored('eastus2'));
    }

    public function test_anything_that_is_not_a_region_is_dropped_rather_than_sent(): void
    {
        $this->assertSame('', $this->stored('west-europe'));
        $this->assertSame('', $this->stored('<script>'));
        $this->assertSame('', $this->stored('x'));
        $this->assertSame('', $this->stored(['westeurope']));
    }

    public function test_the_cloud_is_kept_only_when_it_names_one(): void
    {
        Options::set(['source' => 'en']);

        $config = new LanguageConfigRepository;
        $config->save(['microsoft_cloud' => 'Government']);

        $this->assertSame('government', $config->all()['microsoft_cloud']);

        $config->save(['microsoft_cloud' => 'azure']);

        $this->assertSame('', $config->all()['microsoft_cloud']);
    }
}
