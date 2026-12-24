<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

/**
 * The code-defined catalog of tracking and integration tools a website can switch on (the
 * «Tích hợp & Theo dõi» page, board c-integrations-panel). A tool is a row here, never a migration:
 * site_integrations stores only its key. Ownership checks (Search Console, Bing, Facebook domain)
 * stay in the storefront `verification` setting, and the server-side switch is a website setting,
 * so neither is a tool here. The storefront runs six of them in the visitor's browser: `ga4` and `gads`
 * (GoogleTag), `meta` and `tiktok` (AdPixels: on the website's own domain, once the visitor allows ads),
 * `tawk` and `zalo_oa` (ChatWidget: one of them, once the visitor presses «Chat»).
 *
 * Per tool:
 *  - `group` places it on the page;
 *  - `pattern` is what its id must look like;
 *  - `consent` is the consent group it waits for (`analytics`, `marketing`, or null when it sets
 *    nothing on the visitor's device until they ask for it);
 *  - `server` says it can also be sent from the server;
 *  - `secret` names the server-only token it takes;
 *  - `csp` lists the hosts its script loads from, as the page summarises them (the board's list);
 *    what a storefront page actually allows, per directive, is cspSources();
 *  - `heavy` marks a widget that is best loaded on a click;
 *  - `intl` marks a foreign-market tool;
 *  - `replay` marks session recording with a sampled share;
 *  - `kb` is the board's size estimate; for `meta` and `tiktok`, what the platform's scripts weigh gzipped.
 *
 * The board's «Gửi khách liên hệ sang phần mềm khác» row (`webhook`) has no id: its address works
 * like a password, so it is stored encrypted with its signing key (SiteIntegrations::saveWebhook())
 * and never in public_id — its pattern matches nothing, so accepts() never takes it. What an address
 * must be is Webhook\WebhookAddress; the lead sender is Leads\SendLeadWebhook.
 *
 * @phpstan-type Provider array{name: string, group: 'analytics'|'ads'|'support'|'advanced'|'intl', pattern: non-empty-string, consent: 'analytics'|'marketing'|null, server: bool, secret: bool, csp: list<string>, heavy: bool, intl: bool, replay: bool, kb: int}
 */
final class TrackingProviders
{
    /**
     * The tools whose token only the server copy uses: the «Tích hợp» page shows its field only while
     * the website's «Thu thập phía máy chủ» is on (IntegrationsSettings::TOKEN_NAMES says the same).
     * A send with such a token needs that switch on and the website's plan to carry `tracking.server_side`.
     */
    public const array SERVER_SIDE_SECRETS = ['ga4', 'gads'];

    /** The webhook row: leads sent from the server to the website's own address (no id, no script). */
    public const string WEBHOOK = 'webhook';

    /** The shares of sessions a replay tool may record, and the recommended one. */
    public const array SAMPLE_RATES = [10, 25, 50, 100];

    public const int SAMPLE_RATE_RECOMMENDED = 25;

