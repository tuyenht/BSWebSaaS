<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * The one write of the website's places (offices, shops, warehouses, factories other than the head office)
 * from an admin screen: the list `factories` of the setting `storefront.footer`, checked and stored as
 * BranchList does. The list is replaced whole, and only while the stored one is still the one the screen
 * opened with; otherwise the save is refused (conflict) and nothing is written. Every other key of the row,
 * the footer's own, stays as it is now (the row is locked).
 *
 * A website that never saved its footer shows the classic one. Saving its places alone must not change the
 * look of every page, so a row first made here is marked StorefrontChrome::PLACES_ONLY: the footer stays
 * classic until the footer itself is saved (SetSiteChrome takes the mark off).
 *
 * Refusals of a value are SettingsChangeRejected with BranchList's `field` ("factories.N.lat"…).
 */
final class SetPlaces
{
    /**
     * @param  list<array<string, mixed>>  $places  the whole new list
     * @param  string  $seen  SetSiteChrome::fingerprint() of the list when the screen opened
     *
     * @throws AuthorizationException
     * @throws SettingsChangeRejected
     */
    public function handle(array $places, string $seen): void
    {
        Gate::authorize('settings.manage');
        $default = app(SiteLocale::class)->default();
        BranchList::checked($places, $default);

        SettingsWrite::run('places', function () use ($places, $seen, $default): void {
            $row = SetSiteChrome::row('footer');
            $value = Cast::arr($row->getAttribute('value'));
            $stored = array_values(Cast::arr($value['factories'] ?? null));
            if (SetSiteChrome::fingerprint($stored) !== $seen) {
                throw new SettingsChangeRejected('conflict', 'factories');
            }
            $next = [...$value, 'factories' => BranchList::stored($places, $default)];
            if (SetSiteChrome::fingerprint($next['factories']) === SetSiteChrome::fingerprint(StorefrontChrome::keyed($stored))) {
                return;   // the same places: no row is made for an empty list either
            }
            if (! $row->exists) {
                $next[StorefrontChrome::PLACES_ONLY] = true;
            }
            SetSiteChrome::save($row, $value, $next);
            BranchList::syncUsage(Cast::int($row->getKey()), $next['factories']);
            SiteProfile::query()->first()?->touch();
            Audit::record('settings.places.changed');
        });
    }
}
