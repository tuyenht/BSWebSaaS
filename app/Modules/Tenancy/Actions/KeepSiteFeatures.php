<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\TenantHistory;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The values a website with no plan is given so it keeps what it used before a feature key existed (a
 * release step names the keys and their values), and their removal once its customer is put on a plan.
 * Each value is a website's own value (OverrideSiteFeature, the single write path to `site_features`),
 * marked by REASON in the customer's history row with no person (isKept; the value's row keeps REASON as
 * its reason, with no person); the history row is how a kept value is told apart from one staff set by
 * hand. Staff can type any reason, REASON's words included, but their rows always name them, so only a
 * row with no person counts.
 *
 *  - fill(): inside the website's context, gives it each value it holds none of yet. The customer row is
 *    share-locked first (a plan change holds it first too), then «no plan» is read again, then the
 *    website's keys are locked in key order. A value already stored is kept whatever it is.
 *  - keepInUse(): the same for a website with no plan that already uses what a key now gates (the caller
 *    has read that it does), marked IN_USE_REASON: clear() never takes such a value away, so a plan
 *    bought later cannot take back what the website was using; staff may clear it by hand. A value
 *    fill() gave it earlier (its latest row REASON) is made such a value too, by one more IN_USE_REASON
 *    row (OverrideSiteFeature::adopt). A website on a plan gets nothing: what it uses through its plan
 *    stays the plan's, so a move to a plan without the key takes it away. «No plan» is read as fill()
 *    reads it, under the customer's share lock, so a plan change at the same time either comes first
 *    (nothing written) or finds the value written (a value clear() leaves).
 *  - clear(): called by a plan change in its own transaction, the customer row already locked for
 *    update. Takes away each value of the customer's websites (trashed ones too) whose latest history
 *    row is a kept one (isKept) and that still holds the value that row gave, so the plan decides
 *    again; one history row each (CLEARED_REASON). Any other value stays: one staff set by hand, one
 *    set after the kept one (staff setting the kept value again by hand included: OverrideSiteFeature
 *    records it), or one changed some other way. A key the FeatureRegistry no longer holds as a
 *    website's own (removed, or made customer-wide) is left as it is.
 */
