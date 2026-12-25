<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Theme\Theming\StorefrontSettings;

/**
 * Which of the website's tools are told of a tap on its floating contact buttons, while the website sends
 * taps to its tools (FloatingContact::track()): Google Analytics (`contact_click`), Meta Pixel and TikTok
 * Pixel (`Contact`). In the browser resources/js/sf-consent.js tells them, each only for a visitor whose
 * newest choice allows it; where the website does not ask for consent, GoogleTag::INIT tells Google
 * Analytics, and the pixels never run. Google Ads, which GoogleTag may run too, is told of no tap. What the
 * website pasted in its extra embed code is not read here: a platform whose own tag stands there keeps that
 * tag, and sf-ad-pixels.js then tells it of no tap, though its name is in the list. The list speaks of the
 * website, not of each tap: a page printed without a tool's tag (for a signed-in visitor, a page not found, a
 * search page for the pixels) does not tell that tool, a browser that asked not to be tracked tells none, and
 * a pixel hears nothing before its own script (sf-ad-pixels.js) has run.
 */
final readonly class ContactEvents
{
    /** The tools a tap is sent to, by the name the «Nút liên hệ nổi» screen calls them. */
    private const array NAMES = ['ga4' => 'GA4', 'meta' => 'Meta Pixel', 'tiktok' => 'TikTok Pixel'];

    public function __construct(private StorefrontSettings $settings, private ConsentNotices $notices) {}

    /**
     * The website's saved tools (switched on with an accepted id) by name: `runs`, those its pages really
     * tell, by the rules they are printed with, and `held`, those they do not. A plan without
     * `tracking.integrations` holds all (one query, skipped where the «Tích hợp» screen was never saved); the
     * pixels are also held unless the website asks for consent on its own domain (AdPixels::waitsFor(); its
     * main address costs no query when the request came to it). `look` is the tool to open on «Tích hợp» for
     * more: the first that runs, else the first held for a reason of its own; null when there is none or the
     * plan holds them all. `allowed`: the plan has the tools, whatever is saved (read
     * with the settings, no query of its own).
     *
     * @return array{runs: list<string>, held: list<string>, look: string|null, allowed: bool}
     */
    public function tools(): array
    {
        $tracking = $this->settings->get(GoogleTag::SETTINGS_GROUP, GoogleTag::SETTINGS_KEY);
        $allowed = SiteIntegrations::allowedFrom($this->settings->plan(SiteIntegrations::FEATURE_INTEGRATIONS));
        if (! is_array($tracking)) {
            return ['runs' => [], 'held' => [], 'look' => null, 'allowed' => $allowed];
        }
        $saved = $this->notices->saved();
        $on = $saved['allowed'] ? $saved['on'] : [];
        if (AdPixels::config($on) !== [] && AdPixels::waitsFor($tracking['consent_mode'] ?? null, fn (): bool => AdPixels::runsOnMainAddress()) !== null) {
            $on = array_diff_key($on, array_flip(AdPixels::TOOLS));
        }

        return [
            'runs' => array_values(array_intersect_key(self::NAMES, $on)),
            'held' => array_values(array_intersect_key(self::NAMES, array_diff_key($saved['on'], $on))),
            'look' => $saved['allowed'] ? array_key_first(array_intersect_key(self::NAMES, $on) ?: array_intersect_key(self::NAMES, $saved['on'])) : null,
            'allowed' => $allowed,
        ];
    }
}
