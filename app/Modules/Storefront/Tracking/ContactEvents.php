<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Theme\Theming\StorefrontSettings;

/**
 * Which of the website's tools are told of a tap on its floating contact buttons, while the website sends
 * taps to its tools (FloatingContact::track()): Google Analytics (`contact_click`), Meta Pixel and TikTok
 * Pixel (`Contact`). In the browser resources/js/sf-consent.js tells them, each only for a visitor whose
 * newest choice allows it; where the website does not ask for consent, GoogleTag::INIT tells Google
 * Analytics, and the pixels never run. No other tool runs on a page (TrackingProviders). What the website
 * pasted in its extra embed code is not read here: a platform whose own tag stands there keeps that tag, and
 * sf-ad-pixels.js then tells it of no tap, though its name is in the list. The list speaks of the website,
 * not of each tap: a page printed without the tool's tag (for a signed-in visitor, a page not found, a search
 * page for the pixels), a browser that asked not to be tracked and a page whose own pixel script
 * (sf-ad-pixels.js) has not run yet send nothing.
 */
final readonly class ContactEvents
{
    /** The tools a tap is sent to, by the name the «Nút liên hệ nổi» screen calls them. */
    private const array NAMES = ['ga4' => 'GA4', 'meta' => 'Meta Pixel', 'tiktok' => 'TikTok Pixel'];

    public function __construct(private StorefrontSettings $settings, private ConsentNotices $notices) {}

    /**
     * The names of the tools the pages of the website in context really tell, by the rules those pages are
     * printed with: switched on with an accepted id, on a plan with `tracking.integrations`
     * (ConsentNotices::switchedOn(), one query, skipped where the «Tích hợp» screen was never saved; the
     * website's main address costs none when the request came to it), and the pixels only where the website asks
     * for consent, on its own domain.
     *
     * @return list<string>
     */
    public function toolNames(): array
    {
        $tracking = $this->settings->get(GoogleTag::SETTINGS_GROUP, GoogleTag::SETTINGS_KEY);
        if (! is_array($tracking)) {
            return [];
        }
        $on = $this->notices->switchedOn();
        if (AdPixels::config($on) !== [] && ! (($tracking['consent_mode'] ?? null) !== 'off' && AdPixels::runsOnMainAddress($this->here()))) {
            $on = array_diff_key($on, array_flip(AdPixels::TOOLS));
        }

        return array_values(array_intersect_key(self::NAMES, $on));
    }

    /** What the host of this request resolved to (none in a job or a command). */
    private function here(): ?ResolvedHost
    {
        $resolved = request()->attributes->get(ResolvedHost::class);

        return $resolved instanceof ResolvedHost ? $resolved : null;
    }
}
