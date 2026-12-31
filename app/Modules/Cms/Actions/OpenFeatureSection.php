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
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\NewContentSection;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;

/**
 * Gives a website that has a feature the content section the feature stands for: a top-level post category
 * of its own, the content_sections row bound to it and the ready-made categories under it, if the section
 * has any, each written in every language the website has enabled.
 *
 * Everything is written once, when the section is created. A website that has the section is left as
 * it is: a category delete leaves no trace, so categories that staff deleted or renamed cannot be told
 * from ones never made, and they must not come back. A category already at the section's address is
 * never taken over, and with nobody there to choose, neither is one that a redirect sends on or that
 * a page not yet published is written for; the new ones get the next free address. (A product not yet
 * published is not seen: this module may not read the catalog. Its editor then asks for another address.)
 *
 * The new categories have public pages at once.
 *
 * A system action with nobody to ask (no permission check). Runs inside the tenant context.
 */
abstract readonly class OpenFeatureSection
{
    use EditsTaxonomyTree;

    /** The log line of a website whose section could not be created. */
    public const string FAULT = 'Opening a content section failed for a site';

    private const string VOCABULARY = 'post_cat';

    /** The language a name is taken from when the website's language has none. */
    private const string SOURCE_LOCALE = 'vi';

    public function __construct(
        private Entitlement $entitlement,
        private SiteLocale $siteLocales,
        private RouteSync $routes,
        private TaxonomyPaths $paths,
        private CurrentSite $site,
        private Translator $translator,
        private NewContentSection $sections,
    ) {}

    /** The section's content_sections key. */
    abstract protected function key(): string;

    /** The feature that gives a website the section (FeatureRegistry). */
    abstract protected function feature(): string;

    /** The label stored with the section, for a website whose main language is $locale. */
    abstract protected function label(string $locale): string;

    /** The translation key that names the section's own category. */
    abstract protected function nameKey(): string;

    /**
     * The ready-made categories under it, in the order they are listed: the translation keys that name them.
     *
     * @return list<string>
     */
    abstract protected function childNameKeys(): array;

    /** Record in the website's activity that the section was created over the category $root. */
    abstract protected function recorded(Taxonomy $root): void;

    /** Whether handle() would write something for the current website. Reads only. */
    public function needed(): bool
    {
        // a website still being set up has no language yet, so nothing to name a category in
        return $this->entitlement->featureEnabled($this->feature()) && $this->siteLocales->enabled() !== [] && ! $this->sections->exists($this->key());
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
            if ($this->sections->exists($this->key())) {
                return false;
            }

            $last = Taxonomy::query()->where('vocabulary', self::VOCABULARY)->whereNull('parent_id')->max('position');
            $root = $this->category(null, $last === null ? 0 : Cast::int($last) + 1, $this->nameKey());

            $this->sections->append($this->key(), $this->label($this->siteLocales->default()), 'post', $root->id, 'entries');

            foreach ($this->childNameKeys() as $position => $nameKey) {
                $this->category($root->id, $position, $nameKey);
            }

            $this->recorded($root);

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

    /** The text of $key in $locale, or the Vietnamese one where that language has none. */
    protected function name(string $key, string $locale): string
    {
        $locale = $this->translator->has($key, $locale, false) ? $locale : self::SOURCE_LOCALE;

        return Cast::string($this->translator->get($key, [], $locale));
    }

    /** @param  array<string, mixed>  $meta */
    protected function audit(string $action, Taxonomy $root, array $meta = []): void
    {
        Audit::record($action, [
            'auditable_type' => Taxonomy::class,
            'auditable_id' => $root->id,
            'meta' => ['section' => $this->key(), ...$meta],
        ]);
    }
}
