<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Models\SiteNearLimit;
use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which limits one website has used NEAR_PERCENT or more of, and the rows that keep them
 * (site_near_limits). Counted and compared by the rules of its «Tính năng» tab (SiteUsage), so the console's
 * «Tổng quan» never names another figure: the limits one website holds and whose use is counted there —
 * its storage, its languages, its own domain names. A limit of the whole customer is not one of them, nor
 * one of 0 (nothing to come near to) or as wide as a limit goes (no limit at all). A use of one is never
 * near: every website has one language, and «1 of 1» would list them all.
 *
 * Both methods read and write tenant tables: only inside the website's own tenant context.
 */
final readonly class SiteNearLimits
{
    /** «Gần chạm hạn mức»: from this share of the limit, in percent. */
    public const int NEAR_PERCENT = 80;

    /** The platform_settings row that keeps when the websites were last measured: `{"at": ISO 8601}`. */
    public const string MEASURED_GROUP = 'site_limits';

    public const string MEASURED_KEY = 'measured';

    public function __construct(private PlanChangePreview $plans, private MediaStorage $media) {}

    /**
     * Measure the current website and keep what it found; how many limits it is near to. A website that is
     * not open, or in the Trash, is not measured (null) and is kept as near none.
     */
    public function refresh(int $siteId): ?int
    {
        // the Trash is left out by the model's soft-delete scope
        $site = Site::query()->whereKey($siteId)->where('status', 'active')
            ->with(['tenant' => fn (BelongsTo $q) => $q->withTrashed()->select(['id', 'plan_id'])])
            ->first(['id', 'tenant_id', 'plan_id']);
        $near = $site === null ? [] : $this->measure($site);

        SiteNearLimit::query()->whereNotIn('feature_key', array_keys($near))->delete();
        if ($near !== []) {
            $now = now();
            $rows = [];
            foreach ($near as $key => $row) {
                $rows[] = ['site_id' => $siteId, 'feature_key' => $key, 'used' => $row['used'], 'limit_value' => $row['limit'], 'measured_at' => $now];
            }
            SiteNearLimit::query()->upsert($rows, ['site_id', 'feature_key'], ['used', 'limit_value', 'measured_at']);
        }

        return $site === null ? null : count($near);
    }

    /** @return array<string, array{used: int, limit: int}> by feature key */
    private function measure(Site $site): array
    {
        // the plan the website carries, else its customer's, as its tab reads it
        $planId = $site->plan_id ?? $site->tenant?->plan_id;
        $planId = $planId === null ? null : Cast::int($planId);
        $granted = $this->plans->values([$planId])[$planId ?? ''] ?? [];
        $row = SiteUsage::query($site->id)->first();
        $own = SiteUsage::own($row);
        $used = [
            'custom_domains.max' => SiteUsage::domainNames($site->domains()->where('kind', 'custom')->pluck('is_primary', 'hostname')->all()),
            ...SiteUsage::used($row, $this->media->usage()['used']),
        ];

        $near = [];
        foreach (FeatureRegistry::listed() as $key => $feature) {
            if ($feature['kind'] !== 'limit' || $feature['scope'] !== 'site' || ! isset($used[$key])) {
                continue;
            }
            $limit = SiteUsage::limit($key, SiteUsage::ownValue($key, $own) ?? SiteUsage::granted($key, $granted), $own);
            if ($used[$key] > 1 && $limit > 0 && $limit < FeatureRegistry::LIMIT_MAX && $limit * self::NEAR_PERCENT <= $used[$key] * 100) {
                $near[$key] = ['used' => $used[$key], 'limit' => $limit];
            }
        }

        return $near;
    }
}
