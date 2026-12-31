<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Storefront\Support\PrivacyPolicyLink;

/**
 * Saves the website's privacy page (SetChosenPage's rules), read by PrivacyPolicyLink: the page the
 * consent bar, the footer's link and every lead form's consent sentence point at. Null removes the
 * choice: the consent bar and the forms then point at the page found by its usual slug, and the footer
 * does so only beside the cookie notice.
 */
final readonly class SetConsentPolicyPage
{
    public function __construct(private SetChosenPage $pages) {}

    /** @throws SettingsChangeRejected */
    public function handle(?string $ulid): void
    {
        $this->pages->handle(PrivacyPolicyLink::SETTING_GROUP, PrivacyPolicyLink::SETTING_KEY, 'settings.consent_policy_page.changed', $ulid);
    }
}
