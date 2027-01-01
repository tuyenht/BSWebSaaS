<?php

use App\Modules\Storefront\Http\Controllers\RecordCspReport;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\LastPlaceTaken;

/*
 * POST /_csp-report: where a browser reports what the page's Report-Only policy would have blocked.
 * Public like /_click — no session, no cookie, no CSRF token — rate-limited per address and website and
 * per address across websites, body capped (read no further than the cap), log lines capped per
 * website, each report one compact log line with no query string or path of a blocked address.
 */

beforeEach(function (): void {
    seedTenancy();
    RateLimiter::clear('csp-report:1:127.0.0.1');
    RateLimiter::clear('csp-report:2:127.0.0.1');
});

function cspPost(object $test, string $body, string $type = 'application/csp-report', string $host = 'a.test', string $ip = '127.0.0.1'): TestResponse
{
    return $test->call('POST', 'http://'.$host.RecordCspReport::PATH, [], [], [], ['CONTENT_TYPE' => $type, 'CONTENT_LENGTH' => (string) strlen($body), 'REMOTE_ADDR' => $ip], $body);
}

function cspOne(): string
{
    return json_encode(['csp-report' => ['effective-directive' => 'img-src', 'blocked-uri' => 'https://x.example', 'document-uri' => 'https://a.test/']], JSON_THROW_ON_ERROR);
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

it('counts an oversized body against the limit before refusing it', function (): void {
    $big = json_encode(['csp-report' => ['effective-directive' => 'img-src', 'document-uri' => 'https://a.test/'.str_repeat('a', RecordCspReport::MAX_BODY)]], JSON_THROW_ON_ERROR);

    for ($i = 0; $i < RecordCspReport::MAX_ATTEMPTS; $i++) {
        cspPost($this, $big)->assertStatus(413);
    }
    cspPost($this, cspOne())->assertStatus(429);
});

it('limits each address across every website, whatever website it names', function (): void {
    // what this address already sent to other websites this minute, one short of its limit
    for ($i = 1; $i < RecordCspReport::MAX_ATTEMPTS_PER_ADDRESS; $i++) {
        RateLimiter::hit('csp-report-ip:203.0.113.9', 60);
    }

    cspPost($this, cspOne(), ip: '203.0.113.9')->assertNoContent();
    // its count on website B is still zero, yet it is past its limit across websites
    cspPost($this, cspOne(), host: 'b.test', ip: '203.0.113.9')->assertStatus(429);
    cspPost($this, cspOne(), host: 'b.test', ip: '203.0.113.10')->assertNoContent();
});

it('logs at most its ceiling of lines a minute for one website, from any number of addresses', function (): void {
    Log::spy();
    $five = json_encode(array_fill(0, 5, ['type' => 'csp-violation', 'body' => ['documentURL' => 'https://a.test/', 'blockedURL' => 'https://x.example/a', 'effectiveDirective' => 'img-src', 'disposition' => 'report']]), JSON_THROW_ON_ERROR);

    $requests = intdiv(RecordCspReport::MAX_LINES_PER_SITE, 5) + 3;
    for ($i = 0; $i < $requests; $i++) {
        cspPost($this, $five, 'application/reports+json', ip: '198.51.100.'.($i + 1))->assertNoContent();
    }
    // another website keeps its own ceiling
    cspPost($this, cspOne(), host: 'b.test', ip: '198.51.100.200')->assertNoContent();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => $c['site_id'] === 1)->times(RecordCspReport::MAX_LINES_PER_SITE);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => $c['site_id'] === 2)->once();
});

it('logs no line when another report at the same moment took the last one of the minute', function (): void {
    Log::spy();
    LastPlaceTaken::on('csp-report-lines:1', RecordCspReport::MAX_LINES_PER_SITE, 60);

    cspPost($this, cspOne())->assertNoContent();

    Log::shouldNotHaveReceived('warning');
});

// The report-uri shape browsers send to this address. (A body typed as JSON is read whole by the
// framework when it builds the request, before any route — every JSON POST is; only a limit in front
// of PHP can cap that.)
it('reads a body sent without a length no further than the cap', function (): void {
    Log::spy();
    CspCountingBody::$size = 1024 * 1024;
    CspCountingBody::$read = 0;
    stream_wrapper_register('csp-counting', CspCountingBody::class);
    $stream = fopen('csp-counting://body', 'r');
    try {
        // no Content-Length: a chunked request
        $this->call('POST', 'http://a.test'.RecordCspReport::PATH, [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $stream)->assertStatus(413);
    } finally {
        stream_wrapper_unregister('csp-counting');
    }

    // every read of the body counted, a rewind included: the cap and PHP's own read buffer, never the megabyte
    expect(CspCountingBody::$read)->toBeGreaterThan(RecordCspReport::MAX_BODY)->toBeLessThanOrEqual(4 * RecordCspReport::MAX_BODY);
    Log::shouldNotHaveReceived('warning');
});

it('needs no session or CSRF token and starts no session', function (): void {
    $response = cspPost($this, '{"csp-report":{"effective-directive":"img-src","blocked-uri":"https://x.example","document-uri":"https://a.test/"}}');

    $response->assertNoContent();
    expect(collect($response->headers->getCookies())->map->getName()->all())->not->toContain((string) config('session.cookie'));
});

/** A request body of $size spaces that counts every byte read from it, across rewinds. */
final class CspCountingBody
{
    public static int $size = 0;

    public static int $read = 0;

    /** @var resource|null */
    public $context;

    private int $at = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $n = max(0, min($count, self::$size - $this->at));
        $this->at += $n;
        self::$read += $n;

        return str_repeat(' ', $n);
    }

    public function stream_eof(): bool
    {
        return $this->at >= self::$size;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        if ($whence !== SEEK_SET) {
            return false;
        }
        $this->at = $offset;

        return true;
    }

    public function stream_tell(): int
    {
        return $this->at;
    }

    /** @return array<int|string, int> */
    public function stream_stat(): array
    {
        return [];
    }
}
