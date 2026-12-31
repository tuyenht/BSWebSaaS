<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Events\SiteFeatureOverridden;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\TenantHistory;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Give the current website its own value for one feature, over whatever its plan grants (the plan
 * the website carries, else its customer's; design.md §15.2) — or, with null, take that value away
 * so that plan decides again. The single write path to `site_features`, so the rules hold whoever
 * calls it:
 *
 *  - the feature exists in the FeatureRegistry;
 *  - a switch takes true/false, a limit takes a whole number from 0 to 999,999,999;
 *  - the feature is one a single website can hold: a customer-wide one (how many websites they may
 *    have) is set by the plan only;
 *  - the feature is not one that holds only what the customer pays for (FeatureRegistry::bought, the
 *    `*.extra` keys): staff and operator commands are refused (bought_only), and give such a thing for free
 *    through its own gift key (`*.gift`), which adds to it. The platform writes a bought key from the paid
 *    plan through platformWrite() alone (SyncSiteFeatures; an arch test keeps it so), and moveHandValue()
 *    moves a value someone wrote there by hand to its gift key (the release one-off);
 *  - a value comes with a reason (at most REASON_MAX characters), kept on the row with who wrote it
 *    (`set_by`, null for the platform itself) and shown beside the value; the row's updated_at says
 *    when. Staff writing the value the website already holds refresh the reason and who (their audit
 *    entry says so); the platform writing it again (a console command) leaves them as they are.
 *    «Hoàn tác» puts a row just taken away back as it was ($putBack), with no reason rule: a row
 *    written before reasons were kept has none. Its history row carries the reason put back; a value a
 *    release step kept comes back as the release step's (KeepSiteFeatures::isKept), so it is kept again.
 *
 * An override only changes what the website may do NEXT: whatever it already has above a lowered
 * limit stays (the code that owns each feature checks it when something is added).
 *
 * A real change leaves a `feature_overridden` row in the website's customer's history
 * (tenant_history) in the same transaction — the tenant context's — naming the website as it is now
 * (ulid and name), the feature and the new value (null: cleared). Setting the value the website
 * already holds, or clearing what it does not hold, changes nothing and records nothing, with one
 * exception: staff (an actor given) setting by hand the value a release step kept
 * (KeepSiteFeatures::isKept, the website's latest row for the feature) is recorded, so the value is
 * theirs from then on and a plan bought later leaves it.
 *
 * Who may grant features is the caller's check. Runs inside the tenant context.
 */
final readonly class OverrideSiteFeature
{
    /** The longest reason a website's own value keeps, in characters (site_features.reason varchar(500)). */
    public const int REASON_MAX = 500;

    /**
     * The reason kept with a value an operator command sets (`site:feature`, `site:locale --limit`): no person
     * gave it. Stored as is; the console shows it in the reader's language.
     */
    public const string CONSOLE_REASON = 'Đặt bằng lệnh vận hành trên máy chủ';

    /**
     * @param  int|null  $actorUserId  who made the change, for the customer's history and the row; null from the console or a release step
     * @param  string|null  $reason  why, for the row and the customer's history row (a release step names its rule); a value needs one, a clear may have none
     * @param  array{reason: string|null, set_by: int|null, at: string}|null  $putBack  «Hoàn tác»: the row a clear just took away, its reason, who and when put back as they were
     * @return bool|int|null the override this replaced or removed; null when there was none
     *
     * @throws FeatureChangeRejectedException unknown_feature · wrong_kind · customer_wide · bought_only · reason_required · reason_too_long
     */
    public function handle(string $key, bool|int|null $value, ?int $actorUserId = null, ?string $reason = null, ?array $putBack = null): bool|int|null
    {
        return $this->write($key, $value, $actorUserId, $reason, $putBack, false);
    }

    /**
     * The platform's own write of the current website's value for $key under $reason, with no person: what
     * handle() does with no actor, a bought key (FeatureRegistry::bought) included. Only SyncSiteFeatures
     * calls it (tests/Arch/BoughtFeatureWriterTest), so a bought key holds only what the paid plan gives.
     *
     * @return bool|int|null the override this replaced or removed; null when there was none
     *
     * @throws FeatureChangeRejectedException unknown_feature · wrong_kind · customer_wide · reason_required · reason_too_long
     */
    public function platformWrite(string $key, bool|int|null $value, string $reason): bool|int|null
    {
        return $this->write($key, $value, null, $reason, null, true);
    }

    /**
     * Move the current website's value of the bought key $from to its gift key $to when anyone but the
     * platform under $platformReason wrote it (a person, an operator command, a release step): the value it
     * gave was a gift. The row keeps its value, reason, who and when, under $to; where the website already
     * holds a value of $to, the two add up there (at most LIMIT_MAX) and the $from row goes. One history row
     * (no person, $reason) names $to and what it holds now. Whether there was such a value; $dry only reads.
     * The release one-off (Billing's billing:move-gift-languages) is its only caller.
     */
    public function moveHandValue(string $from, string $to, string $platformReason, string $reason, bool $dry = false): bool
    {
        $all = FeatureRegistry::all();
        if (! FeatureRegistry::bought($from) || FeatureRegistry::gift($from) !== $to || ($all[$from]['kind'] ?? null) !== 'limit'
            || ($all[$to]['kind'] ?? null) !== 'limit' || $all[$to]['scope'] !== 'site') {
            throw new LogicException('A hand value moves only from a bought limit to its own gift key.');
        }
        if (! $dry) {
            // in key order, as every writer of several keys takes them
            $keys = [$from, $to];
            sort($keys);
            foreach ($keys as $key) {
                self::lock($key);
            }
        }

        // BelongsToSite scopes the read and the writes to the current website.
        $rows = SiteFeature::query()->whereIn('feature_key', [$from, $to])->get()->keyBy('feature_key');
        $row = $rows->get($from);
        if ($row === null || ($row->getAttribute('set_by') === null && $row->getAttribute('reason') === $platformReason)) {
            return false;
        }
        if ($dry) {
            return true;
        }

        $value = Cast::int(FeatureRegistry::read($row->getAttribute('value'), $from));
        $held = $rows->get($to);
        if ($held === null) {
            // the same row under its new key: value, reason, who and when unchanged
            SiteFeature::query()->whereKey($row->getKey())->toBase()->update(['feature_key' => $to]);
        } else {
            $value = min(FeatureRegistry::LIMIT_MAX, Cast::int(FeatureRegistry::read($held->getAttribute('value'), $to)) + $value);
            $held->fill(['value' => $value])->save();
            $row->delete();
        }
        $this->recordHistory($to, $value, null, $reason);

        return true;
    }

    /**
     * @param  array{reason: string|null, set_by: int|null, at: string}|null  $putBack
     *
     * @throws FeatureChangeRejectedException
     */
    private function write(string $key, bool|int|null $value, ?int $actorUserId, ?string $reason, ?array $putBack, bool $platform): bool|int|null
    {
        $feature = FeatureRegistry::all()[$key] ?? null;

        if ($feature === null) {
            throw new FeatureChangeRejectedException('unknown_feature');
        }
        if ($feature['scope'] !== 'site') {
            throw new FeatureChangeRejectedException('customer_wide');
        }
        // what the customer pays for is the paid plan's alone: a gift goes to its own key
        if (! $platform && FeatureRegistry::bought($key)) {
            throw new FeatureChangeRejectedException('bought_only');
        }

        if ($value !== null && FeatureRegistry::refusal($key, $value) !== null) {
            throw new FeatureChangeRejectedException('wrong_kind');
        }

        $reason = trim($reason ?? '');
        $reason = $reason === '' ? null : $reason;
        if ($reason !== null && mb_strlen($reason) > self::REASON_MAX) {
            throw new FeatureChangeRejectedException('reason_too_long');
        }
        $putBack = $value === null ? null : $putBack;
        if ($value !== null && $reason === null && $putBack === null) {
            throw new FeatureChangeRejectedException('reason_required');
        }

        self::lock($key);

        // BelongsToSite scopes both the read and the write to the current website.
        $row = SiteFeature::query()->firstWhere('feature_key', $key);
        $stored = $row?->getAttribute('value');
        $was = is_bool($stored) || is_int($stored) ? $stored : null;

        // a clear is a no-op only when there is no row at all: a stored value of an unexpected
        // shape still goes when cleared
        if ($value === null ? $row === null : $was === $value) {
            if ($row !== null && $putBack === null && $actorUserId !== null) {
                // the same value written again by staff: its reason and who are theirs (their audit entry
                // says so); the platform writing it again leaves the note of whoever gave it
                $row->fill(['reason' => $reason, 'set_by' => $actorUserId]);
                if ($row->isDirty()) {
                    $row->save();
                }
            }
            if ($value !== null && $actorUserId !== null && $this->lastKept($key)) {
                $this->recordHistory($key, $value, $actorUserId, $reason);
            }

            return $was;
        }

        if ($value === null) {
            $row->delete();
        } else {
            SiteFeature::query()->updateOrCreate(['feature_key' => $key], ['value' => $value] + ($putBack === null
                ? ['reason' => $reason, 'set_by' => $actorUserId]
                : ['reason' => $putBack['reason'], 'set_by' => $putBack['set_by'], 'updated_at' => $putBack['at']]));
        }

        if ($putBack === null) {
            $this->recordHistory($key, $value, $actorUserId, $reason);
        } elseif ($putBack['set_by'] === null && $putBack['reason'] === KeepSiteFeatures::REASON && $this->keptBeforeClear($key, $value)) {
            // a value a release step kept, taken away and put straight back: the release step's again. Only the
            // kept row itself counts: a staff value put back after a release step gave and lost the same value stays staff's
            $this->recordHistory($key, $value, null, KeepSiteFeatures::REASON);
        } else {
            $this->recordHistory($key, $value, $actorUserId, $putBack['reason']);
        }

        event(new SiteFeatureOverridden(app(CurrentSite::class)->id(), $key, $value));

        return $was;
    }

    /**
     * Make a value a release step kept for the current website (its latest history row for $key is a
     * kept one, KeepSiteFeatures::isKept) the website's own, the value unchanged: one history row with $reason and
     * no actor, so a plan bought later leaves it (KeepSiteFeatures::clear reads only the latest row), and
     * $reason on the row, written by the platform. Whether the website held such a value; $dry only reads.
     */
    public function adopt(string $key, string $reason, bool $dry = false): bool
    {
        // a bought key is never a value a release step kept: what it holds is the paid plan's
        if (FeatureRegistry::bought($key)) {
            throw new FeatureChangeRejectedException('bought_only');
        }
        if (! $dry) {
            self::lock($key);
        }
        // BelongsToSite scopes the read to the current website.
        $row = SiteFeature::query()->firstWhere('feature_key', $key);
        $stored = $row?->getAttribute('value');
        if ($row === null || (! is_bool($stored) && ! is_int($stored)) || ! $this->lastKept($key)) {
            return false;
        }
        if (! $dry) {
            $row->fill(['reason' => $reason, 'set_by' => null])->save();
            $this->recordHistory($key, $stored, null, $reason);
        }

        return true;
    }

    /**
     * One change of a website's feature at a time, every caller included (the admin screens, the
     * console commands): a transaction-scoped lock on (current website, feature), taken before the
     * value is read. A row lock cannot do this, as it cannot hold a row that is not there yet.
     */
    public static function lock(string $key): void
    {
        // The website's customer first, share-locked as the history row's insert locks it: a plan change
        // holds that row for update and then takes this lock (KeepSiteFeatures::clear), so every writer
        // takes the two in that order and none waits on the other in a circle. A caller that already
        // holds the row (KeepSiteFeatures::fill, ::clear) waits for nothing here.
        DB::select("select id from tenants where id = (select tenant_id from sites where id = nullif(current_setting('app.current_site_id', true), '')::bigint) for key share");
        DB::select("select pg_advisory_xact_lock(hashtextextended('site_feature:' || current_setting('app.current_site_id', true) || ':' || ?, 0))", [$key]);
    }

    /** Whether the website's latest history row for $key is a value a release step kept. */
    private function lastKept(string $key): bool
    {
        $latest = $this->latest($key, 1);

        return $latest !== [] && KeepSiteFeatures::isKept($latest[0]);
    }

    /**
     * Whether the website's latest history row for $key takes its value away and the one before it is
     * $value as a release step kept it: what «Hoàn tác» right after «Bỏ ghi đè» of a kept value finds.
     */
    private function keptBeforeClear(string $key, bool|int $value): bool
    {
        $latest = $this->latest($key, 2);

        return count($latest) === 2 && ($latest[0]->meta['value'] ?? null) === null
            && KeepSiteFeatures::isKept($latest[1]) && ($latest[1]->meta['value'] ?? null) === $value;
    }

    /**
     * The website's newest $n history rows for $key, newest first. The customer's history is read newest
     * first and picked here: its meta is only ever shown, never queried.
     *
     * @return list<TenantHistory>
     */
    private function latest(string $key, int $n): array
    {
        $site = Site::query()->withTrashed()->findOrFail(app(CurrentSite::class)->id(), ['id', 'tenant_id', 'ulid']);
        $found = [];
        foreach (TenantHistory::query()->where('tenant_id', $site->tenant_id)->where('kind', TenantHistory::KIND_FEATURE_OVERRIDDEN)
            ->lazyByIdDesc(200, 'id') as $row) {
            $meta = $row->meta ?? [];
            if (($meta['site'] ?? null) === $site->ulid && ($meta['feature'] ?? null) === $key) {
                $found[] = $row;
                if (count($found) === $n) {
                    break;
                }
            }
        }

        return $found;
    }

    private function recordHistory(string $key, bool|int|null $value, ?int $actorUserId, ?string $reason): void
    {
        // sites is platform-wide (D6): read as is, the current website's own row.
        $site = Site::query()->withTrashed()->findOrFail(app(CurrentSite::class)->id(), ['id', 'tenant_id', 'ulid', 'name']);

        TenantHistory::query()->create([
            'tenant_id' => $site->tenant_id,
            'kind' => TenantHistory::KIND_FEATURE_OVERRIDDEN,
            'actor_user_id' => $actorUserId,
            'reason' => $reason,
            'meta' => ['site' => $site->ulid, 'site_name' => $site->name, 'feature' => $key, 'value' => $value],
        ]);
    }
}