final readonly class KeepSiteFeatures
{
    /**
     * The customer's history row says why the website got its own value. With no person on the row, it is
     * also the mark clear() and OverrideSiteFeature read in the rows already stored (isKept): changing
     * this text disables the clear for every value kept before the change.
     */
    public const string REASON = 'Giữ quyền đang dùng khi thêm khóa tính năng mới';

    /** The customer's history row says why that value went once the customer had a plan. */
    public const string CLEARED_REASON = 'Khách đã có gói: bỏ quyền giữ khi thêm khóa tính năng mới';

    /**
     * The customer's history row says why a website that used what a new key gates keeps it (keepInUse()).
     * Only the console reads this text back, to show it in the reader's language.
     */
    public const string IN_USE_REASON = 'Giữ tính năng website đang dùng khi thêm khóa tính năng mới';

    /**
     * Whether a customer's history row is a value a release step kept: REASON, written by the platform
     * itself. A row naming a person is theirs whatever reason they typed.
     */
    public static function isKept(TenantHistory $row): bool
    {
        return $row->actor_user_id === null && $row->reason === self::REASON;
    }

    public function __construct(
        private OverrideSiteFeature $override,
        private Tenancy $tenancy,
        private CurrentSite $current,
    ) {}

    /**
     * Inside the website's context: how many of $kept it holds no value of, each written unless $dry
     * (and none when it has a plan by then).
     *
     * @param  array<string, bool|int>  $kept  feature key → the value it keeps
     */
    public function fill(array $kept, bool $dry): int
    {
        if (! $dry && ! $this->planless(false)) {
            return 0;
        }

        return $this->give($kept, $dry, self::REASON)[0];
    }

    /**
     * Inside the website's context, for a website with no plan (none when it has one): how many of $kept
     * it holds no value of, or holds only as fill() gave it (its latest history row REASON), each written
     * unless $dry as a value the website keeps whatever plan it is put on later (IN_USE_REASON). The
     * caller has read that the website uses what these keys gate.
     *
     * @param  array<string, bool|int>  $kept  feature key → the value it keeps
     */
    public function keepInUse(array $kept, bool $dry): int
    {
        if (! $this->planless($dry)) {
            return 0;
        }

        [$given, $held] = $this->give($kept, $dry, self::IN_USE_REASON);
        foreach ($held as $key) {
            // a value kept only while the customer had no plan: from now on the website's own
            if ($this->override->adopt($key, self::IN_USE_REASON, $dry)) {
                $given++;
            }
        }

        return $given;
    }

    /**
     * Whether the current website has no plan, neither its own nor its customer's. Unless $dry, the customer
     * row is share-locked first, as a plan change takes it, so the read sees the plan that change committed
     * and no change commits until this transaction ends.
     */
    private function planless(bool $dry): bool
    {
        if (! $dry) {
            DB::select('select id from tenants where id = (select tenant_id from sites where id = ?) for share', [$this->current->id()]);
        }

        return DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('s.id', $this->current->id())->whereNull('s.plan_id')->whereNull('t.plan_id')->exists();
    }

    /**
     * Each of $kept the current website holds no value of, written with $reason unless $dry: how many,
     * and the keys of $kept it already held (sorted).
     *
     * @param  array<string, bool|int>  $kept
     * @return array{int, list<string>}
     */
    private function give(array $kept, bool $dry, string $reason): array
    {
        if (! $dry) {
            // in key order, so two writers of one website's keys never wait on each other in a circle
            $keys = array_keys($kept);
            sort($keys);
            foreach ($keys as $key) {
                OverrideSiteFeature::lock($key);
            }
        }

        // BelongsToSite: the current website's own values
        $held = SiteFeature::query()->whereIn('feature_key', array_keys($kept))->pluck('feature_key')->all();
        $missing = array_diff_key($kept, array_flip(array_map(static fn (mixed $key): string => Cast::string($key), $held)));
        $heldKeys = array_values(array_diff(array_keys($kept), array_keys($missing)));
        sort($heldKeys);
        if ($dry) {
            return [count($missing), $heldKeys];
        }

        foreach ($missing as $key => $value) {
            $this->override->handle($key, $value, null, $reason);
        }

        return [count($missing), $heldKeys];
    }

    /**
     * Take away the kept values of customer $customerId's websites, in the caller's transaction (which
     * holds the customer row for update, so no value of theirs changes meanwhile: every change writes the
     * customer's history, which waits for that row). Each website is entered in turn; the database
     * session is left in the context it had before. How many values went.
     */
    public function clear(int $customerId, ?int $actorUserId = null): int
    {
        // the customer's history is read whole and picked here: its meta is only ever shown, never queried
        $last = [];
        foreach (TenantHistory::query()->where('tenant_id', $customerId)->where('kind', TenantHistory::KIND_FEATURE_OVERRIDDEN)
            ->lazyById(500, 'id') as $row) {
            $meta = $row->meta ?? [];
            if (isset($meta['site'], $meta['feature'])) {
                $last[$meta['site']][$meta['feature']] = self::isKept($row) ? ($meta['value'] ?? null) : null;
            }
        }

        $kept = [];
        foreach (Site::query()->withTrashed()->where('tenant_id', $customerId)->orderBy('id')->pluck('id', 'ulid') as $ulid => $siteId) {
            // a key no longer one website's own (removed, or made customer-wide), or one that holds only what is
            // paid, is left: the override refuses it
            $given = array_filter(
                $last[Cast::string($ulid)] ?? [],
                static fn (mixed $value, int|string $key): bool => (is_bool($value) || is_int($value))
                    && (FeatureRegistry::all()[Cast::string($key)]['scope'] ?? null) === 'site' && ! FeatureRegistry::bought(Cast::string($key)),
                ARRAY_FILTER_USE_BOTH,
            );
            if ($given !== []) {
                ksort($given);
                $kept[Cast::int($siteId)] = $given;
            }
        }
        if ($kept === []) {
            return 0;
        }

        $before = $this->current->hasId() ? $this->current->id() : null;
        $setting = Cast::string(DB::scalar("select coalesce(current_setting('app.current_site_id', true), '')"));
        $cleared = 0;
        try {
            foreach ($kept as $siteId => $given) {
                $cleared += $this->tenancy->enter($siteId, function () use ($given, $actorUserId): int {
                    $n = 0;
                    foreach ($given as $key => $value) {
                        OverrideSiteFeature::lock($key);
                        $row = SiteFeature::query()->firstWhere('feature_key', $key);
                        if ($row === null || $row->getAttribute('value') !== $value) {
                            continue;
                        }
                        $this->override->handle($key, null, $actorUserId, self::CLEARED_REASON);
                        $n++;
                    }

                    return $n;
                });
            }
        } catch (Throwable $e) {
            try {
                $this->leave($setting, $before);
            } catch (Throwable) {
                // the transaction was aborted or its connection lost: it rolls back whole, the setting
                // with it, and the first error is the one to report
            }

            throw $e;
        }
        $this->leave($setting, $before);

        return $cleared;
    }

    /**
     * Back to the context the caller had: each website was entered inside the caller's transaction, where
     * its setting outlives the call.
     */
    private function leave(string $setting, ?int $siteId): void
    {
        if ($siteId !== null) {
            $this->current->setId($siteId);
        }
        DB::select('select set_config(?, ?, true)', ['app.current_site_id', $setting]);
    }
}
