<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Cms\Models\Entry;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Gate;

/**
 * Saves the website's privacy page (site setting `tracking.consent_policy_page`, `{"ulid": …}`, read by
 * PrivacyPolicyLink): the page the consent bar, its footer link and every lead form's consent sentence
 * point at. Only a published page of this website is taken: the ulid is looked up through the site's
 * scope (BelongsToSite, under RLS), so another website's page, a post, a page that is not published,
 * one in the trash or an unknown (or empty) id throws a SettingsChangeRejected (choice_invalid) and
 * nothing is written. The row's own ulid is stored, never the value as sent. Null removes the choice,
 * which brings back the page found by its usual slug.
 *
 * A page unpublished or deleted later is not followed here: the reader passes over a choice it can no
 * longer show and falls back by itself. Behind the settings permission, in the site's settings
 * transaction (SettingsWrite).
 */
final class SetConsentPolicyPage
{
    /** @throws SettingsChangeRejected */
    public function handle(?string $ulid): void
    {
        Gate::authorize('settings.manage');

        SettingsWrite::run(PrivacyPolicyLink::SETTING_KEY, function () use ($ulid): void {
            $row = SiteSetting::query()
                ->where('group_name', PrivacyPolicyLink::SETTING_GROUP)
                ->where('key', PrivacyPolicyLink::SETTING_KEY)
                ->lockForUpdate()
                ->first();
            if ($ulid === null) {
                $row?->delete();

                return;
            }

            $page = Entry::query()
                ->where('ulid', $ulid)
                ->where('type', 'page')
                ->where('status', 'published')
                ->first(['id', 'ulid'])
                ?? throw new SettingsChangeRejected('choice_invalid', PrivacyPolicyLink::SETTING_KEY);

            SiteSetting::query()->updateOrCreate(
                ['group_name' => PrivacyPolicyLink::SETTING_GROUP, 'key' => PrivacyPolicyLink::SETTING_KEY],
                ['value' => ['ulid' => $page->ulid]],
            );
        });
    }
}
