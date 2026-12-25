<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Cms\Support\PageCap;
use App\Modules\Cms\Taxonomy\CategoryTemplates;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Exceptions\ImportTeamMismatch;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

/**
 * What the items of an old website can become on the current website: its languages and post categories,
 * what a person may add there, and how much room its plan leaves. Read only, inside the website's
 * context; every number comes from the service that owns the rule. Holds no state.
 */
final readonly class ImportTargets
{
    /** The most categories given; `more` says that there are others. */
    public const int CATEGORIES = 200;

    private const int MB = 1048576;

    public function __construct(
        private CurrentSite $site,
        private SiteDirectory $sites,
        private SiteLocale $locales,
        private CategoryTemplates $templates,
        private PlatformAccess $platform,
        private CategoryScopes $scopes,
        private EntryCap $entries,
        private PageCap $pages,
        private MediaStorage $storage,
        private Entitlement $entitlement,
    ) {}

    /**
     * @return array{
     *     name: string,
     *     hosts: list<string>,
     *     languages: list<array{code: string, default: bool, public: bool}>,
     *     categories: list<array{ulid: string, path: string|null, name: string, template: string|null}>,
     *     more: bool,
     *     may: array{write: bool, pictures: bool, redirects: bool},
     *     room: array{entries_left: int|null, pages_left: int|null, storage_left_mb: int|null}
     * }
     */
    public function for(User $person): array
    {
        return [
            'name' => $this->sites->nameOfCurrent($this->site),
            'hosts' => $this->hosts(),
            'languages' => array_map(fn (string $code): array => [
                'code' => $code,
                'default' => $code === $this->locales->default(),
                'public' => $this->locales->isPublic($code),
            ], $this->locales->enabled()),
            ...$this->categories(),
            'may' => $this->may($person),
            'room' => $this->room(),
        ];
    }

    /** @return list<string> the names the website may be served at, its main one first */
    private function hosts(): array
    {
        return Cast::strings(Domain::query()->where('site_id', $this->site->id())->whereNotNull('verified_at')
            ->orderByDesc('is_primary')->orderBy('id')->pluck('hostname')->all());
    }

    /**
     * The post categories, top level first, with the name and address of the website's default language
     * and the layout their posts are shown on (null: the theme's own).
     *
     * @return array{categories: list<array{ulid: string, path: string|null, name: string, template: string|null}>, more: bool}
     */
    private function categories(): array
    {
        $found = Taxonomy::query()->where('vocabulary', CategoryScopes::POSTS)->whereNotNull('ulid')
            ->orderByRaw('parent_id nulls first')->orderBy('id')->limit(self::CATEGORIES + 1)
            ->get(['id', 'ulid', 'vocabulary', 'parent_id', 'detail_template']);
        $rows = $found->take(self::CATEGORIES)->keyBy('id');
        $known = $this->withParents($rows);
        $words = $this->words($rows->modelKeys());

        $categories = [];
        foreach ($rows as $row) {
            $categories[] = [
                'ulid' => (string) $row->ulid,
                'path' => $words[$row->id]['path'] ?? null,
                'name' => $words[$row->id]['name'] ?? '',
                'template' => $this->templates->detailFromChain($row->vocabulary, $row->detail_template, self::above($row, $known)),
            ];
        }

        return ['categories' => $categories, 'more' => $found->count() > self::CATEGORIES];
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, array{name: string, path: string|null}> by category
     */
    private function words(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $texts = TaxonomyTranslation::query()->whereIn('taxonomy_translations.taxonomy_id', $ids)
            ->where('taxonomy_translations.locale', $this->locales->default())
            ->leftJoin('routes', static fn (JoinClause $join) => $join
                ->on('routes.site_id', '=', 'taxonomy_translations.site_id')
                ->on('routes.taxonomy_id', '=', 'taxonomy_translations.taxonomy_id')
                ->on('routes.locale', '=', 'taxonomy_translations.locale'))
            ->toBase()->get(['taxonomy_translations.taxonomy_id', 'taxonomy_translations.name', 'routes.path']);

        $words = [];
        foreach ($texts as $text) {
            $words[Cast::int($text->taxonomy_id)] = ['name' => Cast::string($text->name), 'path' => Cast::stringOrNull($text->path)];
        }

        return $words;
    }

    /**
     * $rows and every category above them. Those not among $rows are read a level at a time, so in fewer
     * statements than a category can have levels; as a rule all of them are there and nothing is read.
     *
     * @param  Collection<int, Taxonomy>  $rows  by id
     * @return Collection<int, Taxonomy> by id
     */
    private function withParents(Collection $rows): Collection
    {
        $known = $rows;
        for ($level = 1; $level < TaxonomyRules::MAX_DEPTH; $level++) {
            $missing = [];
            foreach ($known as $row) {
                if ($row->parent_id !== null && ! $known->has($row->parent_id)) {
                    $missing[$row->parent_id] = $row->parent_id;
                }
            }
            if ($missing === []) {
                break;
            }
            $known = $known->union(Taxonomy::query()->whereIn('id', array_values($missing))->get(['id', 'parent_id', 'detail_template'])->keyBy('id'));
        }

        return $known;
    }

    /**
     * The post layouts stored on the categories above $row, the nearest first.
     *
     * @param  Collection<int, Taxonomy>  $rows  by id
     * @return list<string|null>
     */
    private static function above(Taxonomy $row, Collection $rows): array
    {
        $above = [];
        $parent = $row->parent_id === null ? null : $rows->get($row->parent_id);
        while ($parent instanceof Taxonomy && count($above) < TaxonomyRules::MAX_DEPTH) {
            $above[] = $parent->detail_template;
            $parent = $parent->parent_id === null ? null : $rows->get($parent->parent_id);
        }

        return $above;
    }

    /**
     * The same questions the imports ask before they write. What this process remembers of the person's
     * rights is dropped first, and they are read in this website's permission team only. Nothing while the
     * website is not active yet: the imports write into an active one only (ImportContext::asMember).
     *
     * @return array{write: bool, pictures: bool, redirects: bool}
     *
     * @throws ImportTeamMismatch
     */
    private function may(User $person): array
    {
        $team = app(PermissionRegistrar::class)->getPermissionsTeamId();
        if ($team !== $this->site->id()) {
            throw new ImportTeamMismatch($this->site->id(), $team);
        }
        $this->platform->forgetMemo();
        $this->scopes->forget();
        $gate = Gate::forUser($person->withoutRelations());
        $active = $this->entitlement->siteIsActive();

        return [
            'write' => $active && $gate->allows('create', Entry::class),
            'pictures' => $active && $gate->allows('create', Media::class),
            'redirects' => $active && $gate->allows('manage', Redirect::class),
        ];
    }

    /** @return array{entries_left: int|null, pages_left: int|null, storage_left_mb: int|null} null where the plan sets no limit */
    private function room(): array
    {
        $storage = $this->storage->usage();

        return [
            'entries_left' => $this->entries->left(),
            'pages_left' => $this->pages->left(),
            'storage_left_mb' => $storage['limit'] >= FeatureRegistry::LIMIT_MAX * self::MB
                ? null
                : intdiv(max(0, $storage['limit'] - $storage['used']), self::MB),
        ];
    }
}
