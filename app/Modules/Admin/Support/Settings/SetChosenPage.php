<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Gate;

/**
 * Saves one page the website chose for a link of its own (site setting `$group.$key`, `{"ulid": …}`):
 * its privacy page (SetConsentPolicyPage), its terms (SetTermsPage). Only a page the reader shows to
 * every visitor is taken (PrivacyPolicyLink::showable() in the site's default language, the language the
 * reader falls back to for a visitor whose own has no published words): the ulid is looked up through
 * the site's scope (BelongsToSite, under RLS), so another website's page, a post, a page that is not
 * published, one past its end time, one with no published words in the default language (even when
 * another language has them), one in the trash or an unknown (or empty) id throws a
 * SettingsChangeRejected (choice_invalid) and nothing is written. The admin is never told a choice was
 * saved that the storefront then ignores, in any language. The row's own ulid is stored, never the value
 * as sent. Null removes the choice.
 *
 * A page unpublished or deleted later, or a default language changed later, is not followed here: the
 * reader passes over a choice it can no longer show. Behind the settings permission, in the site's
 * settings transaction (SettingsWrite). A change of choice leaves an audit row (best-effort) naming the
 * earlier and the new page by their ulids; saving the same choice again, or clearing none, leaves none.
 */
final class SetChosenPage
{
    /** @throws SettingsChangeRejected */
    public function handle(string $group, string $key, string $action, ?string $ulid): void
    {
        Gate::authorize('settings.manage');

        [$from, $to] = SettingsWrite::run($key, function () use ($group, $key, $ulid): array {
            $row = SiteSetting::query()
                ->where('group_name', $group)
                ->where('key', $key)
                ->lockForUpdate()
                ->first();
            $from = Cast::arr($row?->value)['ulid'] ?? null;
            $from = is_string($from) ? $from : null;
            if ($ulid === null) {
                $row?->delete();

                return [$from, null];
            }

            $page = Entry::query()
                ->where('ulid', $ulid)
                ->where(fn ($query) => PrivacyPolicyLink::showable($query, [app(SiteLocale::class)->default()]))
                ->first(['id', 'ulid'])
                ?? throw new SettingsChangeRejected('choice_invalid', $key);

            SiteSetting::query()->updateOrCreate(
                ['group_name' => $group, 'key' => $key],
                ['value' => ['ulid' => $page->ulid]],
            );

            return [$from, $page->ulid];
        });

        if ($from !== $to) {
            Audit::record($action, ['meta' => ['from' => $from, 'to' => $to]]);
        }
    }
}
