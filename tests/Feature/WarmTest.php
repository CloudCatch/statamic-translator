<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\Tables;
use CloudCatch\StatamicTranslator\Jobs\WarmEntry;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class WarmTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->useMockProvider();
        $this->makeEntry('about', 'About us');
    }

    public function test_the_command_translates_every_page_into_every_language(): void
    {
        $this->artisan('translator:warm')->expectsOutputToContain('Warmed 2 page(s)')->assertSuccessful();

        $this->assertSame(['es', 'fr'], DB::table(Tables::translations())->distinct()->orderBy('locale')->pluck('locale')->all());
    }

    public function test_a_page_a_rule_hides_is_not_warmed(): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'excluded_paths' => [[
            'operator' => 'START_WITH', 'value' => '/about', 'languages' => ['fr'], 'behavior' => 'not_found', 'hide_switcher' => false,
        ]]]);

        $this->artisan('translator:warm')->expectsOutputToContain('Warmed 1 page(s); 1 not offered')->assertSuccessful();
    }

    public function test_an_unserved_language_is_refused(): void
    {
        $this->artisan('translator:warm', ['--locale' => 'de'])->assertFailed();
    }

    public function test_saving_an_entry_queues_a_warm_up_only_when_switched_on(): void
    {
        Queue::fake();

        $this->makeEntry('one', 'One');
        Queue::assertNotPushed(WarmEntry::class);

        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'warmup' => true]);
        $this->makeEntry('two', 'Two');

        Queue::assertPushed(WarmEntry::class);
    }
}
