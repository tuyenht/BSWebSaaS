<?php

declare(strict_types=1);

use App\Modules\Storefront\Markdown\AiToolReads;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\SiteLocale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
    $this->freezeSecond(); // the time a page may be kept runs down by the second
    aiReadsSite();
    $person = aiReadsGet($path, AI_READS_PERSON);
    $tool = aiReadsGet($path, AI_READS_GPT);

    foreach (['Cache-Control', 'Content-Type', 'ETag', 'Link', 'Vary'] as $header) {
        expect($tool->headers->get($header))->toBe($person->headers->get($header));
    }
    expect($tool->headers->get('Cache-Control'))->toContain('s-maxage')->and($tool->getContent())->toBe($person->getContent());
})->with(['/bao-gia', '/bao-gia?format=markdown', '/llms.txt']);

it('counts the search page as a page, and the index of another language', function (): void {
    $siteId = aiReadsSite();
    app(Tenancy::class)->enter($siteId, fn () => SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]));
    Cache::flush();

    aiReadsGet('/tim-kiem?q=mau', AI_READS_GPT)->assertOk();
    aiReadsGet('/en/llms.txt', AI_READS_GPT)->assertOk();

    expect($this->reads->byBot($this->reads->month()))->toEqualCanonicalizing(['GPTBot' => ['page' => 1, 'index' => 1]]);
});

it('sends the page when the store of the counts is down, and says so in the log', function (): void {
    aiReadsSite();
    Log::spy();
    Redis::shouldReceive('connection')->with('counts')->once()->andThrow(new RedisException('went away'));

    aiReadsGet('/bao-gia?format=markdown', AI_READS_GPT)->assertOk()->assertSee('# Báo giá', false);

    Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message): bool => str_contains($message, 'not counted: went away'));
});

it('counts after the website’s transaction, over a connection that is soon given up', function (): void {
    aiReadsSite();
    $open = DB::transactionLevel();
    $levels = [];
    Redis::shouldReceive('connection')->with('counts')->once()->andReturnUsing(static function () use (&$levels): never {
        $levels[] = DB::transactionLevel();
        throw new RedisException('went away');
    });

    aiReadsGet('/bao-gia', AI_READS_GPT)->assertOk();

    expect($levels)->toBe([$open])
        ->and(config('database.redis.counts.timeout'))->toBeGreaterThan(0)->toBeLessThanOrEqual(0.5)
        ->and(config('database.redis.counts.read_timeout'))->toBeGreaterThan(0)->toBeLessThanOrEqual(0.5)
        ->and(config('database.redis.counts.max_retries'))->toBe(0)
        ->and(array_diff_key(config('database.redis.counts'), ['timeout' => 1, 'read_timeout' => 1, 'max_retries' => 1]))
        ->toBe(array_intersect_key(config('database.redis.default'), array_flip(['url', 'host', 'username', 'password', 'port', 'database'])));
});

it('names a website by the address it is served at, one that has none by its number', function (): void {
    $siteId = aiReadsSite();
    Domain::query()->where('site_id', $siteId)->update(['is_primary' => false]);
    Domain::query()->create(['site_id' => $siteId, 'hostname' => 'xuongmau.example', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now(), 'ssl_status' => 'active']);
    $this->reads->add($siteId, 'GPTBot', AiToolReads::INDEX);

    Artisan::call('ai-reads:report', ['--months' => 1]);
    expect(Artisan::output())->toContain('1 website had')->toMatch('/\|\s*xuongmau\.example\s*\|/')->not->toContain('mau.platform.test');

    $this->reads->add(987654321, 'GPTBot', AiToolReads::INDEX);
    Artisan::call('ai-reads:report', ['--months' => 1]);
    expect(Artisan::output())->toContain('2 websites had', 'no. 987654321');
});

it('goes back whole months, also from the 31st', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-03-31 05:00', 'UTC'));

    expect(array_map($this->reads->month(...), [0, 1, 2]))->toBe(['202703', '202702', '202701']);
});

it('prints the months with the most read first', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 18:30', 'UTC')); // already January in Vietnam
    config(['monitoring.timezone' => 'Asia/Ho_Chi_Minh']);
    $most = aiReadsSite();
    $less = aiReadsSite('khac.platform.test', 'Xưởng Khác');
    $this->reads->add($less, 'GPTBot', AiToolReads::PAGE);
    $this->reads->add($less, 'ClaudeBot', AiToolReads::INDEX);
    $this->reads->add($most, 'ClaudeBot', 'markdown');
    $this->reads->add($most, 'ClaudeBot', 'markdown');

    Artisan::call('ai-reads:report', ['--months' => 2, '--sites' => 1]);
    $out = Artisan::output();

    expect($out)->toContain('01/2027, every website:', '12/2026: nothing counted.', '2 websites had')
        ->and($out)->toMatch('/ClaudeBot\s*\|\s*0\s*\|\s*2\s*\|\s*0\s*\|\s*1\s*\|\s*\R.*GPTBot\s*\|\s*1\s*\|/')
        ->and($out)->toMatch('/\|\s*mau\.platform\.test\s*\|\s*2\s*\|\s*0\s*\|\s*0\s*\|/')
        ->and($out)->not->toContain('khac.platform.test');
    Redis::del('ai_reads:202701', 'ai_reads:202701:sites');
});
