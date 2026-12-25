<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions\Taxonomies\Concerns;

use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Theme\Rendering\TemplateCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Shared steps of the actions that change a site's categories. Callers run inside a transaction and
 * the tenant context.
 */
trait EditsTaxonomyTree
{
    /**
     * Who may change categories at all: the signed-in person needs `taxonomies.manage`
     * (TaxonomyPolicy::manage; super_admin passes through Gate::before). With nobody signed in —
     * the console, provisioning — there is nobody to ask, the same rule the category limits follow
     * (CategoryLimitGuard). A member limited to some categories is then held inside them by
     * CategoryLimitGuard, which names the reason (outside_category_limits).
     *
     * @throws AuthorizationException
     */
    private function authorizeManage(): void
    {
        $user = Auth::user();
        if ($user instanceof User) {
            Gate::forUser($user)->authorize('manage', Taxonomy::class);
        }
    }

    /**
     * Serialise category edits per site: two editors moving or deleting categories at once must not
     * interleave their depth, loop and sibling-order checks.
     */
    private function lockTree(int $siteId): void
    {
        TaxonomyTree::lock($siteId);
    }

    /**
     * The category as it is now, read inside the lock — and only if it is on this site: RLS and the
     * site scope hide another site's rows, so a category from elsewhere is refused with $reason.
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function reload(Taxonomy $taxonomy, string $reason): Taxonomy
    {
        return Taxonomy::query()->whereKey($taxonomy->id)->first() ?? throw new TaxonomyChangeRejectedException($reason);
    }

    /**
     * The children of $parentId in one vocabulary (the top-level categories when null), in order.
     *
     * @return list<int>
     */
    private function siblings(string $vocabulary, ?int $parentId, ?int $except = null): array
    {
        $ids = Taxonomy::query()
            ->where('vocabulary', $vocabulary)
            ->when($parentId === null, fn ($query) => $query->whereNull('parent_id'), fn ($query) => $query->where('parent_id', $parentId))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->orderBy('position')->orderBy('id')
            ->pluck('id')->all();

        return array_values(array_map(static fn (mixed $id): int => Cast::int($id), $ids));
    }

    /**
     * Put these categories under $parentId, numbered 0..n in this order, so positions never keep
     * gaps or duplicates. Only rows that actually change are written.
     *
     * @param  list<int>  $order
     */
    private function renumber(?int $parentId, array $order): void
    {
        $current = Taxonomy::query()->whereKey($order)->get(['id', 'parent_id', 'position'])->keyBy('id');

        foreach ($order as $position => $id) {
            $row = $current->get($id);
            if ($row instanceof Taxonomy && ($row->parent_id !== $parentId || $row->position !== $position)) {
                Taxonomy::query()->whereKey($id)->update(['parent_id' => $parentId, 'position' => $position]);
            }
        }
    }

