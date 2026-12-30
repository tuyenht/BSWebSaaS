<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Storefront\Http\Controllers\RecordCspReport;
use App\Modules\Storefront\Legal\LegalDocumentFrame;
use App\Modules\Storefront\Tracking\AdPixels;
use App\Modules\Storefront\Tracking\ChatWidget;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Theme\Chrome\StorefrontCsp;

/**
 * The Content-Security-Policy headers of one storefront response, decided once from what the page
 * printed. The security headers middleware sends them; ConditionalGet folds them into the page's
 * ETag, so a change of policy alone (a tool's host list, a setting) never leaves the edge or a
 * browser holding the old policy on a 304.
 *
 *  - The page printed the website's extra embed code: StorefrontCsp::withEmbedCode(), as it is — a
 *    hash would make the browser ignore its 'unsafe-inline' — and no Report-Only policy.
 *  - It printed Google tags (GoogleTag) or the ids of Meta Pixel or TikTok Pixel (AdPixels), either or
 *    both: while their list of hosts is proved (the default), the exact policy (every printed tool's
 *    hosts and, with a Google tag, its init script's hash) goes as
 *    Content-Security-Policy-Report-Only, reporting to REPORT_PATH, and the enforced one allows the
 *    scripts of the tools that may load now but lets images, connections and frames, where a printed
 *    tool uses them, reach any https host, so a host the list missed breaks nothing while it is
 *    reported (form posts open only to the listed hosts: Meta's). Once
 *    storefront.tracking_csp.enforce_exact ends that round, the enforced policy is the exact list of
 *    the tools that may load now, and no Report-Only policy is sent. A tool held back until a consent
 *    update (Google Ads) is named only in the Report-Only policy where the website never asks for consent;
 *    the pixels are not printed there at all.
 *  - It printed the website's «Chat» button (ChatWidget): the provider's own hosts, exactly as listed, join
 *    whichever of these policies the page sends; alone, they join the strict one and nothing opens wider.
 *  - It printed the frame of an official document's PDF (LegalDocumentFrame): the website itself and the one
 *    storage host its address leads to join frame-src, the same way.
 *  - Anything else, and any answer that is not the page as drawn (200, or its 304): the strict policy.
 */
final readonly class PageCsp
{
    public const string HEADER = 'Content-Security-Policy';

    public const string REPORT_ONLY_HEADER = 'Content-Security-Policy-Report-Only';

    /** Where a browser sends the Report-Only policy's violations (RecordCspReport). */
    public const string REPORT_PATH = RecordCspReport::PATH;

    public function __construct(private SiteEmbedCode $embed, private GoogleTag $google, private AdPixels $pixels, private ChatWidget $chat, private LegalDocumentFrame $frame) {}

    /**
     * @return array<string, string> header name → value, for a response with $status
     */
    public function headers(int $status): array
    {
        $drawn = in_array($status, [200, 304], true);

        if ($drawn && $this->embed->printed()) {
            return [self::HEADER => StorefrontCsp::withEmbedCode()];
        }
        $own = $drawn ? TrackingProviders::mergeSources($this->chat->sources(), $this->frame->sources()) : [];
        if ($drawn && ($this->google->printed() || $this->pixels->printed())) {
            $pixels = $this->pixels->sources();
            $allowed = TrackingProviders::mergeSources($this->google->sources(enforced: true), $pixels);
            if (config('storefront.tracking_csp.enforce_exact') === true) {
                return [self::HEADER => StorefrontCsp::header(TrackingProviders::mergeSources($allowed, $own))];
            }
            $proved = TrackingProviders::mergeSources($this->google->sources(), $pixels);
            $open = [
                'script-src' => $allowed['script-src'] ?? [],
                ...array_intersect_key(['img-src' => ['https:'], 'connect-src' => ['https:'], 'frame-src' => ['https:']], $proved),
                'form-action' => $allowed['form-action'] ?? [],
            ];

            return [
                self::HEADER => StorefrontCsp::header(TrackingProviders::mergeSources($open, $own)),
                self::REPORT_ONLY_HEADER => StorefrontCsp::reporting(StorefrontCsp::header(TrackingProviders::mergeSources($proved, $own)), self::REPORT_PATH),
            ];
        }

        return [self::HEADER => StorefrontCsp::header($own)];
    }

    /** The headers as one string, for the page's ETag. */
    public function fingerprint(int $status): string
    {
        $text = '';
        foreach ($this->headers($status) as $name => $value) {
            $text .= $name.': '.$value."\n";
        }

        return $text;
    }
}
