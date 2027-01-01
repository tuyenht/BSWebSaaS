<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions\Taxonomies;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Actions\Taxonomies\Concerns\EditsTaxonomyTree;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Routing\CategoryChange;
use App\Modules\Cms\Routing\CategoryRelinker;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Taxonomy\CategoryLimitGuard;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Change a category's name and slug per language and its two templates. A language left out keeps
 * what it has; a new slug moves the category page with a 301 from the old address, and — where the
 * site's permalink presets put categories in addresses — every post and product filed under the
 * category or below it follows, each with its own 301 (CategoryRelinker), in the same transaction.
 * The templates are set to exactly what the data says (null = the theme's default layout); the
 * description and Google title/description change per language like the names, and the picture
 * only when the data names one (TaxonomyData).
 *
 * A post being published or re-filed at that moment is in no list this could read, and may have taken its address from
 * the old slug. So a new slug of a post category, where the address of a post holds a category, waits for these posts
 * and keeps the next ones waiting until its transaction ends (LegalDocumentPublication::changeSections). Any other save
 * waits for none: a slug that stays, a new one where no address holds a category, a product category. The locks are
 * those of a move, in its order (MoveTaxonomy): the tree; the live posts of the branch, then their document files; the
 * sections; the category's rows and the addresses. The posts to re-address are read after the wait.
 *
 * Who may manage categories (`taxonomies.manage`) is checked through TaxonomyPolicy for the person
 * signed in; a member limited to some
 * categories stays inside them (CategoryLimitGuard, outside_category_limits). Runs inside the tenant
 * context.
 */
final readonly class UpdateTaxonomy
{
    use EditsTaxonomyTree;

    public function __construct(
        private SiteLocale $siteLocales,
        private RouteSync $routes,
        private CategoryRelinker $relinker,
        private CurrentSite $site,
        private CategoryLimitGuard $limits,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws TaxonomyChangeRejectedException
     */
    public function handle(Taxonomy $taxonomy, TaxonomyData $data): Taxonomy
    {
        $this->authorizeManage();
        $listTemplate = $this->keptOrChecked($data->listTemplate, $taxonomy->list_template, $taxonomy->vocabulary, false);
        $detailTemplate = $this->keptOrChecked($data->detailTemplate, $taxonomy->detail_template, $taxonomy->vocabulary, true);

        return DB::transaction(function () use ($taxonomy, $data, $listTemplate, $detailTemplate): Taxonomy {
            $this->lockTree($this->site->id());
            $taxonomy = $this->reload($taxonomy, 'taxonomy_invalid');
            $this->limits->change($taxonomy);

            /** @var array<string, TaxonomyTranslation> $existing */
            $existing = $taxonomy->translations()->get()->keyBy('locale')->all();
            $translations = $this->translations($data, $existing, $this->siteLocales->enabled(), $taxonomy->id);

            $branch = $this->givesNewSlug($existing, $translations) ? array_keys(TaxonomyTree::branchOf($taxonomy->id)) : [];
            if ($branch !== [] && $taxonomy->vocabulary === CategoryScopes::POSTS
                && $this->relinker->resyncs('entry_taxonomies', CategoryChange::Renamed)) {
                LegalDocumentFiles::holdPublished($branch, everyPost: true);
                LegalDocumentPublication::changeSections();
            }

            $changed = $this->saveTranslations($taxonomy, $translations, $this->routes);
            $taxonomy->forceFill([
                'list_template' => $listTemplate,
                'detail_template' => $detailTemplate,
                'cover_media_id' => $this->cover($data->cover, $taxonomy->cover_media_id),
            ])->save();

            try {
                $routesMoved = $changed === []
                    ? 0
                    : $this->relinker->relink($branch, CategoryChange::Renamed);
            } catch (RouteConflictException) {
                throw new TaxonomyChangeRejectedException('path_taken');
            }

            Audit::record('cms.taxonomy.updated', [
                'auditable_type' => Taxonomy::class,
                'auditable_id' => $taxonomy->id,
                'meta' => ['slugs_changed' => $changed, 'routes_moved' => $routesMoved],
            ]);

            return $taxonomy;
        });
    }

    /**
     * Whether the save gives the category another slug in some language, its first one there too: what
     * saveTranslations() then reports as changed, asked before it writes.
     *
     * @param  array<string, TaxonomyTranslation>  $existing
     * @param  array<string, array{name: string, slug: string, description?: string|null, seo_title?: string|null, seo_description?: string|null, card_label?: string|null}>  $translations
     */
    private function givesNewSlug(array $existing, array $translations): bool
    {
        foreach ($translations as $locale => $translation) {
            if (($existing[$locale] ?? null)?->slug !== $translation['slug']) {
                return true;
            }
        }

        return false;
    }

    /**
     * The category's own template, when the save keeps it, is taken as it is: a theme that dropped
     * that layout must not stop the category from being saved. Any other value is checked.
     *
     * @throws TaxonomyChangeRejectedException template_invalid
     */
    private function keptOrChecked(?string $template, ?string $stored, string $vocabulary, bool $detail): ?string
    {
        if ($stored !== null && $template === $stored) {
            return $stored;
        }

        return $detail ? $this->detailTemplate($template, $vocabulary) : $this->listTemplate($template, $vocabulary);
    }
}