    /**
     * The per-language name and slug to save: each language one the site writes in, each name
     * valid, each slug valid — a slug not given keeps the current one, an emptied one is made again from the name, and one is made from the name for
     * a language the category is not written in yet. A current slug is kept as it is even when older
     * than today's slug rules, so renaming a category never forces its address to change. A
     * description, Google title/description or card label given for a language is cleaned and checked
     * (description_invalid, seo_invalid, card_label_invalid) and saved, '' clearing it; one not given
     * is left as it is.
     *
     * @param  array<string, TaxonomyTranslation>  $existing  locale → current translation
     * @param  list<string>  $enabled  the languages the site writes in
     * @param  int|null  $ownId  the category being saved, whose own slug and route never count as taken
     * @return array<string, array{name: string, slug: string, description?: string|null, seo_title?: string|null, seo_description?: string|null, card_label?: string|null}>
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function translations(TaxonomyData $data, array $existing, array $enabled, ?int $ownId = null): array
    {
        $clean = [];
        $locales = array_unique([
            ...array_keys($data->names), ...array_keys($data->slugs), ...array_keys($data->descriptions),
            ...array_keys($data->seoTitles), ...array_keys($data->seoDescriptions), ...array_keys($data->cardLabels),
        ]);

        foreach ($locales as $locale) {
            $locale = (string) $locale;
            if (! in_array($locale, $enabled, true)) {
                throw new TaxonomyChangeRejectedException('locale_invalid');
            }
            $current = $existing[$locale] ?? null;

            $name = TaxonomyRules::name($data->names[$locale] ?? $current->name ?? '')
                ?? throw new TaxonomyChangeRejectedException('name_invalid');

            $given = trim($data->slugs[$locale] ?? '');
            // A slug left out keeps the current one; one given EMPTY (the person emptied the field) is made again from the name.
            $kept = $given === '' ? ! array_key_exists($locale, $data->slugs) : $given === $current?->slug;
            if ($current !== null && $kept) {
                $slug = $current->slug;
            } else {
                // A slug the person typed is kept as typed (a taken one is refused later as slug_taken);
                // one the system makes from the name gets -2, -3… when it is taken.
                $slug = TaxonomyRules::slug($given !== '' ? $given : $this->freeSlugFrom($name, $locale, $ownId))
                    ?? throw new TaxonomyChangeRejectedException('slug_invalid');
            }

            $clean[$locale] = ['name' => $name, 'slug' => $slug];

            if (array_key_exists($locale, $data->descriptions)) {
                $description = TaxonomyRules::description($data->descriptions[$locale])
                    ?? throw new TaxonomyChangeRejectedException('description_invalid');
                $clean[$locale]['description'] = $description === '' ? null : $description;
            }
            foreach (['seo_title' => $data->seoTitles, 'seo_description' => $data->seoDescriptions] as $column => $values) {
                if (array_key_exists($locale, $values)) {
                    $text = TaxonomyRules::seoText($values[$locale]) ?? throw new TaxonomyChangeRejectedException('seo_invalid');
                    $clean[$locale][$column] = $text === '' ? null : $text;
                }
            }
            if (array_key_exists($locale, $data->cardLabels)) {
                $label = TaxonomyRules::cardLabel($data->cardLabels[$locale])
                    ?? throw new TaxonomyChangeRejectedException('card_label_invalid');
                $clean[$locale]['card_label'] = $label === '' ? null : $label;
            }
        }

        return $clean;
    }

    /**
     * A slug made from the name, made free for the language: no other category and no other route
     * (an entry, a product, a reserved page) may hold `/{slug}`. '' when the name leaves nothing usable.
     *
     * @param  (\Closure(string): list<string>)|null  $alsoTaken  given the slug, more used values among it and its numbered copies
     */
    private function freeSlugFrom(string $name, string $locale, ?int $ownId, ?\Closure $alsoTaken = null): string
    {
        // Room for a "-NN" suffix inside the slug limit.
        $base = Slugger::make($name, null, TaxonomyRules::SLUG_MAX - 5);
        if ($base === '') {
            return '';
        }

        return Slugger::free($base, fn (string $candidate): array => [
            ...Slugger::takenAmong(
                // a tag's slug never gives a category's address (tags sit under PathBuilder::TAG_PREFIX)
                TaxonomyTranslation::query()->where('locale', $locale)->whereNotIn('taxonomy_id', self::tagIds())->when($ownId !== null, fn ($query) => $query->where('taxonomy_id', '!=', $ownId)),
                'slug',
                $candidate,
            ),
            ...Slugger::takenAmong(
                SiteRoute::query()->where('locale', $locale)->when($ownId !== null, fn ($query) => $query->where(fn ($own) => $own->whereNull('taxonomy_id')->orWhere('taxonomy_id', '!=', $ownId))),
                'path',
                $candidate,
                '/',
            ),
            ...(PathBuilder::isReserved($candidate) ? [mb_strtolower($candidate)] : []),
            ...($alsoTaken === null ? [] : $alsoTaken($candidate)),
        ]);
    }

