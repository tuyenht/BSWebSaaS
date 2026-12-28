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
 *
 * «Bỏ ghi đè» hands back what «Hoàn tác» needs to put the row back (its reason, who by their ulid, and
 * when), read under the same lock and in the same transaction as the value it takes away; the screen
 * keeps it until «Hoàn tác» gives it back here. An account's own id never leaves the server.
 *
 * @phpstan-type PutBack array{reason: string|null, by: string|null, at: string}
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
     * @throws FeatureChangeRejectedException unknown_feature · wrong_kind · customer_wide · bought_only · reason_required · reason_too_long
     */
    public function override(User $actor, Site $site, string $key, bool|int $value, string $reason = ''): bool|int|null
    {
        return $this->change($actor, $site, $key, $value, 'tenancy.site.feature_overridden', $reason);
    }

    /**
     * Take the website's own value away: its customer's plan decides again.
     *
     * @return array{was: bool|int|null, putBack: PutBack|null} the website's own value this removed (null when it had
     *                                                          none) and its row's reason, who and when, for «Hoàn tác»
     *
     * @throws AuthorizationException
     * @throws FeatureChangeRejectedException unknown_feature · customer_wide · bought_only
     */
    public function clear(User $actor, Site $site, string $key): array
    {
        $putBack = null;
        $was = $this->change($actor, $site, $key, null, 'tenancy.site.feature_override_cleared', '', null, $putBack);

        return ['was' => $was, 'putBack' => $was === null ? null : $putBack];
    }

    /**
     * «Hoàn tác» after «Bỏ ghi đè»: gives the website its own value back only while it still has none,
     * checked in the same transaction as the write, so a value another member set since then stays.
     * The row comes back with the reason, who and when it had ($was: what clear() handed back). An
     * account $was names that is not there puts nothing back.
     *
     * @param  PutBack  $was
     * @return bool whether the value went back; false = the website has a value of its own again
     *
     * @throws AuthorizationException
     * @throws FeatureChangeRejectedException setter_gone · unknown_feature · wrong_kind · customer_wide · bought_only
     */
    public function restore(User $actor, Site $site, string $key, bool|int $value, array $was): bool
    {
        $setBy = null;
        if ($was['by'] !== null) {
            // users is platform-wide (D6)
            $id = User::query()->where('ulid', $was['by'])->value('id');
            if ($id === null) {
                throw new FeatureChangeRejectedException('setter_gone');
            }
            $setBy = Cast::int($id);
        }

        return $this->change($actor, $site, $key, $value, 'tenancy.site.feature_overridden', '', ['reason' => $was['reason'], 'set_by' => $setBy, 'at' => $was['at']]) === true;
    }

    /**
     * @param  array{reason: string|null, set_by: int|null, at: string}|null  $putBack  «Hoàn tác»: only while the website holds no value
     * @param  PutBack|null  $held  a clear: the row it takes away, as read under the lock
     */
    private function change(User $actor, Site $site, string $key, bool|int|null $value, string $action, string $reason = '', ?array $putBack = null, ?array &$held = null): bool|int|null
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

        return $this->tenancy->enter($siteId, function () use ($actor, $siteId, $key, $value, $action, $reason, $putBack, $onlyIfNone, &$held): bool|int|null {
            // one change of this website's feature at a time, so «Hoàn tác» never lands on a value
            // another member is writing (a row lock cannot hold a row that is not there yet)
            OverrideSiteFeature::lock($key);
            if ($onlyIfNone && SiteFeature::query()->where('feature_key', $key)->exists()) {
                return false;
            }
            if ($value === null) {
                $held = self::held($key);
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

    /**
     * The current website's row for $key as «Hoàn tác» puts it back: its reason, who gave it (their ulid;
     * `users` is platform-wide, D6) and when. Null when there is none.
     *
     * @return PutBack|null
     */
    private static function held(string $key): ?array
    {
        // BelongsToSite: the current website's own row
        $row = SiteFeature::query()->leftJoin('users as u', 'u.id', '=', 'site_features.set_by')
            ->where('site_features.feature_key', $key)
            ->selectRaw("site_features.reason, u.ulid as by_ulid, to_json(site_features.updated_at) #>> '{}' as held_at")
            ->first();
        if ($row === null) {
            return null;
        }
        $reason = $row->getAttribute('reason');
        $by = $row->getAttribute('by_ulid');

        return [
            'reason' => is_string($reason) ? $reason : null,
            'by' => is_string($by) ? $by : null,
            'at' => Cast::string($row->getAttribute('held_at')),
        ];
    }
}
