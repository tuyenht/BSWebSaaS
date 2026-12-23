<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Rbac\Models\Role;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use App\Modules\Workflow\Registry\WorkflowTemplateRegistry;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How much of a feature one website uses, the one way the console counts it: the «Tính năng» tab
 * (SiteFeatureRows) and the plan editor's warning (Plans\PlanImpact) read the same statement and the same
 * rules, so the two never name different figures.
 *
 * query() and the media total (MediaStorage::usage()) read tenant tables (RLS): only inside the website's
 * own tenant context.
 */
final class SiteUsage
{
    private const int MB = 1048576;

    /**
     * One row: the website's own feature values (`own`, a JSON object), its switched-on languages, the
     * content types with approval switched on and the roles it made itself.
     */
    public static function query(int $siteId): Builder
    {
        return DB::query()
            ->selectSub(SiteFeature::query()->selectRaw("coalesce(json_object_agg(feature_key, value), '{}'::json)"), 'own')
            ->selectSub(SiteLocale::query()->where('enabled', true)->selectRaw('count(*)'), 'locales')
            ->selectSub(self::approvalTypes(), 'workflows')
            ->selectSub(Role::query()->where('site_id', $siteId)->where('is_system', false)->selectRaw('count(*)'), 'roles');
    }

    /** @return array<array-key, mixed> feature key → the website's own value as stored, from query()'s row */
    public static function own(?object $row): array
    {
        $own = json_decode(Cast::string($row->own ?? null, '{}'), true);

        return is_array($own) ? $own : [];
    }

    /**
     * What the website uses of each feature counted in tenant tables, from query()'s row and the media
     * library's stored bytes (shown and compared in whole megabytes).
     *
     * @return array{'locales.max': int, 'media.storage_mb': int, 'workflow.editorial': int, 'rbac.custom_roles': int}
     */
    public static function used(?object $row, int $mediaBytes): array
    {
        return [
            'locales.max' => Cast::int($row->locales ?? null),
            'media.storage_mb' => (int) round(max(0, $mediaBytes) / self::MB),
            'workflow.editorial' => Cast::int($row->workflows ?? null),
            'rbac.custom_roles' => Cast::int($row->roles ?? null),
        ];
    }

    /**
     * The languages bought for the website and the ones given to it, which add to its language limit
     * (Entitlement::localeLimitOf()), from its own values.
     *
     * @param  array<array-key, mixed>  $own
     * @return array{0: int, 1: int}
     */
    public static function addedLocales(array $own): array
    {
        $read = static fn (string $key): int => (int) (array_key_exists($key, $own) ? FeatureRegistry::read($own[$key], $key) : FeatureRegistry::default($key));

        return [$read(Entitlement::LOCALES_EXTRA), $read(Entitlement::LOCALES_GIFT)];
    }

    /**
     * How many domain names a website's own hostnames make: a name and its www. spelling count once, as
     * AttachDomain does.
     *
     * @param  array<array-key, mixed>  $hosts
     */
    public static function domainNames(array $hosts): int
    {
        return count(array_unique(array_map(fn (mixed $host): string => DomainName::pairKey(Cast::string($host)), $hosts)));
    }

    /**
     * The website's content types whose approval is switched on, as «Quy trình duyệt» counts them: a
     * post section with its category (products excepted) whose workflow is on, with a template this
     * build offers.
     *
     * @return EloquentBuilder<ContentSection>
     */
    private static function approvalTypes(): EloquentBuilder
    {
        return ContentSection::query()
            ->where('entry_type', 'post')
            ->whereNotNull('taxonomy_id')
            ->where('key', '!=', 'products')
            ->whereExists(fn (Builder $q): Builder => $q->selectRaw('1')->from('workflows')
                ->whereColumn('workflows.site_id', 'content_sections.site_id')
                ->whereColumn('workflows.applies_to_type', 'content_sections.key')
                ->where('workflows.is_active', true)
                ->whereIn('workflows.template', WorkflowTemplateRegistry::keys()))
            ->selectRaw('count(*)');
    }
}