    /**
     * The picture to save: $current when the data leaves it alone (null), none for '', else the
     * media named by its key — looked up through the site's scope (BelongsToSite, RLS underneath),
     * so another site's key, a file in the trash or a file that is not a picture is refused
     * (cover_invalid). The browser never names a media row by id.
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function cover(?string $key, ?int $current): ?int
    {
        if ($key === null) {
            return $current;
        }
        $key = trim($key);
        if ($key === '') {
            return null;
        }

        $id = Media::query()->where('storage_key', $key)->where('mime', 'like', 'image/%')->orderBy('id')->value('id');

        return $id === null ? throw new TaxonomyChangeRejectedException('cover_invalid') : Cast::int($id);
    }

    /**
     * The list layout to save: a list layout of the theme that fits this kind of category,
     * TemplateCatalog::PARENT (follow the category above), or null for the theme's default.
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function listTemplate(?string $template, string $vocabulary): ?string
    {
        $template = trim((string) $template);
        if ($template === '' || $template === TemplateCatalog::PARENT) {
            return $template === '' ? null : $template;
        }

        return TaxonomyRules::listTemplate($template, $vocabulary) ? $template : throw new TaxonomyChangeRejectedException('template_invalid');
    }

    /**
     * The detail layout to save: for a post category a post layout of the theme, for a product
     * category any theme layout (read nowhere today), TemplateCatalog::PARENT, or null.
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function detailTemplate(?string $template, string $vocabulary): ?string
    {
        $template = trim((string) $template);
        if ($template === '' || $template === TemplateCatalog::PARENT) {
            return $template === '' ? null : $template;
        }

        $allowed = $vocabulary === 'product_cat' ? TaxonomyRules::template($template) : TaxonomyRules::postDetailTemplate($template);

        return $allowed ? $template : throw new TaxonomyChangeRejectedException('template_invalid');
    }

    /**
     * The site's tags, as a subquery: their slugs never clash with a category's.
     *
     * @return Builder<Taxonomy>
     */
    private static function tagIds(): Builder
    {
        return Taxonomy::query()->select('id')->where('vocabulary', Taxonomy::TAG);
    }

    /**
     * Save the names and slugs and give each language its category page at `/{slug}` — moved with a
     * 301 when the slug changed. Another category using the slug in that language, or anything else
     * already at the path, is refused as slug_taken (a slug the system made from the name was already given a free suffix). Returns the languages whose slug changed.
     *
     * @param  array<string, array{name: string, slug: string, description?: string|null, seo_title?: string|null, seo_description?: string|null, card_label?: string|null}>  $translations
     * @return array<string, string> locale → new slug
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function saveTranslations(Taxonomy $taxonomy, array $translations, RouteSync $routes): array
    {
        $existing = $taxonomy->translations()->get(['id', 'taxonomy_id', 'locale', 'slug'])->keyBy('locale');
        $changed = [];

        foreach ($translations as $locale => $translation) {
            $old = $existing->get($locale);
            $slugChanged = ! $old instanceof TaxonomyTranslation || $old->slug !== $translation['slug'];

            // Two categories sharing a slug in one language would give their items the same prefix.
            // Compared as text against the lower-cased slug, so the (site_id, locale, (slug::text))
            // index serves it under RLS (a citext `=` is not leakproof and reads the whole language).
            $taken = $slugChanged && TaxonomyTranslation::query()
                ->where('locale', $locale)
                ->whereRaw('slug::text = ?', [mb_strtolower($translation['slug'])])
                ->where('taxonomy_id', '!=', $taxonomy->id)
                // a tag of the same slug lives under its own segment (PathBuilder::forTag): no clash
                ->whereNotIn('taxonomy_id', self::tagIds())
                ->exists();
            if ($taken) {
                throw new TaxonomyChangeRejectedException('slug_taken');
            }

            $taxonomy->translations()->updateOrCreate(['locale' => $locale], $translation);

            try {
                $routes->syncTaxonomy($taxonomy, $locale, $translation['slug']);
            } catch (RouteConflictException $e) {
                throw new TaxonomyChangeRejectedException($e->reserved() ? 'slug_reserved' : 'slug_taken');
            }

            if ($slugChanged) {
                $changed[$locale] = $translation['slug'];
            }
        }

        return $changed;
    }
}
