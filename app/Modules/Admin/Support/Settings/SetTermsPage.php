<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Storefront\Support\TermsPageLink;

/** Saves the website's terms page (SetChosenPage's rules), which the footer links; null takes the link away. */
final readonly class SetTermsPage
{
    public function __construct(private SetChosenPage $pages) {}

    /** @throws SettingsChangeRejected */
    public function handle(?string $ulid): void
    {
        $this->pages->handle(TermsPageLink::SETTING_GROUP, TermsPageLink::SETTING_KEY, 'settings.terms_page.changed', $ulid);
    }
}
