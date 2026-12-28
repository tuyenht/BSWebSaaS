<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Storefront\Markdown\PageFormat;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Theme\Theming\StorefrontSettings;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * A website's extra embed code (Cài đặt › Bảo mật & Nâng cao, «Mã nhúng thêm»): code its owner
 * pasted from a provider, printed raw in four places of every content page. Stored in site_settings
 * group `storefront`, key `embed_code`:
 *
 *   {"on": bool, "code": {"head": "…", "body_top": "…", "body_end": "…", "foot": "…"},
 *    "acknowledged_at": "<UTC ISO 8601>"|null, "acknowledged_by": <user id>|null}
 *
 * The code runs only where it cannot reach a signed-in session (ThirdPartyCode, the rule the
 * website's tracking tags share): no request that carries a session, no preview, no request with no
 * resolved website host, and no page the layout does not print it on (the 404, the website's state
 * pages, maintenance). Nor does a page read out as Markdown carry it (PageFormat): the code is no
 * content, and unclosed tags in it could make the parser build a page many times its size.
 * Switched off, the code is kept but never printed: the way back when a pasted code breaks the
 * website. Nor is it printed where the website's plan lacks `tracking.integrations` (the free
 * trial: SiteIntegrations::FEATURE_INTEGRATIONS, the tracking tools' key), which reads in the same
 * settings query; it is kept as it was saved.
 *
 * Read through the storefront's one settings read (StorefrontSettings): a page pays no query for it.
 * Registered scoped: take() remembers that this response printed code, which is what loosens the
 * page's Content-Security-Policy (StorefrontCsp::withEmbedCode(), AddSecurityHeaders). A response
 * that printed none keeps the strict policy.
 */
final class SiteEmbedCode
{
    public const string GROUP = 'storefront';

    public const string KEY = 'embed_code';

    /** The four places, in page order: in <head>, right after <body>, after the main content, last before </body>. */
    public const array SLOTS = ['head', 'body_top', 'body_end', 'foot'];

    /**
     * Longest code kept per place, in bytes. Real snippets (Tag Manager, a pixel, a chat widget) are
     * 1–5 KB; four full boxes, escaped twice in the admin's Livewire request, stay under its 1 MB
     * payload limit.
     */
    public const int MAX_BYTES = 32768;

    private bool $printed = false;

    /** @var array<string, string>|null the code of each place for this response, once decided */
    private ?array $forPage = null;

    public function __construct(private readonly StorefrontSettings $settings) {}

    /**
     * The stored value in its one shape: unknown keys dropped, each place a string (over-long code
     * from an older write is dropped, never cut: half a script breaks the page).
     *
     * @return array{on: bool, code: array{head: string, body_top: string, body_end: string, foot: string}, acknowledged_at: CarbonImmutable|null, acknowledged_by: int|null}
     */
    public static function shape(mixed $stored): array
    {
        $stored = is_array($stored) ? $stored : [];
        $given = is_array($stored['code'] ?? null) ? $stored['code'] : [];

        $code = ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => ''];
        foreach (self::SLOTS as $slot) {
            $text = $given[$slot] ?? null;
            if (is_string($text) && trim($text) !== '' && strlen($text) <= self::MAX_BYTES) {
                $code[$slot] = $text;
            }
        }

        $at = null;
        if (is_string($stored['acknowledged_at'] ?? null) && $stored['acknowledged_at'] !== '') {
            try {
                $at = CarbonImmutable::parse($stored['acknowledged_at'])->utc();
            } catch (Throwable) {
                $at = null;
            }
        }
        $by = $stored['acknowledged_by'] ?? null;

        return [
            'on' => ($stored['on'] ?? false) === true,
            'code' => $code,
            'acknowledged_at' => $at,
            'acknowledged_by' => is_int($by) ? $by : null,
        ];
    }

    /** @param array<string, string> $code */
    public static function hasCode(array $code): bool
    {
        foreach (self::SLOTS as $slot) {
            if (trim($code[$slot] ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The code of one place for this response, or '' — and, when there is some, remember that this
     * response carries code (its CSP is loosened). The layout calls it where the place is.
     */
    public function take(string $slot): string
    {
        $code = ($this->forPage ??= $this->decide())[$slot] ?? '';
        if ($code !== '') {
            $this->printed = true;
        }

        return $code;
    }

    /** Whether this response printed any embed code. */
    public function printed(): bool
    {
        return $this->printed;
    }

    /**
     * The code of each place for this response: none unless this is a website's public page, for a
     * visitor with no session, outside a preview, with the switch on, on a plan with tracking code.
     *
     * @return array<string, string>
     */
    private function decide(): array
    {
        if (! ThirdPartyCode::mayRun(request()) || PageFormat::of(request()) !== null) {
            return [];
        }

        $shape = self::shape($this->settings->get(self::GROUP, self::KEY));
        if (! $shape['on']) {
            return [];
        }
        // the plan's answer rode the settings read: no query of its own
        $allowed = app(Entitlement::class)->valueFrom($this->settings->plan(SiteIntegrations::FEATURE_INTEGRATIONS), SiteIntegrations::FEATURE_INTEGRATIONS);

        return $allowed === true ? $shape['code'] : [];
    }
}
