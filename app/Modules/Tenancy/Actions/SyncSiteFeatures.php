<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\SiteFeature;

/**
 * Make the current website's own feature values that the platform keeps under one reason (`$reason`, no
 * person: what a website's paid plan gives it, Billing\Support\SiteComposition) match `$values`, through
 * OverrideSiteFeature (the one write path, one history row per real change):
 *  - a value of `$values` is written where the website holds no value, holds one under `$reason`, or holds
 *    one a release step kept while its customer had no plan (KeepSiteFeatures::REASON: a plan the customer
 *    pays for decides, as KeepSiteFeatures::clear does; the same value is taken over unchanged), and a value
 *    bought on top (`*.extra`) is written whoever gave the one there, as it is what was paid for;
 *  - a value given by hand (staff, an operator command) or kept because the website used it
 *    (KeepSiteFeatures::IN_USE_REASON) stays, and its key is returned as `kept` when it differs;
 *  - a value held under `$reason` that `$values` no longer has is taken away, so the plan decides again.
 *
 * Every key involved is locked first, in key order (OverrideSiteFeature::lock: the customer row, then the
 * feature), then the rows are read once. Runs inside the tenant context; the caller checks the values are
 * the website's to hold.
 */
final readonly class SyncSiteFeatures
{
    public function __construct(private OverrideSiteFeature $override) {}

    /**
     * @param  array<string, bool|int>  $values  feature key => the website's value
     * @param  string  $reason  the platform's reason the values are kept under (at most OverrideSiteFeature::REASON_MAX characters)
     * @return array{written: list<string>, cleared: list<string>, kept: list<string>}
     */
    public function handle(array $values, string $reason): array
    {
        // BelongsToSite: the current website's rows
        $keys = array_values(array_unique([...array_keys($values), ...array_map(Cast::string(...),
            SiteFeature::query()->where('reason', $reason)->whereNull('set_by')->pluck('feature_key')->all())]));
        sort($keys);
        foreach ($keys as $key) {
            OverrideSiteFeature::lock($key);
        }
        $rows = SiteFeature::query()->whereIn('feature_key', $keys)->get(['feature_key', 'value', 'reason', 'set_by'])->keyBy('feature_key');

        $written = $cleared = $kept = [];
        foreach ($keys as $key) {
            $row = $rows->get($key);
            $byPlatform = $row !== null && $row->getAttribute('set_by') === null;
            $ours = $byPlatform && $row->getAttribute('reason') === $reason;
            $keptForNoPlan = $byPlatform && $row->getAttribute('reason') === KeepSiteFeatures::REASON;

            if (! array_key_exists($key, $values)) {
                // read again under the lock: only a value still held under $reason goes
                if ($ours) {
                    $this->override->handle($key, null, null, $reason);
                    $cleared[] = $key;
                }

                continue;
            }
            $value = $values[$key];
            $stored = $row?->getAttribute('value');
            if ($row !== null && ! $ours && ! $keptForNoPlan && ! str_ends_with($key, '.extra')) {
                if ($stored !== $value) {
                    $kept[] = $key;
                }

                continue;
            }
            if ($stored === $value) {
                if ($keptForNoPlan) {
                    $this->override->adopt($key, $reason);
                }

                continue;
            }
            $this->override->handle($key, $value, null, $reason);
            $written[] = $key;
        }

        return ['written' => $written, 'cleared' => $cleared, 'kept' => $kept];
    }
}
