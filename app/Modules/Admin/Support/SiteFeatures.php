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

/**
 * Who may give ONE website its own value for a feature, and the trail it leaves (design.md §15.2)
 * — the entry point for the platform console. Only platform staff holding
 * `platform.entitlements.manage` (managing websites is not enough): what a website is granted is
 * the platform's call, never the website's own.
 *
 * The rules of the change itself live in OverrideSiteFeature, which also writes the customer's
 * history row naming this person; a refused change throws its FeatureChangeRejectedException and
 * leaves no trail. The reason the person gives (the console's «Lý do ghi đè») is kept on the value's
 * row with who gave it (shown beside the value while it lasts), on the customer's history row and in
 * the audit entry.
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
     * @throws FeatureChangeRejectedException unknown_feature · wrong_kind · customer_wide · reason_required · reason_too_long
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
     * The row comes back with the reason, who and when it had ($was: as the tab read it before the clear).
     * Whether the value went back.
     *
     * @param  array{reason: string|null, set_by: int|null, at: string}  $was
     */
    public function restore(User $actor, Site $site, string $key, bool|int $value, array $was): bool
    {
        return $this->change($actor, $site, $key, $value, 'tenancy.site.feature_overridden', '', $was) === true;
    }

    /**
     * @param  array{reason: string|null, set_by: int|null, at: string}|null  $putBack  «Hoàn tác»: only while the website holds no value
     */
    private function change(User $actor, Site $site, string $key, bool|int|null $value, string $action, string $reason = '', ?array $putBack = null): bool|int|null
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

        $onlyIfNone = $putBack !== null;

        return $this->tenancy->enter($siteId, function () use ($actor, $siteId, $key, $value, $action, $reason, $putBack, $onlyIfNone): bool|int|null {
            // one change of this website's feature at a time, so «Hoàn tác» never lands on a value
            // another member is writing (a row lock cannot hold a row that is not there yet)
            OverrideSiteFeature::lock($key);
            if ($onlyIfNone && SiteFeature::query()->where('feature_key', $key)->exists()) {
                return false;
            }

            // What the website had before the change — its override, or what its plan gave it.
            $was = app(Entitlement::class)->featureValue($key);

            $own = app(OverrideSiteFeature::class)->handle($key, $value, Cast::int($actor->getKey()), $reason === '' ? null : $reason, $putBack);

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
