<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Models\Role;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\KeepSiteFeatures;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use App\Modules\Workflow\Registry\WorkflowTemplateRegistry;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What one website gets of each feature (design 04, «Tính năng»), read-only: what its plan gives,
 * the website's own value when it has one, the value that holds, and how much of it the
 * website already uses. The change itself is SiteFeatures (the console) over OverrideSiteFeature.
 *
 * The value that holds is Entitlement's: the website's own value for a feature one website can hold,
 * else the plan's grant (the plan the website carries, $planId; the customer's, $customerPlanId, for a
 * feature of the whole customer), else the registry default; a switch no plan carries is the website's own
 * value or its default; a limit the customer's websites add up (FeatureRegistry `pooled`: the AI words)
 * is the customer's pool as Entitlement reads it for this website, read in the same statement. Usage is
 * counted where the database already knows it, as the board names it: the customer's websites
 * (`sites.max`, as ProvisionSite counts them: SiteLimit), the website's own domain
 * names (a name and its www. spelling count once, as AttachDomain does), switched-on languages, the
 * media library's stored size, the content types with approval switched on, and the roles the website
 * made itself. Any other feature has no usage figure (null).
 *
 * A website's own value comes with its note: the reason it was given, who gave it (their name; null for
 * the platform itself or an account that is gone) and when (the row's updated_at), read with the values.
 *
 * `sites`, `domains`, `plans`, `plan_features` and `users` are platform-wide (D6); the website's own
 * values, languages, media counters, content types and workflows live in tenant tables (RLS), read in
 * one statement inside the website's own tenant context, plus the media counters' one.
 */
final readonly class SiteFeatureRows
{
    private const int MB = 1048576;

    public function __construct(private Tenancy $tenancy, private PlanChangePreview $plans) {}

    /**
     * @return list<array{key: string, name: string, kind: 'boolean'|'limit', wide: bool, siteOnly: bool, plan: bool|int, own: bool|int|null, note: array{reason: string|null, by: string|null, at: string}|null, value: bool|int, used: int|null, over: bool, extra: int, gift: int}>
     */
    public function rows(Site $site, ?int $planId, ?int $customerPlanId): array
    {
        $siteId = Cast::int($site->getKey());
        // both plans in one read: a feature of the whole customer comes from the customer's plan
        $values = $this->plans->values([$planId, $customerPlanId]);
        $planValues = $values[$planId ?? ''] ?? [];
        $customerValues = $values[$customerPlanId ?? ''] ?? [];

        // the pooled limits, by position: the customer's sum, in the same statement as the website's own values
        $pooled = array_values(array_filter(array_keys(FeatureRegistry::listed()), fn (string $key): bool => FeatureRegistry::pooled($key) !== null));

        [$read, $bytes] = $this->tenancy->enter($siteId, function () use ($siteId, $pooled): array {
            $query = DB::query()
                ->selectSub(SiteFeature::query()->selectRaw("coalesce(json_object_agg(feature_key, value), '{}'::json)"), 'own')
                ->selectSub(SiteFeature::query()->leftJoin('users as u', 'u.id', '=', 'site_features.set_by')->selectRaw(
                    "coalesce(json_object_agg(site_features.feature_key, json_build_object('reason', site_features.reason, 'by', u.name, 'at', site_features.updated_at)), '{}'::json)"
                ), 'notes')
                ->selectSub(SiteLocale::query()->where('enabled', true)->selectRaw('count(*)'), 'locales')
                ->selectSub($this->approvalTypes(), 'workflows')
                ->selectSub(Role::query()->where('site_id', $siteId)->where('is_system', false)->selectRaw('count(*)'), 'roles');
            foreach ($pooled as $i => $key) {
                [$sql, $bindings] = app(Entitlement::class)->featureValueExpression($key);
                /** @var literal-string $select Entitlement's own SQL, every value in it bound */
                $select = "({$sql}) as pooled_{$i}";
                $query->selectRaw($select, $bindings);
            }

            return [$query->first(), app(MediaStorage::class)->usage()['used']];
        });
        $pool = [];
        foreach ($pooled as $i => $key) {
            $pool[$key] = app(Entitlement::class)->valueFrom($read->{'pooled_'.$i} ?? null, $key);
        }

        $own = json_decode(Cast::string($read->own ?? null, '{}'), true);
        $own = is_array($own) ? $own : [];
        $notes = json_decode(Cast::string($read->notes ?? null, '{}'), true);
        $notes = is_array($notes) ? $notes : [];
        $hosts = $site->domains()->where('kind', 'custom')->pluck('hostname')->all();

        $used = [
            'sites.max' => app(SiteLimit::class)->counted(Cast::int($site->tenant_id)),
            'custom_domains.max' => count(array_unique(array_map(fn (mixed $host): string => DomainName::pairKey(Cast::string($host)), $hosts))),
            'locales.max' => Cast::int($read->locales ?? null),
            'media.storage_mb' => (int) round(max(0, $bytes) / self::MB),
            'workflow.editorial' => Cast::int($read->workflows ?? null),
            'rbac.custom_roles' => Cast::int($read->roles ?? null),
        ];

        // Languages bought for this website and the ones given to it add to the language limit
        // (Entitlement::localeLimit), so its usage is over only past the three together.
        [$extra, $gift] = array_map(
            static fn (string $key): int => (int) (array_key_exists($key, $own) ? FeatureRegistry::read($own[$key], $key) : FeatureRegistry::default($key)),
            [Entitlement::LOCALES_EXTRA, Entitlement::LOCALES_GIFT],
        );

        $rows = [];
        foreach (FeatureRegistry::listed() as $key => $feature) {
            $wide = $feature['scope'] !== 'site';
            $siteOnly = FeatureRegistry::siteOnly($key);
            $plan = match (true) {
                $siteOnly => $feature['default'],
                // the customer's pool is what holds for every one of its websites, not one plan's grant
                array_key_exists($key, $pool) => $pool[$key],
                default => ($wide ? $customerValues : $planValues)[$key] ?? $feature['default'],
            };
            $mine = ! $wide && array_key_exists($key, $own) ? FeatureRegistry::read($own[$key], $key) : null;
            $note = $mine !== null && is_array($notes[$key] ?? null) ? self::note($notes[$key]) : null;
            $value = $mine ?? $plan;
            $n = $used[$key] ?? null;
            $limit = $key === 'locales.max' ? Entitlement::localeLimitOf((int) $value, $extra, $gift) : (int) $value;
            $over = $n !== null && ($feature['kind'] === 'limit' ? $n > $limit : ($value === false && $n > 0));

            $rows[] = [
                'key' => $key, 'name' => PlanFeatureText::name($key), 'kind' => $feature['kind'], 'wide' => $wide, 'siteOnly' => $siteOnly,
                'plan' => $plan, 'own' => $mine, 'note' => $note, 'value' => $value, 'used' => $n, 'over' => $over,
                // the languages bought and given on top of this row's limit (the language row only)
                'extra' => $key === 'locales.max' ? $extra : 0,
                'gift' => $key === 'locales.max' ? $gift : 0,
            ];
        }

        return $rows;
    }

    /**
     * A website's own value's note as read from the database.
     *
     * @param  array<mixed>  $raw
     * @return array{reason: string|null, by: string|null, at: string}
     */
    private static function note(array $raw): array
    {
        $reason = is_string($raw['reason'] ?? null) && trim($raw['reason']) !== '' ? $raw['reason'] : null;

        return [
            'reason' => $reason,
            'by' => is_string($raw['by'] ?? null) ? $raw['by'] : null,
            'at' => Cast::string($raw['at'] ?? null),
        ];
    }

    /**
     * A website's own value's reason as the console shows it: a reason the platform itself writes in the
     * reader's language (stored in Vietnamese, as a mark the release steps read back), anything else as typed.
     */
    public static function reasonText(string $reason): string
    {
        return match ($reason) {
            KeepSiteFeatures::REASON => __('admin.psites.feat_reason_kept'),
            KeepSiteFeatures::IN_USE_REASON => __('admin.psites.feat_reason_in_use'),
            OverrideSiteFeature::CONSOLE_REASON => __('admin.psites.feat_reason_console'),
            default => $reason,
        };
    }

    /**
     * How much of a row's feature the website uses, in the board's words; null when it is not counted.
     *
     * @param  array{key: string, used: int|null}  $row
     */
    public static function usedText(array $row): ?string
    {
        $n = $row['used'];
        if ($n === null) {
            return null;
        }
        $num = PlanFeatureText::number($n);

        return match ($row['key']) {
            'sites.max' => __('admin.psites.feat_usage_sites', ['n' => $num]),
            'locales.max' => __('admin.customers_usage_locales', ['n' => $num]),
            'custom_domains.max' => __('admin.customers_usage_domains', ['n' => $num]),
            'media.storage_mb' => __('admin.customers_value_mb', ['n' => $num]),
            'workflow.editorial' => $n > 0 ? __('admin.psites.feat_usage_workflows', ['n' => $num]) : __('admin.psites.feat_usage_none'),
            'rbac.custom_roles' => $n > 0 ? __('admin.psites.feat_usage_roles', ['n' => $num]) : __('admin.psites.feat_usage_none'),
            default => $num,
        };
    }

    /**
     * The website's content types whose approval is switched on, as «Quy trình duyệt» counts them: a
     * post section with its category (products excepted) whose workflow is on, with a template this
     * build offers.
     *
     * @return EloquentBuilder<ContentSection>
     */
    private function approvalTypes(): EloquentBuilder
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
