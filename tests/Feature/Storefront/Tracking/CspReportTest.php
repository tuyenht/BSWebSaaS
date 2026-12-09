<?php

use App\Modules\Storefront\Http\Controllers\RecordCspReport;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/*
 * POST /_csp-report: where a browser reports what the page's Report-Only policy would have blocked.
 * Public like /_click — no session, no cookie, no CSRF token — rate-limited per address and website,
 * body capped, each report one compact log line with no query string or path of a blocked address.
 */

beforeEach(function (): void {
    seedTenancy();
    RateLimiter::clear('csp-report:1:127.0.0.1');
    RateLimiter::clear('csp-report:2:127.0.0.1');
});

function cspPost(object $test, string $body, string $type = 'application/csp-report', string $host = 'a.test'): TestResponse
{
    return $test->call('POST', 'http://'.$host.RecordCspReport::PATH, [], [], [], ['CONTENT_TYPE' => $type, 'CONTENT_LENGTH' => (string) strlen($body)], $body);
}

it('logs a report-uri report as one compact line, with no query string and no path of the blocked address', function (): void {
    Log::spy();

    $body = json_encode(['csp-report' => [
        'document-uri' => 'https://a.test/lien-he?email=khach@example.com',
        'blocked-uri' => 'https://www.google.de/pagead/1p-user-list/123?random=1&email=khach@example.com',
        'effective-directive' => 'img-src',
        'violated-directive' => 'img-src',
        'disposition' => 'report',
        'original-policy' => "default-src 'self'",
    ]], JSON_THROW_ON_ERROR);

    $response = cspPost($this, $body)->assertNoContent();

    expect($response->headers->getCookies())->toBe([]);
    Log::shouldHaveReceived('warning')->once()->with('csp-report', ['site_id' => 1, 'directive' => 'img-src', 'blocked' => 'https://www.google.de', 'path' => '/lien-he', 'disposition' => 'report']);
});

it('reads the Reporting API shape, keeps a keyword source, and drops what it cannot read', function (): void {
    Log::spy();

    $body = json_encode([
        ['type' => 'csp-violation', 'url' => 'https://a.test/', 'body' => ['documentURL' => 'https://a.test/tin-tuc', 'blockedURL' => 'inline', 'effectiveDirective' => 'script-src-elem', 'disposition' => 'report']],
        ['type' => 'deprecation', 'body' => ['id' => 'x']],
        ['type' => 'csp-violation', 'body' => ['effectiveDirective' => 'not a directive!']],
    ], JSON_THROW_ON_ERROR);

    cspPost($this, $body, 'application/reports+json', 'b.test')->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->with('csp-report', ['site_id' => 2, 'directive' => 'script-src-elem', 'blocked' => 'inline', 'path' => '/tin-tuc', 'disposition' => 'report']);
});

it('answers 204 to a body it cannot read, and logs nothing', function (): void {
    Log::spy();

    cspPost($this, 'không phải JSON')->assertNoContent();
    cspPost($this, '{"csp-report": "x"}')->assertNoContent();

    Log::shouldNotHaveReceived('warning');
});

it('refuses a body over the cap without reading it', function (): void {
    Log::spy();

    $body = json_encode(['csp-report' => ['effective-directive' => 'img-src', 'blocked-uri' => 'https://x.example', 'document-uri' => 'https://a.test/'.str_repeat('a', RecordCspReport::MAX_BODY)]], JSON_THROW_ON_ERROR);

    cspPost($this, $body)->assertStatus(413);

    Log::shouldNotHaveReceived('warning');
});

it('limits each address on each website, and another website keeps its own count', function (): void {
    $body = json_encode(['csp-report' => ['effective-directive' => 'img-src', 'blocked-uri' => 'https://x.example', 'document-uri' => 'https://a.test/']], JSON_THROW_ON_ERROR);

    for ($i = 0; $i < RecordCspReport::MAX_ATTEMPTS; $i++) {
        cspPost($this, $body)->assertNoContent();
    }
    cspPost($this, $body)->assertStatus(429);
    cspPost($this, $body, host: 'b.test')->assertNoContent();
});

it('needs no session or CSRF token and starts no session', function (): void {
    $response = cspPost($this, '{"csp-report":{"effective-directive":"img-src","blocked-uri":"https://x.example","document-uri":"https://a.test/"}}');

    $response->assertNoContent();
    expect(collect($response->headers->getCookies())->map->getName()->all())->not->toContain((string) config('session.cookie'));
});