    /** @return array<string, Provider> */
    public static function all(): array
    {
        $tool = static fn (string $name, string $group, string $pattern, ?string $consent, array $csp, int $kb, array $flags = []): array => [
            'name' => $name, 'group' => $group, 'pattern' => $pattern, 'consent' => $consent,
            'server' => in_array('server', $flags, true), 'secret' => in_array('secret', $flags, true), 'csp' => $csp,
            'heavy' => in_array('heavy', $flags, true), 'intl' => $group === 'intl', 'replay' => in_array('replay', $flags, true), 'kb' => $kb,
        ];

        /** @var array<string, Provider> */
        return [
            'ga4' => $tool('Google Analytics 4', 'analytics', '/^G-[A-Z0-9]{6,}$/i', 'analytics', ['*.google-analytics.com', 'googletagmanager.com'], 28, ['server', 'secret']),
            'clarity' => $tool('Microsoft Clarity', 'analytics', '/^[a-z0-9]{6,}$/i', 'analytics', ['*.clarity.ms'], 16, ['replay']),
            'meta' => $tool('Meta Pixel (Facebook)', 'ads', '/^\d{10,20}$/', 'marketing', ['connect.facebook.net'], 116, ['server', 'secret']),
            'gads' => $tool('Google Ads', 'ads', '/^AW-\d{6,}$/i', 'marketing', ['googleadservices.com', 'googletagmanager.com'], 22, ['server', 'secret']),
            // upper case only, as TikTok issues them: case-blind, «createElement» in a pasted snippet would pass
            'tiktok' => $tool('TikTok Pixel', 'ads', '/^C[A-Z0-9]{10,}$/', 'marketing', ['analytics.tiktok.com'], 109, ['server', 'secret']),
            'zalo' => $tool('Zalo Pixel', 'ads', '/^\d{8,}$/', 'marketing', ['sp.zalo.me'], 14),
            'zalo_oa' => $tool('Zalo OA Chat', 'support', '/^\d{6,}$/', null, ['sp.zalo.me', 'page.widget.zalo.me'], 40, ['heavy']),
            // property id (24 hex) / widget id: nothing that could break out of a script or attribute when printed
            'tawk' => $tool('Tawk.to Live Chat', 'support', '/^[a-f0-9]{24}\/[a-z0-9]{1,32}$/i', null, ['*.tawk.to'], 35, ['heavy']),
            'gtm' => $tool('Google Tag Manager (client)', 'advanced', '/^GTM-[A-Z0-9]{5,}$/i', 'marketing', ['googletagmanager.com'], 45, ['heavy']),
            // the address is kept with the signing key, never as an id: a pattern that matches nothing
            'webhook' => $tool('Gửi khách liên hệ sang phần mềm khác', 'advanced', '/(?!)/', null, [], 0, ['server']),
            'pinterest' => $tool('Pinterest Tag', 'intl', '/^\d{6,}$/', 'marketing', ['s.pinimg.com'], 18, ['server', 'secret']),
            'linkedin' => $tool('LinkedIn Insight Tag', 'intl', '/^\d{4,}$/', 'marketing', ['snap.licdn.com'], 20),
            'x_ads' => $tool('X (Twitter) Pixel', 'intl', '/^[a-z0-9]{5,}$/i', 'marketing', ['static.ads-twitter.com'], 18),
            'snapchat' => $tool('Snap Pixel', 'intl', '/^[a-z0-9-]{8,}$/i', 'marketing', ['sc-static.net'], 18, ['server', 'secret']),
            'reddit' => $tool('Reddit Pixel', 'intl', '/^[at]2_[a-z0-9]+$/i', 'marketing', ['*.reddit.com'], 16),
        ];
    }

