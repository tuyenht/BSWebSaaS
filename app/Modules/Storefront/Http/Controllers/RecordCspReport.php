<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * A browser's report that a page's Content-Security-Policy-Report-Only policy (PageCsp: the exact
 * hosts of the website's tracking tags, while they are proved) would have blocked something. Both
 * shapes browsers send are read: `application/csp-report` ({"csp-report": {…}}, report-uri) and
 * `application/reports+json` ([{"type": "csp-violation", "body": {…}}], the Reporting API).
 *
 * Public like /_view and /_click: no session, no cookie, no CSRF token; the website is the host's.
 * Each report becomes one compact log line — the website, the directive, the blocked origin (never
 * its path or query) and the page's path (never its query) — and nothing is stored: a page address
 * or a blocked address can carry a visitor's data in its query.
 *
 * Limits, in this order: an address past its limit across every website (MAX_ATTEMPTS_PER_ADDRESS)
 * or on this website (MAX_ATTEMPTS) answers 429; otherwise the report counts against both before its
 * size is looked at, so an oversized body is not a free try. A body over MAX_BODY answers 413 — by
 * its Content-Length, and by reading at most MAX_BODY + 1 bytes, so a body sent without a length
 * (chunked) is never read past the cap here. (A body typed as JSON — the Reporting API shape — is read
 * whole by the framework as it builds the request, before any route, as for every JSON POST; only a
 * limit in front of PHP caps that. The report-uri policy browsers send here is application/csp-report.)
 * A website logs at most MAX_LINES_PER_SITE lines a minute, whoever sends them; past that its
 * reports are dropped with 204, like anything unreadable.
 */
final readonly class RecordCspReport
{
    /** Where browsers send the reports (the report-uri of the Report-Only policy). */
    public const string PATH = '/_csp-report';

    /** Reports one address may send to one website in DECAY_SECONDS. */
    public const int MAX_ATTEMPTS = 20;

    /** Reports one address may send across every website in DECAY_SECONDS (one host header per website is free to pick). */
    public const int MAX_ATTEMPTS_PER_ADDRESS = 60;

    /** Log lines one website may write in DECAY_SECONDS, from every address together. */
    public const int MAX_LINES_PER_SITE = 120;

    private const int DECAY_SECONDS = 60;

    /** Longest body read: one violation is under 1 KB; a Reporting API batch holds a few. */
    public const int MAX_BODY = 8192;

    /** A directive name a policy can hold (a *-src, *-src-elem or *-src-attr, or one of the others). */
    private const string DIRECTIVE = '/\A(?:[a-z]+-)?src(?:-elem|-attr)?\z|\A[a-z]+-src(?:-elem|-attr)?\z|\A(?:base-uri|form-action|frame-ancestors|sandbox|trusted-types|require-trusted-types-for)\z/';

    /** Violations logged from one body. */
    private const int MAX_ENTRIES = 5;

    /** The current site arrives per call, never through the constructor: it is request-scoped (Octane). */
    public function __invoke(Request $request, CurrentSite $site): Response
    {
        $address = $request->ip() ?? 'unknown';
        $throttles = [
            'csp-report-ip:'.$address => self::MAX_ATTEMPTS_PER_ADDRESS,
            'csp-report:'.$site->id().':'.$address => self::MAX_ATTEMPTS,
        ];
        foreach ($throttles as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return response()->noContent(Response::HTTP_TOO_MANY_REQUESTS);
            }
        }
        foreach (array_keys($throttles) as $key) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
        }

        $body = (int) $request->headers->get('Content-Length', '0') > self::MAX_BODY ? null : $this->read($request);
        if ($body === null) {
            return response()->noContent(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $lines = 'csp-report-lines:'.$site->id();
        foreach (array_slice($this->violations($body), 0, self::MAX_ENTRIES) as $violation) {
            if (RateLimiter::tooManyAttempts($lines, self::MAX_LINES_PER_SITE)) {
                break;
            }
            RateLimiter::hit($lines, self::DECAY_SECONDS);
            Log::warning('csp-report', ['site_id' => $site->id(), ...$violation]);
        }

        return response()->noContent();
    }

    /** The body, read from its stream no further than one byte past MAX_BODY; null when it is longer. */
    private function read(Request $request): ?string
    {
        $body = stream_get_contents($request->getContent(true), self::MAX_BODY + 1);
        if ($body === false) {
            return '';
        }

        return strlen($body) <= self::MAX_BODY ? $body : null;
    }

    /**
     * The violations in $body, each reduced to what may be logged.
     *
     * @return list<array{directive: string, blocked: string, path: string, disposition: string}>
     */
    private function violations(string $body): array
    {
        $json = json_decode($body, true, 8);
        if (! is_array($json)) {
            return [];
        }

        $found = [];
        if (is_array($json['csp-report'] ?? null)) {
            $r = $json['csp-report'];
            $found[] = $this->reduce($r['effective-directive'] ?? $r['violated-directive'] ?? null, $r['blocked-uri'] ?? null, $r['document-uri'] ?? null, $r['disposition'] ?? null);
        } elseif (array_is_list($json)) {
            foreach ($json as $report) {
                if (is_array($report) && ($report['type'] ?? null) === 'csp-violation' && is_array($report['body'] ?? null)) {
                    $b = $report['body'];
                    $found[] = $this->reduce($b['effectiveDirective'] ?? null, $b['blockedURL'] ?? null, $b['documentURL'] ?? null, $b['disposition'] ?? null);
                }
            }
        }

        return array_values(array_filter($found));
    }

    /** @return array{directive: string, blocked: string, path: string, disposition: string}|null */
    private function reduce(mixed $directive, mixed $blocked, mixed $document, mixed $disposition): ?array
    {
        // an older browser's violated-directive carries its sources after the name
        $directive = is_string($directive) ? strtolower(explode(' ', trim($directive))[0]) : '';
        if (preg_match(self::DIRECTIVE, $directive) !== 1) {
            return null;
        }

        return [
            'directive' => $directive,
            'blocked' => $this->origin($blocked),
            'path' => $this->path($document),
            'disposition' => in_array($disposition, ['report', 'enforce'], true) ? $disposition : '',
        ];
    }

    /** A blocked address as its origin only, or a keyword (inline, eval, data…); '' when neither. */
    private function origin(mixed $uri): string
    {
        if (! is_string($uri)) {
            return '';
        }
        $parts = parse_url($uri);
        if (is_array($parts) && isset($parts['scheme'], $parts['host']) && preg_match('/\A[a-z0-9.-]{1,253}\z/i', $parts['host']) === 1
            && in_array(strtolower($parts['scheme']), ['http', 'https', 'ws', 'wss'], true)) {
            return strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
        }
        $keyword = strtolower(rtrim($uri, ':'));

        return preg_match('/\A[a-z-]{1,20}\z/', $keyword) === 1 ? $keyword : '';
    }

    /** A page address as its path only (no query, no fragment), at most 200 characters. */
    private function path(mixed $uri): string
    {
        $path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;

        return is_string($path) ? mb_substr(preg_replace('/[^\x21-\x7E]/', '', $path) ?? '', 0, 200) : '';
    }
}
