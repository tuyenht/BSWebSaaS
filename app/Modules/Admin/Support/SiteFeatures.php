<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Who may give ONE website its own value for a feature, and the trail it leaves (design.md §15.2)
 * — the entry point for the platform console. Only platform staff holding
 * `platform.entitlements.manage` (managing websites is not enough): what a website is granted is
 * the platform's call, never the website's own.
 *
 * The rules of the change itself live in OverrideSiteFeature, which also writes the customer's
 * history row naming this person; a refused change throws its FeatureChangeRejectedException and
 * leaves no trail. The reason the person gives (the console's «Lý do ghi đè») goes into the audit
 * entry only: no table keeps it beside the value.
 */
final readonly class SiteFeatures
{
    public function __construct(
        private Tenancy $tenancy,
        private PlatformAccess $platform,
    ) {}

    /**
     * @return bool|int|null the website's own value this replaced; null when it had none
     *
     * @throws AuthorizationException
     * @throws FeatureChangeRejectedException unknown_feature · wrong_kind · customer_wide
     */
    public function override(User $actor, Site $site, string $key, bool|int $value, string $reason = ''): bool|int|null
    {
        return $this->change($actor, $site, $key, $value, 'tenancy.site.feature_overridden', $reason);
    }

    /**
     * Take the website's own value away: its customer's plan decides again.
     *
     * @return bool|int|null the website's own value this removed; null when it had none
     *
     * @throws AuthorizationException
     * @throws FeatureChangeRejectedException unknown_feature · customer_wide
     */
    public function clear(User $actor, Site $site, string $key): bool|int|null
    {
        return $this->change($actor, $site, $key, null, 'tenancy.site.feature_override_cleared');
    }

    /**
     * «Hoàn tác» after «Bỏ ghi đè»: gives the website its own value back only while it still has none,
     * checked in the same transaction as the write, so a value another member set since then stays.
     * Whether the value went back.
     */
    public function restore(User $actor, Site $site, string $key, bool|int $value): bool
    {
        return $this->change($actor, $site, $key, $value, 'tenancy.site.feature_overridden', '', onlyIfNone: true) === true;
    }

    private function change(User $actor, Site $site, string $key, bool|int|null $value, string $action, string $reason = '', bool $onlyIfNone = false): bool|int|null
    {
        if (! $this->platform->isSuperAdmin($actor) && ! $this->platform->can($actor, 'platform.entitlements.manage')) {
            throw new AuthorizationException;
        }
        // a switch no plan carries (a redirect to another website…) is a super_admin's call alone
        if (FeatureRegistry::siteOnly($key) && ! $this->platform->isSuperAdmin($actor)) {
            throw new AuthorizationException;
        }

        $siteId = Cast::int($site->getKey());

        $reason = trim($reason);

        return $this->tenancy->enter($siteId, function () use ($actor, $siteId, $key, $value, $action, $reason, $onlyIfNone): bool|int|null {
            // one change of this website's feature at a time, so «Hoàn tác» never lands on a value
            // another member is writing (a row lock cannot hold a row that is not there yet)
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['site_feature:'.$siteId.':'.$key]);
            if ($onlyIfNone && SiteFeature::query()->where('feature_key', $key)->exists()) {
                return false;
            }

            // What the website had before the change — its override, or what its plan gave it.
            $was = app(Entitlement::class)->featureValue($key);

            $own = app(OverrideSiteFeature::class)->handle($key, $value, Cast::int($actor->getKey()));

            Audit::record($action, [
                'site_id' => $siteId,
                'actor_id' => Cast::int($actor->getKey()),
                'actor_label' => $actor->email,
                'meta' => array_filter(['feature' => $key, 'value' => $value, 'was' => $was, 'reason' => $reason === '' ? null : $reason], fn (mixed $v): bool => $v !== null),
            ]);

            return $onlyIfNone ? true : $own;
        });
    }
}
