<?php

declare(strict_types=1);

use App\Modules\Storefront\Markdown\AiToolReads;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * How often AI tools read the public websites: per month, tool and kind of reading, nothing about a person, and the
 * page they get is the one everybody gets. `ai-reads:report` prints the numbers.
 */

const AI_READS_GPT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.1; +https://openai.com/gptbot';
const AI_READS_PERSON = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    Cache::flush();
    $this->reads = app(AiToolReads::class);
    foreach (range(0, 13) as $ago) {
        $month = 'ai_reads:'.$this->reads->month($ago);
        Redis::del($month, $month.':sites');
    }
});

function aiReadsSite(string $host = 'mau.platform.test', string $name = 'Xưởng Mẫu'): int
{
    $siteId = StorefrontCards::site($name, $host);
    app(Tenancy::class)->enter($siteId, fn () => StorefrontCards::page('/bao-gia', 'Báo giá', []));
    Cache::flush();

    return $siteId;
}

/** @param array<string, string> $headers */
function aiReadsGet(string $path, string $agent, array $headers = [], string $host = 'mau.platform.test'): TestResponse
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }

    return test()->get('http://'.$host.$path, ['User-Agent' => $agent, ...$headers]);
}

it('counts what a tool read by its kind, per tool and per website', function (): void {
    $first = aiReadsSite();
    $second = aiReadsSite('khac.platform.test', 'Xưởng Khác');

    aiReadsGet('/bao-gia', AI_READS_GPT)->assertOk();
    aiReadsGet('/bao-gia?format=markdown', AI_READS_GPT)->assertOk();
    aiReadsGet('/bao-gia?format=markdown', 'compatible; claude-user/1.0')->assertOk();
    aiReadsGet('/bao-gia?format=llms', AI_READS_GPT)->assertOk();
    aiReadsGet('/llms.txt', AI_READS_GPT)->assertOk();
    aiReadsGet('/llms.txt', AI_READS_GPT, host: 'khac.platform.test')->assertOk();

    $month = $this->reads->month();
    expect($this->reads->byBot($month))->toEqualCanonicalizing([
        'GPTBot' => ['page' => 1, 'markdown' => 1, 'llms' => 1, 'index' => 2],
        'Claude-User' => ['markdown' => 1],
    ])->and($this->reads->byWebsite($month))->toEqualCanonicalizing([
        // an ordinary page is in the sums only
        $first => ['markdown' => 2, 'llms' => 1, 'index' => 1],
        $second => ['index' => 1],
    ])->and(Redis::ttl('ai_reads:'.$month))->toBeGreaterThan(399 * 86400)->toBeLessThanOrEqual(400 * 86400)
        ->and(Redis::ttl('ai_reads:'.$month.':sites'))->toBeGreaterThan(119 * 86400)->toBeLessThanOrEqual(120 * 86400);

    // every name stored is a tool or a website, and a kind of ours
    foreach ([...array_keys(Redis::hgetall('ai_reads:'.$month)), ...array_keys(Redis::hgetall('ai_reads:'.$month.':sites'))] as $field) {
        expect((string) $field)->toMatch('/\A(GPTBot|Claude-User|\d+):(page|markdown|llms|index)\z/');
    }
});

it('counts no person, no refused address and no file that is not a page', function (string $path, string $agent, int $status): void {
    aiReadsSite();

    aiReadsGet($path, $agent)->assertStatus($status);

    expect($this->reads->byBot($this->reads->month()))->toBe([]);
})->with([
    'a person' => ['/bao-gia', AI_READS_PERSON, 200],
    'a person reading the Markdown' => ['/bao-gia?format=markdown', AI_READS_PERSON, 200],
    'no name at all' => ['/bao-gia', '', 200],
    'a page that is not there' => ['/khong-co', AI_READS_GPT, 404],
    'the short spelling, a redirect' => ['/bao-gia?format=md', AI_READS_GPT, 301],
    'robots.txt' => ['/robots.txt', AI_READS_GPT, 200],
    'the sitemap' => ['/sitemap.xml', AI_READS_GPT, 200],
]);

it('counts a tool whose own copy is still fresh, and a HEAD not', function (): void {
    aiReadsSite();
    $tag = (string) aiReadsGet('/bao-gia?format=markdown', AI_READS_GPT)->headers->get('ETag');

    aiReadsGet('/bao-gia?format=markdown', AI_READS_GPT, ['If-None-Match' => $tag])->assertStatus(304);
    test()->head('http://mau.platform.test/bao-gia', ['User-Agent' => AI_READS_GPT])->assertOk();

    expect($this->reads->byBot($this->reads->month()))->toBe(['GPTBot' => ['markdown' => 2]]);
});

it('gives a tool the page and the caching rules everybody gets', function (string $path): void {
    aiReadsSite();
    $person = aiReadsGet($path, AI_READS_PERSON);
    $tool = aiReadsGet($path, AI_READS_GPT);

    foreach (['Cache-Control', 'Content-Type', 'ETag', 'Link', 'Vary'] as $header) {
        expect($tool->headers->get($header))->toBe($person->headers->get($header));
    }
    expect($tool->headers->get('Cache-Control'))->toContain('s-maxage')->and($tool->getContent())->toBe($person->getContent());
})->with(['/bao-gia', '/bao-gia?format=markdown', '/llms.txt']);

it('sends the page when the store of the counts is down, and reports it', function (): void {
    aiReadsSite();
    Exceptions::fake();
    Redis::shouldReceive('connection')->andThrow(new RedisException('went away'));

    aiReadsGet('/bao-gia?format=markdown', AI_READS_GPT)->assertOk()->assertSee('# Báo giá', false);

    Exceptions::assertReported(RedisException::class);
});

it('prints the months with the most read first', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 18:30', 'UTC')); // already January in Vietnam
    config(['monitoring.timezone' => 'Asia/Ho_Chi_Minh']);
    $this->reads->add(7, 'GPTBot', AiToolReads::PAGE);
    $this->reads->add(7, 'ClaudeBot', AiToolReads::INDEX);
    $this->reads->add(9, 'ClaudeBot', 'markdown');
    $this->reads->add(9, 'ClaudeBot', 'markdown');

    Artisan::call('ai-reads:report', ['--months' => 2, '--sites' => 1]);
    $out = Artisan::output();

    expect($out)->toContain('01/2027, every website:', '12/2026: nothing counted.', '2 websites had')
        ->and($out)->toMatch('/ClaudeBot\s*\|\s*0\s*\|\s*2\s*\|\s*0\s*\|\s*1\s*\|\s*\R.*GPTBot\s*\|\s*1\s*\|/')
        ->and($out)->toMatch('/\|\s*9\s*\|\s*2\s*\|\s*0\s*\|\s*0\s*\|/')
        ->and($out)->not->toMatch('/\|\s*7\s*\|/');
    Redis::del('ai_reads:202701', 'ai_reads:202701:sites');
});
