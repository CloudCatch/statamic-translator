<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http\Controllers\CP;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Language\SlugService;
use CloudCatch\StatamicTranslator\Support\CpAccess;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Translation\TranslationService;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Http\Controllers\CP\CpController;

/**
 * The address each page has in each language.
 */
class UrlsController extends CpController
{
    private const PER_PAGE = 25;

    public function __construct(
        Request $request,
        private readonly SlugService $slugs,
        private readonly SlugIndexRepository $index,
        private readonly LanguageConfigRepository $config,
        private readonly TranslationService $translator,
        private readonly \CloudCatch\StatamicTranslator\Database\PageModeRepository $modes
    ) {
        parent::__construct($request);
    }

    public function index(): Response
    {
        CpAccess::authorize(CpAccess::SLUGS);

        return Inertia::render('translator::Urls/Index', [
            'providerAlerts' => app(\CloudCatch\StatamicTranslator\Providers\ProviderAlerts::class)->all(),
            'locales'     => array_map(fn (string $code): array => [
                'code'   => $code,
                'name'   => Locales::label($code),
                'native' => Locales::native($code),
                'prefix' => $this->prefixFor($code),
            ], $this->config->enabled()),
            'collections' => Collection::all()->map(fn ($c): array => ['handle' => $c->handle(), 'title' => $c->title()])->values(),
            'taxonomies'  => Taxonomy::all()->map(fn ($t): array => ['handle' => $t->handle(), 'title' => $t->title()])->values(),
            'urls'        => [
                'list'    => cp_route('translator.urls.list'),
                'item'    => cp_route('translator.urls.update', ['type' => '__TYPE__', 'id' => '__ID__', 'locale' => '__LOCALE__']),
                'availability' => cp_route('translator.urls.availability', ['type' => '__TYPE__', 'id' => '__ID__', 'locale' => '__LOCALE__']),
                'suggest' => cp_route('translator.urls.suggest'),
            ],
        ]);
    }

    /**
     * Entries or terms, each with the slug it has in every language.
     */
    public function list(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::SLUGS);

        $type   = $request->query('type') === 'term' ? 'term' : 'entry';
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $source = (string) $request->query('source', '');
        $page   = max(1, (int) $request->query('page', 1));

        $items = $type === 'term' ? $this->terms($source) : $this->entries($source);

        if ($search !== '') {
            $items = $items->filter(fn (array $item): bool => str_contains(mb_strtolower($item['title'] . ' ' . $item['slug']), $search));
        }

        $total = $items->count();
        $slice = $items->forPage($page, self::PER_PAGE)->values();

        $known    = [];
        $disabled = $this->modes->disabledForMany($type, $slice->pluck('id')->all());

        foreach ($slice as $item) {
            $known[$item['id']] = $this->index->localesFor($type === 'term' ? 'term' : 'entry', $item['id']);
        }

        return response()->json([
            'data' => $slice->map(fn (array $item): array => $item + [
                'translated' => (object) ($known[$item['id']] ?? []),
                'disabled'   => $disabled[$item['id']] ?? [],
            ])->all(),
            'meta' => ['total' => $total, 'page' => $page, 'perPage' => self::PER_PAGE, 'lastPage' => max(1, (int) ceil($total / self::PER_PAGE))],
        ]);
    }

    public function update(Request $request, string $type, string $id, string $locale): JsonResponse
    {
        CpAccess::authorize(CpAccess::SLUGS);

        abort_unless($this->config->isEnabled($locale), 422, 'That language is not one the site is translated into.');

        $object = $type === 'term' ? Term::find($id) : Entry::find($id);

        abort_if($object === null, 404);

        $stored = $this->slugs->set($object, $locale, (string) $request->input('slug', ''));

        return response()->json(['slug' => $stored, 'url' => $stored === '' ? null : $this->prefixFor($locale) . '/' . $stored]);
    }

    /**
     * Switch a page off for a language, or back on.
     *
     * A page that is off answers 404 under that language's prefix and is left out of the alternates,
     * the switcher and the language redirect.
     */
    public function availability(Request $request, string $type, string $id, string $locale): JsonResponse
    {
        CpAccess::authorize(CpAccess::SLUGS);

        abort_unless($this->config->isEnabled($locale), 422, 'That language is not one the site is translated into.');

        $object = $type === 'term' ? Term::find($id) : Entry::find($id);

        abort_if($object === null, 404);

        $this->modes->set($type, $id, $locale, $request->boolean('disabled'));

        return response()->json(['disabled' => $this->modes->disabledLocales($type, $id)]);
    }

    /**
     * Machine-translate the words of slugs that have none yet, for one language and one page of results.
     *
     * A suggestion, never a decision: nothing is stored here. The editor reads the proposals and
     * saves the ones they want.
     */
    public function suggest(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::SLUGS);

        $locale = (string) $request->input('locale');
        $items  = array_slice((array) $request->input('items', []), 0, 50);

        abort_unless($this->config->isEnabled($locale), 422, 'That language is not one the site is translated into.');

        $phrases = [];

        foreach ($items as $item) {
            if (is_array($item) && isset($item['id'], $item['slug'])) {
                $phrases[(string) $item['id']] = str_replace('-', ' ', (string) $item['slug']);
            }
        }

        $translated = $this->translator->translateStrings(array_values($phrases), $locale);
        $out        = [];

        foreach ($phrases as $id => $phrase) {
            $slug = isset($translated[$phrase]) ? SlugService::fromText($translated[$phrase]) : '';

            if ($slug !== '') {
                $out[$id] = $slug;
            }
        }

        return response()->json(['suggestions' => (object) $out]);
    }

    private function prefixFor(string $locale): string
    {
        return '/' . app(\CloudCatch\StatamicTranslator\Routing\Router::class)->slugs()->slug($locale);
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function entries(string $collection)
    {
        $query = Entry::query()->where('published', true);

        if ($collection !== '') {
            $query->where('collection', $collection);
        }

        return $query->get()
            ->filter(fn ($entry): bool => $entry->url() !== null)
            ->map(fn ($entry): array => [
                'id'         => (string) $entry->id(),
                'title'      => (string) ($entry->get('title') ?? $entry->slug()),
                'slug'       => (string) $entry->slug(),
                'url'        => (string) $entry->url(),
                'group'      => (string) $entry->collectionHandle(),
            ])
            ->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function terms(string $taxonomy)
    {
        $query = Term::query();

        if ($taxonomy !== '') {
            $query->where('taxonomy', $taxonomy);
        }

        return $query->get()
            ->map(fn ($term): array => [
                'id'    => (string) $term->id(),
                'title' => (string) $term->title(),
                'slug'  => (string) $term->slug(),
                'url'   => (string) ($term->url() ?? ''),
                'group' => (string) $term->taxonomyHandle(),
            ])
            ->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }
}
