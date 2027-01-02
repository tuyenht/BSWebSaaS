<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome;

/**
 * The strict Content-Security-Policy of a storefront page. The security headers middleware sends it
 * on every storefront response; the admin's product preview sends it on the storefront page it
 * draws inside the admin (the admin plane itself carries no CSP).
 *
 * Origin inventory:
 *   default-src 'self'             – same-origin baseline for everything
 *   img-src      media planes      – the configured media hosts (media.cloudflare.base,
 *                                    media.imgproxy.base) — config, never a hardcoded brand
 *                data:             – inline SVG data URIs and favicons
 *   media-src    media planes      – the same media hosts as img-src: the hero's background
 *                                    video plays its file from the library (no data:, no wildcard)
 *   style-src    'unsafe-inline'   – Blade renders a <style>:root{} token block;
 *                                    no external stylesheet dependencies
 *   script-src   'self' + CF       – /build/* Vite assets + the Cloudflare Turnstile
 *                                    api.js (lead-form anti-spam, §23/R20)
 *                sha256 hashes     – the three inline scripts: the text-size boot
 *                                    (StorefrontChrome::TEXT_SIZE_BOOT), the consent bar's
 *                                    (CONSENT_BAR_BOOT) and the one of a header that shows once
 *                                    the visitor scrolls (LATE_HEADER_BOOT), no 'unsafe-inline'
 *                CF insights       – static.cloudflareinsights.com/beacon.min.js, the
 *                                    load-speed beacon the edge adds (cookieless)
 *   connect-src  'self' + CF       – where that beacon reports (cloudflareinsights.com)
 *   frame-src    google.com + CF   – Google Maps embed on /lien-he + the Turnstile
 *                                    challenge iframe (challenges.cloudflare.com)
 *                video players     – www.youtube-nocookie.com + player.vimeo.com, the
 *                                    frames the click-to-load video façade builds only
 *                                    when the visitor presses play (nothing loads before)
 *   font-src     'self'            – self-hosted web fonts
 *   base-uri     'self'            – prevent base-tag injection attacks
 *   form-action  'self'            – constrain POST submission targets
 *
 * header($extra) adds the sources of the website's tracking tags (Storefront\Tracking\GoogleTag
 * and AdPixels): the hosts each tag loads from and reports to, and Google's fixed init script's sha256 hash — never a nonce,
 * since the edge keeps one page for every visitor and answers 304 by ETag. While a new tag's list is
 * proved, it is sent as Content-Security-Policy-Report-Only (reporting()) beside a looser enforced one.
 * A website with a live chat (ChatWidget) gets that provider's own hosts the same way, never looser.
 *
 * withEmbedCode() is the one loosening, for a response that printed the website's extra embed code
 * (Storefront\Support\SiteEmbedCode: its owner switched it on, the visitor has no session). Pasted
 * snippets are inline scripts that load scripts, pixels, beacons, sockets and frames from their
 * provider's https host, so those directives open to any https source (wss: for a chat widget's
 * socket) and scripts gain 'unsafe-inline' — in place of the boot scripts' hashes, since a browser
 * ignores 'unsafe-inline' wherever a hash is listed. Styles, fonts and media (a chat widget's sound)
 * open to https too: a widget brings its own, and once any https script may run, a narrower list
 * protects nothing. Still closed: 'unsafe-eval' (so a Tag Manager "Custom JavaScript" variable
 * does not run), plain http, form posts and <base> to other hosts.
 */
final class StorefrontCsp
{
    /**
     * The strict policy; $extra adds sources to some directives (the website's tracking tags: their
     * hosts and their fixed init script's hash), each source once, after the ones already there.
     * With no $extra the policy is today's, byte for byte.
     *
     * @param  array<string, list<string>>  $extra  directive name → sources to add
     */
    public static function header(array $extra = []): string
    {
        $media = self::mediaOrigins();

        $directives = [
            'default-src' => ["'self'"],
            'img-src' => ["'self'", ...$media, 'data:'],
            'media-src' => ["'self'", ...$media],
            'style-src' => ["'self'", "'unsafe-inline'"],
            'script-src' => ["'self'", StorefrontChrome::textSizeBootHash(), StorefrontChrome::consentBarBootHash(), 'https://challenges.cloudflare.com', 'https://static.cloudflareinsights.com', StorefrontChrome::lateHeaderBootHash()],
            'connect-src' => ["'self'", 'https://cloudflareinsights.com'],
            'frame-src' => ['https://www.google.com', 'https://challenges.cloudflare.com', 'https://www.youtube-nocookie.com', 'https://player.vimeo.com'],
            'font-src' => ["'self'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
        ];
        foreach ($extra as $directive => $sources) {
            if (isset($directives[$directive])) {
                $directives[$directive] = array_values(array_unique([...$directives[$directive], ...$sources]));
            }
        }

        $lines = [];
        foreach ($directives as $directive => $sources) {
            $lines[] = $directive.' '.implode(' ', $sources);
        }

        return implode('; ', $lines);
    }

    /** $policy with the address a browser sends its violation reports to (for the Report-Only header). */
    public static function reporting(string $policy, string $uri): string
    {
        return $policy.'; report-uri '.$uri;
    }

    /** The policy of a response that carries the website's extra embed code (see the class). */
    public static function withEmbedCode(): string
    {
        $media = implode(' ', self::mediaOrigins());

        return implode('; ', [
            "default-src 'self'",
            trim("img-src 'self' ".$media.' data: https:'),
            trim("media-src 'self' ".$media.' https:'),
            "style-src 'self' 'unsafe-inline' https:",
            "script-src 'self' 'unsafe-inline' https:",
            "connect-src 'self' https: wss:",
            'frame-src https:',
            "font-src 'self' https: data:",
            "base-uri 'self'",
            "form-action 'self'",
        ]);
    }

    /**
     * The origins (scheme://host[:port]) the configured media planes serve images from.
     *
     * @return list<string>
     */
    private static function mediaOrigins(): array
    {
        $origins = [];

        foreach ([config('media.cloudflare.base'), config('media.imgproxy.base')] as $base) {
            $parts = is_string($base) ? parse_url($base) : false;

            if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                $origins[] = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
            }
        }

        return array_values(array_unique($origins));
    }
}
