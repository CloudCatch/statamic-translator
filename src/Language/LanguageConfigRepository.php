<?php
declare(strict_types=1);

namespace Localepro\Statamic\Language;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Localepro\Statamic\Support\Locales;

/**
 * The addon's settings.
 *
 * Three layers, later ones winning: defaults in code, the published
 * `config/localepro.php`, and whatever was saved from the control panel.
 */
final class LanguageConfigRepository
{
    /**
     * The two registers a provider with a formal and informal voice understands.
     *
     * @var string[]
     */
    public const REGISTERS = ['more', 'less'];

    public const REGISTER_FORMAL   = 'more';
    public const REGISTER_INFORMAL = 'less';

    public const DEFAULTS = [
        'source'                            => 'en',
        'enabled'                           => [],
        'fallback'                          => 'source',
        'immediate'                         => true,
        'debug'                             => false,
        'mt_provider'                       => 'auto',
        'microsoft_region'                  => '',
        'microsoft_cloud'                   => '',
        'formality'                         => [],
        'mt_quality_first_view'             => false,
        'quality_upgrade'                   => false,
        'warmup'                            => false,
        'protected_terms'                   => [],
        'glossary'                          => [],
        'brand_voice'                       => '',
        'language_instructions'             => [],
        'monthly_character_limit'           => 0,
        'allow_provider_outside_production' => false,
        'ignore_paths'                      => [],
    ];

    /** @var array<string, mixed>|null */
    private ?array $resolved = null;

    public static function table(): string
    {
        return config('localepro.table_prefix', 'localepro_') . 'settings';
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $settings = self::DEFAULTS;

        foreach (self::DEFAULTS as $key => $default) {
            $configured = config('localepro.' . $key);

            if ($configured !== null) {
                $settings[$key] = $configured;
            }
        }

        foreach ($this->stored() as $key => $value) {
            if (array_key_exists($key, self::DEFAULTS)) {
                $settings[$key] = $value;
            }
        }

        $settings['source']  = (string) ($settings['source'] ?: 'en');
        $settings['enabled'] = array_values(array_filter(
            array_map('strval', (array) $settings['enabled']),
            fn (string $locale): bool => $locale !== '' && $locale !== $settings['source']
        ));

        $settings['glossary'] = Glossary::sanitize((array) $settings['glossary'], $settings['enabled']);

        return $this->resolved = $settings;
    }

    public function source(): string
    {
        return $this->all()['source'];
    }

    /**
     * @return string[]
     */
    public function enabled(): array
    {
        return $this->all()['enabled'];
    }

    public function isEnabled(string $locale): bool
    {
        return in_array($locale, $this->enabled(), true);
    }

    public function formality(string $locale): string
    {
        $register = $this->all()['formality'][Locales::normalize($locale)] ?? '';

        return in_array($register, self::REGISTERS, true) ? $register : '';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function glossary(): array
    {
        return (array) $this->all()['glossary'];
    }

    public function brandVoice(): string
    {
        return (string) $this->all()['brand_voice'];
    }

    public function instructions(string $locale): string
    {
        return (string) ($this->all()['language_instructions'][$locale] ?? '');
    }

    /**
     * Save settings from the control panel.
     *
     * @param array<string, mixed> $data Only known keys are kept.
     */
    public function save(array $data): void
    {
        $enabled = $this->enabled();

        foreach (array_intersect_key($data, self::DEFAULTS) as $key => $value) {
            if ($key === 'glossary') {
                $value = Glossary::sanitize((array) $value, array_key_exists('enabled', $data) ? (array) $data['enabled'] : $enabled);
            }

            DB::table(self::table())->updateOrInsert(
                ['key' => $key],
                ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]
            );
        }

        $this->resolved = null;
    }

    public function flush(): void
    {
        $this->resolved = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        try {
            if (! Schema::hasTable(self::table())) {
                return [];
            }

            $stored = [];

            foreach (DB::table(self::table())->get() as $row) {
                $stored[$row->key] = json_decode((string) $row->value, true);
            }

            return $stored;
        } catch (\Throwable) {
            return [];
        }
    }
}
