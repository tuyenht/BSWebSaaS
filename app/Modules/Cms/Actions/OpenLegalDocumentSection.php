<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Actions\Taxonomies\Concerns\EditsTaxonomyTree;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\NewContentSection;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;

/**
 * Gives a website whose plan includes the «Văn bản» section that section: a top-level post category
 * of its own, the content_sections row bound to it, and the ready-made kinds of document under it,
 * each written in every language the website has enabled.
 *
 * Everything is written once, when the section is created. A website that has the section is left as
 * it is: a category delete leaves no trace, so kinds that staff deleted or renamed cannot be told
 * from kinds never made, and they must not come back. A category already at the section's address is
 * never taken over, and with nobody there to choose, neither is one that a redirect sends on or that
 * a page not yet published is written for; the new ones get the next free address. (A product not yet
 * published is not seen: this module may not read the catalog. Its editor then asks for another address.)
 *
 * The new categories have public pages at once, in the sitemap too.
 *
 * A system action with nobody to ask (no permission check). Runs inside the tenant context.
 */
final readonly class OpenLegalDocumentSection
{
    use EditsTaxonomyTree;

    private const string VOCABULARY = 'post_cat';

    private const string LABEL = 'Văn bản';

    /** The language a name is taken from when the website's language has none. */
    private const string SOURCE_LOCALE = 'vi';

    private const string NAME_KEY = 'section.legal_documents';

    /** The ready-made kinds, in the order they are listed: legal_documents.kind.{kind}. */
    private const array KINDS = [
        'law', 'decree', 'circular', 'resolution', 'decision', 'directive',
        'plan', 'official_letter', 'announcement', 'regulation', 'charter',
    ];

    public function __construct(
        private LegalDocumentSection $section,
        private SiteLocale $siteLocales,
        private RouteSync $routes,
        private TaxonomyPaths $paths,
        private CurrentSite $site,
        private Translator $translator,
        private NewContentSection $sections,
    ) {}

    /** Whether handle() would write something for the current website. Reads only. */
    public function needed(): bool
    {
        // a website still being set up has no language yet, so nothing to name a category in
        return $this->section->enabled() && $this->siteLocales->enabled() !== [] && ! $this->sections->exists(LegalDocumentSection::KEY);
    }

    /**
     * True when the section was created.
     *
     * @throws TaxonomyChangeRejectedException
     */
    public function handle(): bool
    {
        if (! $this->needed()) {
            return false;
        }

        return DB::transaction(function (): bool {
            $this->lockTree($this->site->id());
            // Another run may have created it while this one waited for the lock.
            if ($this->sections->exists(LegalDocumentSection::KEY)) {
                return false;
            }

            $last = Taxonomy::query()->where('vocabulary', self::VOCABULARY)->whereNull('parent_id')->max('position');
            $root = $this->category(null, $last === null ? 0 : Cast::int($last) + 1, self::NAME_KEY);

            $this->sections->append(LegalDocumentSection::KEY, self::LABEL, 'post', $root->id, 'entries');

            foreach (self::KINDS as $position => $kind) {
                $this->category($root->id, $position, 'legal_documents.kind.'.$kind);
            }

            Audit::record('cms.legal_documents.section_opened', [
                'auditable_type' => Taxonomy::class,
                'auditable_id' => $root->id,
                'meta' => ['section' => LegalDocumentSection::KEY, 'kinds' => count(self::KINDS)],
            ]);

            return true;
        });
    }

    private function category(?int $parentId, int $position, string $nameKey): Taxonomy
    {
        $taxonomy = Taxonomy::query()->create(['vocabulary' => self::VOCABULARY, 'parent_id' => $parentId, 'position' => $position]);
        $this->paths->refreshBranch($taxonomy->id);

        $enabled = $this->siteLocales->enabled();
        $names = [];
        $slugs = [];
        foreach ($enabled as $locale) {
            $name = $this->name($nameKey, $locale);
            $names[$locale] = $name;
            // A name that cannot be read into Latin letters correctly (kanji) takes its address from the Vietnamese one.
            $from = Slugger::needsManualInput($name, $locale) ? $this->name($nameKey, self::SOURCE_LOCALE) : $name;
            $slugs[$locale] = $this->freeSlugFrom($from, $locale, $taxonomy->id, static fn (string $slug): array => [
                ...Slugger::takenAmong(Redirect::query()->where('locale', $locale), 'from_path', $slug, '/'),
                ...Slugger::takenAmong(EntryTranslation::query()->where('locale', $locale), 'slug', $slug),
            ]);
        }
        $this->saveTranslations($taxonomy, $this->translations(new TaxonomyData($names, $slugs), [], $enabled, $taxonomy->id), $this->routes);

        return $taxonomy;
    }

    private function name(string $key, string $locale): string
    {
        $locale = $this->translator->has($key, $locale, false) ? $locale : self::SOURCE_LOCALE;

        return Cast::string($this->translator->get($key, [], $locale));
    }
}