    /**
     * The tools a storefront page prints today, and per directive the sources each needs in the
     * page's Content-Security-Policy. Google's (GoogleTag) are as Google's guide «Use a Content Security Policy» for the Google
     * tag lists them (developers.google.com/tag-platform/security/guides/csp: Google Analytics with
     * Ads features, and Google Ads conversions and remarketing; read 09/12/2026). No wildcard on the
     * right of a host is possible in CSP, so the guide's google.<TLD> is named one by one: Vietnam's
     * here; one a visitor abroad reaches shows up in the Report-Only round (/_csp-report) before the
     * list is enforced. A host the guide's `*.google.com` already covers is not listed again.
     *
     * Meta and TikTok (AdPixels) publish no full list. Meta documents its script host; the other hosts are
     * the ones their public scripts name (read 24/12/2026), so the Report-Only round proves them too. Meta's
     * script may post a view through a form in a hidden frame, hence its frame-src and form-action.
     *
     * The live chats (ChatWidget) name the provider's own hosts and nothing wider, enforced as they are:
     * Tawk.to's embed script (embed.tawk.to) draws its window in frames of this page, so its styles, fonts
     * and sounds are asked for under this page's policy; its messages go through *.tawk.to over https and a
     * socket (`https:` never covers `wss:`). It also names shared code hosts (cdn.jsdelivr.net for emoji,
     * fonts.googleapis.com): not allowed, as anyone can publish there. Zalo's script (one file)
     * opens one frame (page.widget.zalo.me) and, for a chat, asks for nothing else but its own statistics
     * script (za.zdn.vn), which stays refused: the chat opens without it (its script run on 25/12/2026).
     */
    private const array CSP_SOURCES = [
        'ga4' => [
            'script-src' => ['https://www.googletagmanager.com'],
            'img-src' => ['https://www.googletagmanager.com', 'https://*.google-analytics.com', 'https://*.g.doubleclick.net', 'https://*.google.com', 'https://*.google.com.vn'],
            'connect-src' => ['https://www.googletagmanager.com', 'https://*.google-analytics.com', 'https://*.g.doubleclick.net', 'https://*.google.com', 'https://*.google.com.vn', 'https://pagead2.googlesyndication.com'],
            'frame-src' => ['https://www.googletagmanager.com'],
        ],
        'gads' => [
            'script-src' => ['https://www.googletagmanager.com', 'https://www.googleadservices.com', 'https://www.google.com'],
            'img-src' => ['https://www.googletagmanager.com', 'https://www.googleadservices.com', 'https://googleads.g.doubleclick.net', 'https://pagead2.googlesyndication.com', 'https://www.google.com', 'https://www.google.com.vn'],
            'connect-src' => ['https://www.googletagmanager.com', 'https://www.googleadservices.com', 'https://googleads.g.doubleclick.net', 'https://pagead2.googlesyndication.com', 'https://www.google.com', 'https://www.google.com.vn', 'https://ad.doubleclick.net'],
            'frame-src' => ['https://www.googletagmanager.com'],
        ],
        'meta' => [
            'script-src' => ['https://connect.facebook.net'],
            'img-src' => ['https://www.facebook.com'],
            'connect-src' => ['https://www.facebook.com', 'https://connect.facebook.net'],
            'frame-src' => ['https://www.facebook.com'],
            'form-action' => ['https://www.facebook.com'],
        ],
        'tiktok' => [
            'script-src' => ['https://analytics.tiktok.com'],
            'img-src' => ['https://analytics.tiktok.com'],
            'connect-src' => ['https://analytics.tiktok.com', 'https://analytics-ipv6.tiktokw.us'],
        ],
        'tawk' => [
            'script-src' => ['https://embed.tawk.to'],
            'style-src' => ['https://embed.tawk.to'],
            'font-src' => ['https://embed.tawk.to'],
            'media-src' => ['https://embed.tawk.to'],
            'img-src' => ['https://*.tawk.to'],
            'connect-src' => ['https://*.tawk.to', 'wss://*.tawk.to'],
            'frame-src' => ['https://*.tawk.to'],
        ],
        'zalo_oa' => [
            'script-src' => ['https://sp.zalo.me/plugins/sdk.js'],
            'frame-src' => ['https://page.widget.zalo.me'],
        ],
    ];

    /**
     * The sources a storefront page that prints the tool adds to its policy, per directive; empty for
     * a tool the storefront does not print yet.
     *
     * @return array<'script-src'|'style-src'|'font-src'|'media-src'|'img-src'|'connect-src'|'frame-src'|'form-action', list<string>>
     */
    public static function cspSources(string $key): array
    {
        return self::CSP_SOURCES[$key] ?? [];
    }

    /**
     * Several tools' sources as one list, each source once per directive, in the order given.
     *
     * @param  array<string, list<string>>  ...$sets
     * @return array<string, list<string>>
     */
    public static function mergeSources(array ...$sets): array
    {
        $merged = [];
        foreach ($sets as $set) {
            foreach ($set as $directive => $sources) {
                $merged[$directive] = array_values(array_unique([...$merged[$directive] ?? [], ...$sources]));
            }
        }

        return $merged;
    }

    /** @return Provider|null */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    public static function exists(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    /** The longest id the table stores (site_integrations.public_id). */
    public const int ID_MAX = 2048;

    /**
     * Whether $value (already trimmed) is a well-formed id for the tool: valid UTF-8 with no control
     * character (C0, DEL or C1, as the table's CHECK refuses them), at most ID_MAX characters, and fitting the tool's pattern.
     */
    public static function accepts(string $key, #[\SensitiveParameter] string $value): bool
    {
        $tool = self::get($key);

        return $tool !== null && $value !== '' && mb_strlen($value) <= self::ID_MAX
            && preg_match('/\p{Cc}/u', $value) === 0 && preg_match($tool['pattern'], $value) === 1;
    }

    /**
     * The id inside a pasted snippet (a whole `<script>`, a meta tag, a URL in a sentence), or null
     * when $raw is already just the id or holds none the tool would recognise. The page puts the
     * result in the field and says it did.
     */
    public static function extractId(string $key, #[\SensitiveParameter] string $raw): ?string
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }

        $found = match ($key) {
            'meta' => self::firstMatch('/init[\'"]?\s*,\s*[\'"](\d{8,})[\'"]/i', $text, 1)
                ?? (preg_match('/\D/', $text) === 1 ? self::firstMatch('/\d{10,20}/', $text) : null),
            'ga4' => self::upper(self::firstMatch('/G-[A-Z0-9]{4,}/i', $text)),
            'gtm' => self::upper(self::firstMatch('/GTM-[A-Z0-9]{4,}/i', $text)),
            'gads' => self::upper(self::firstMatch('/AW-\d{6,}/i', $text)),
            'tiktok' => self::firstMatch('/ttq\.load\(\s*[\'"](C[A-Z0-9]{10,})[\'"]/', $text, 1)
                ?? self::firstMatch('/\bC[A-Z0-9]{10,}\b/', $text),
            'zalo', 'zalo_oa' => preg_match('/\D/', $text) === 1 ? self::firstMatch('/\d{6,}/', $text) : null,
            'tawk' => self::firstMatch('/(?<![a-f0-9])[a-f0-9]{24}\/[A-Za-z0-9]{1,32}(?![A-Za-z0-9_-])/i', $text),
            // the board's extractor: the first web address in a pasted sentence
            'webhook' => self::firstMatch('/https?:\/\/[^\s"\'<>]+/i', $text),
            default => null,
        };

        // only a snippet is rewritten: an id typed as-is (even in lower case) is the user's own
        return $found !== null && strcasecmp($found, $text) !== 0 ? $found : null;
    }

    /**
     * The name of another tool whose distinctive id $value looks like («Có vẻ đây là ID của …»), when
     * it does not fit $key's own pattern; null otherwise.
     */
    public static function foreignOwner(string $key, #[\SensitiveParameter] string $value): ?string
    {
        $text = trim($value);
        if ($text === '' || self::accepts($key, $text)) {
            return null;
        }

        $distinct = [
            'ga4' => 'Google Analytics 4',
            'gtm' => 'Google Tag Manager',
            'gads' => 'Google Ads',
            'tiktok' => 'TikTok',
        ];
        foreach ($distinct as $other => $name) {
            if ($other !== $key && self::accepts($other, $text)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The load strategies the page offers for the tool: a live chat always waits for the visitor's click
     * (ChatWidget), another heavy tool may wait for one, a consent-gated tag may wait for an idle moment,
     * anything else loads with the page (none offered).
     *
     * @return list<'facade'|'idle'|'now'>
     */
    public static function strategies(string $key): array
    {
        $tool = self::get($key);

        return match (true) {
            $tool === null => [],
            in_array($key, ChatWidget::TOOLS, true) => ['facade'],
            $tool['heavy'] => ['facade', 'idle', 'now'],
            self::deferrable($tool) => ['idle', 'now'],
            default => [],
        };
    }

    /** @return 'facade'|'idle'|'now'|null the strategy a newly switched-on tool starts with */
    public static function recommendedStrategy(string $key): ?string
    {
        return self::strategies($key)[0] ?? null;
    }

    /** Whether the page lets the tool run only for visits that came from a campaign. */
    public static function scopable(string $key): bool
    {
        $tool = self::get($key);

        return $tool !== null && self::deferrable($tool) && $tool['consent'] === 'marketing' && ! $tool['server'];
    }

    /** @return 'all'|'campaign'|null the scope a newly switched-on tool starts with */
    public static function recommendedScope(string $key): ?string
    {
        if (! self::scopable($key)) {
            return null;
        }

        return (self::get($key)['intl'] ?? false) ? 'campaign' : 'all';
    }

    /** @param Provider $tool */
    private static function deferrable(array $tool): bool
    {
        return ! $tool['heavy'] && in_array($tool['consent'], ['analytics', 'marketing'], true);
    }

    private static function firstMatch(string $pattern, #[\SensitiveParameter] string $text, int $group = 0): ?string
    {
        return preg_match($pattern, $text, $match) === 1 ? $match[$group] : null;
    }

    private static function upper(?string $value): ?string
    {
        return $value === null ? null : strtoupper($value);
    }
}
