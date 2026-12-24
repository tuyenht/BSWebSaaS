<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Entries\EntryAiTranslation;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Livewire\Livewire;

/*
 * What a translate part costs and what it charges, on the pooled ledger:
 *  - every provider call of a part (the first, a retry, the repair call) is recorded with its tokens
 *    and its cost at the model's list price, whatever the part charged;
 *  - the customer is charged only the words of the texts that came back translated, and a part that
 *    came back with under half the words it held counts toward the pause (decision of 07/12);
 *  - the Basic plan's 60,000 words a month (owner, 08/12) is the limit a part is held against;
 *  - a website never takes every slot of the platform; an operator can lift a pause (`ai:unpause`).
 * The AI is faked (laravel/ai), never called.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // tenant 1: sites 1 and 2
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    config([
        'ai.providers.anthropic.key' => 'test-placeholder-not-a-key',
        'bs-ai.translate.model' => 'claude-haiku-4-5',
        'bs-ai.translate.concurrent' => 2,
        'bs-ai.translate.platform' => 3,
    ]);
});

afterEach(function (): void {
    resetAiLedger();
});

/** The texts one part of atcPage() sends, in order: title, excerpt, then the body's heading and text. */
const ATC_TEXTS = ['Gia công Phay-Tiện CNC', 'Từ chi tiết mẫu đến sản xuất loạt', 'Liên hệ ngay', 'Báo giá trong ngày'];

/** A faked provider answer with the tokens it used. */
function atcAnswer(array $translations, int $input, int $output): StructuredTextResponse
{
    $structured = ['translations' => $translations];

    return new StructuredTextResponse($structured, (string) json_encode($structured), new TextUsage($input, $output), new Meta('anthropic', 'claude-haiku-4-5'));
}

function atcMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'atc-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']));

    return $user->fresh() ?? $user;
}

function atcPage(User $by): Entry
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => ATC_TEXTS[0], 'slug' => 'phay-tien-'.Str::lower(Str::random(6)), 'status' => 'draft',
        'excerpt' => ATC_TEXTS[1],
        'body' => ['blocks' => [['id' => 'blk-one-01', 'type' => 'cta', 'props' => ['heading' => ATC_TEXTS[2], 'text' => ATC_TEXTS[3]]]]]]);

    return $page->fresh() ?? $page;
}

/** One part (into English) of $page, through the editor: what it answered. */
function atcPart(User $member, Entry $page): array
{
    $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])->call('aiTranslatePart', 'en');

    return $c->effects['returns'][0] ?? [];
}

function atcUsed(): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used');
}

/** @return list<array<string, mixed>> */
function atcEvents(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')
        ->get(['status', 'error_code', 'units_charged', 'input_tokens', 'output_tokens', 'cost_micro_usd'])
        ->map(fn (object $row): array => (array) $row)->all();
}

/** Haiku 4.5's list price: 1 USD in, 5 USD out per million tokens, rounded up to a micro-USD. */
function atcCost(int $input, int $output): int
{
    return intdiv($input * 1_000_000 + $output * 5_000_000 + 999_999, 1_000_000);
}

it('adds every provider call of a job to its meter: the wrong-shape first call, the retry and the repair call', function (): void {
    config(['bs-ai.translate.repair' => true, 'bs-ai.translate.timeout' => 20, 'bs-ai.translate.budget' => 25]);
    $calls = 0;
    TextTranslationAgent::fake(function () use (&$calls): StructuredTextResponse {
        $calls++;

        return match ($calls) {
            // one string for three texts: no answer, but billed
            1 => atcAnswer(['Our machining'], 100, 10),
            // a source-language leftover in the second text: a Block issue, so one repair call
            2 => atcAnswer(['Our machining', 'We cung cấp các dịch vụ của today', 'Contact'], 200, 20),
            default => atcAnswer(['We machine precisely today'], 50, 5),
        };
    });
    $meter = new AiUsageMeter;

    $out = (new AnthropicTextTranslator)->translate(['Gia công', 'Chúng tôi gia công chính xác hôm nay', 'Liên hệ'], 'vi', 'en', null, $meter);

    expect($out)->toBe(['Our machining', 'We machine precisely today', 'Contact'])
        ->and($calls)->toBe(3)
        ->and($meter->calls())->toBe(3)
        ->and($meter->inputTokens())->toBe(350)
        ->and($meter->outputTokens())->toBe(35);
});

it('records the tokens and cost of every call of a part, the repair call included, and charges only the words sent', function (): void {
    config(['bs-ai.translate.repair' => true, 'bs-ai.translate.timeout' => 20, 'bs-ai.translate.budget' => 25]);
    $prompts = [];
    TextTranslationAgent::fake(function (string $prompt) use (&$prompts): StructuredTextResponse {
        $prompts[] = json_decode($prompt, true);

        return count($prompts) === 1
            ? atcAnswer(['CNC milling and turning', 'From prototype chi tiết mẫu đến sản xuất loạt', 'Contact us now', 'Same-day quote'], 900, 120)
            : atcAnswer(['From prototype to series production'], 300, 40);
    });
    $member = atcMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        expect(atcPart($member, atcPage($member))['ok'])->toBeTrue();
    });

    expect($prompts)->toHaveCount(2)
        ->and($prompts[1])->toBe([ATC_TEXTS[1]])
        // the repair call never changes the words charged: the words sent, once
        ->and(atcUsed())->toBe(AiWordQuota::words(ATC_TEXTS))
        ->and(atcEvents())->toBe([[
            'status' => 'ok', 'error_code' => null, 'units_charged' => AiWordQuota::words(ATC_TEXTS),
            'input_tokens' => 1200, 'output_tokens' => 160, 'cost_micro_usd' => atcCost(1200, 160),
        ]]);
    $day = (array) DB::connection('pgsql_admin')->table('ai_usage_daily')->sole();
    expect($day)->toMatchArray(['input_tokens' => 1200, 'output_tokens' => 160, 'cost_micro_usd' => atcCost(1200, 160)]);
});

it('records the tokens and cost of a retry, and of a part that got no answer at all, with nothing charged', function (): void {
    $calls = 0;
    TextTranslationAgent::fake(function (string $prompt) use (&$calls): StructuredTextResponse {
        $calls++;

        // a wrong-shape answer first; the retry answers every text
        return $calls === 1
            ? atcAnswer(['only one'], 100, 10)
            : atcAnswer(array_map(fn (string $t): string => 'EN '.$calls.' '.$t, json_decode($prompt, true)), 300, 40);
    });
    $member = atcMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        expect(atcPart($member, atcPage($member))['ok'])->toBeTrue();
    });
    expect(atcEvents()[0])->toMatchArray(['status' => 'ok', 'input_tokens' => 400, 'output_tokens' => 50, 'cost_micro_usd' => atcCost(400, 50)])
        ->and(atcUsed())->toBe(AiWordQuota::words(ATC_TEXTS));

    // both calls in the wrong shape: nothing written, nothing charged, both calls' cost recorded
    resetAiLedger();
    TextTranslationAgent::fake(fn (): StructuredTextResponse => atcAnswer(['only one'], 70, 7));
    app(Tenancy::class)->enter(1, function () use ($member): void {
        expect(atcPart($member, atcPage($member))['ok'])->toBeFalse();
    });
    expect(atcEvents())->toBe([[
        'status' => 'failed', 'error_code' => 'no_answer', 'units_charged' => 0,
        'input_tokens' => 140, 'output_tokens' => 14, 'cost_micro_usd' => atcCost(140, 14),
    ]])->and(atcUsed())->toBe(0);
});

it('writes a part that came back with under half its words, charges only those, and counts it toward the pause once it commits', function (): void {
    // only the title comes back translated
    TextTranslationAgent::fake(fn (): StructuredTextResponse => atcAnswer(['CNC milling and turning', '', '', ''], 500, 30));
    $returned = AiWordQuota::words([ATC_TEXTS[0]]);
    expect($returned * 100)->toBeLessThan(AiWordQuota::words(ATC_TEXTS) * EntryAiTranslation::PARTIAL_MIN_PERCENT);
    $member = atcMember();

    app(Tenancy::class)->enter(1, function () use ($member, $returned): void {
        $page = atcPage($member);
        $answer = atcPart($member, $page);
        expect($answer['ok'])->toBeTrue()
            ->and($answer['words'])->toBe($returned)
            ->and(EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'en')->value('title'))->toBe('CNC milling and turning')
            // counted when the request commits, not before
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(0);
    });

    expect(RateLimiter::attempts('ai-translate-fail:1'))->toBe(1)
        ->and(atcUsed())->toBe($returned)
        ->and(atcEvents()[0])->toMatchArray(['status' => 'ok', 'units_charged' => $returned, 'cost_micro_usd' => atcCost(500, 30)]);
});

it('does not count a part toward the pause when half or more of its words came back', function (): void {
    // the title and the description come back: more than half the words
    TextTranslationAgent::fake(fn (): StructuredTextResponse => atcAnswer(['CNC milling and turning', 'From prototype to series production', '', ''], 500, 40));
    $returned = AiWordQuota::words([ATC_TEXTS[0], ATC_TEXTS[1]]);
    expect($returned * 100)->toBeGreaterThanOrEqual(AiWordQuota::words(ATC_TEXTS) * EntryAiTranslation::PARTIAL_MIN_PERCENT);
    $member = atcMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        expect(atcPart($member, atcPage($member))['ok'])->toBeTrue();
    });

    expect(RateLimiter::attempts('ai-translate-fail:1'))->toBe(0)
        ->and(atcUsed())->toBe($returned);
});

it('pauses a website after five such parts in an hour, and an operator can lift the pause', function (): void {
    TextTranslationAgent::fake(fn (): StructuredTextResponse => atcAnswer(['CNC milling and turning', '', '', ''], 10, 1));
    $member = atcMember();

    for ($i = 0; $i < 5; $i++) {
        app(Tenancy::class)->enter(1, function () use ($member): void {
            expect(atcPart($member, atcPage($member))['ok'])->toBeTrue();
        });
    }
    $used = atcUsed();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $answer = atcPart($member, atcPage($member));
        expect($answer['ok'])->toBeFalse()
            ->and($answer['message'])->toBe(__('entries.ai.err_paused', ['minutes' => 60]));
    });
    TextTranslationAgent::assertPrompted(fn (): bool => true);
    expect(atcUsed())->toBe($used)
        ->and(app(AiGateway::class)->pausedFor(AiTask::Translate, 2))->toBe(0); // the other website is not paused

    // the operator lifts it, with a reason: the website calls again, the change is audited
    $this->artisan('ai:unpause', ['host' => 'a.test'])->assertFailed();
    expect(app(AiGateway::class)->pausedFor(AiTask::Translate, 1))->toBeGreaterThan(0);
    $this->artisan('ai:unpause', ['host' => 'a.test', '--reason' => 'Nhà cung cấp đã chạy lại'])->assertSuccessful();
    expect(app(AiGateway::class)->pausedFor(AiTask::Translate, 1))->toBe(0)
        ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(0);
    $audit = app(Tenancy::class)->enter(1, fn () => AuditLog::query()->where('action', 'provisioning.site.ai_unpaused')->sole());
    expect($audit->site_id)->toBe(1)
        ->and($audit->meta['reason'] ?? null)->toBe('Nhà cung cấp đã chạy lại')
        ->and($audit->meta['was_paused_seconds'] ?? 0)->toBeGreaterThan(0);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        expect(atcPart($member, atcPage($member))['ok'])->toBeTrue();
    });
});

it('holds a part against the Basic plan\'s 60,000 words a month, pooled for the customer', function (): void {
    TextTranslationAgent::fake(fn (string $prompt): StructuredTextResponse => atcAnswer(array_map(fn (string $t): string => 'EN '.$t, json_decode($prompt, true)), 10, 1));
    aiWordsPlan(60_000);
    $words = AiWordQuota::words(ATC_TEXTS);
    $period = now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString();
    $used = fn (int $n) => DB::connection('pgsql_admin')->table('ai_usage_monthly')->updateOrInsert(['tenant_id' => 1, 'period' => $period], ['words_used' => $n]);
    $member = atcMember();

    // one word short: refused before the call, nothing charged
    $used(60_000 - $words + 1);
    app(Tenancy::class)->enter(1, function () use ($member, $words): void {
        expect(app(AiWordQuota::class)->state()['limit'])->toBe(60_000);
        $answer = atcPart($member, atcPage($member));
        expect($answer['ok'])->toBeFalse()
            ->and($answer['message'])->toBe(__('entries.ai.err_quota_month', ['words' => (string) $words, 'left' => (string) ($words - 1)]));
    });
    TextTranslationAgent::assertNeverPrompted();
    expect(atcUsed())->toBe(60_000 - $words + 1);

    // exactly the words left, from the customer's other website: the month reaches 60,000 and no further
    $used(60_000 - $words);
    $siteTwo = User::factory()->create();
    app(Tenancy::class)->enter(2, fn () => grantRole($siteTwo, 'atc-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']));
    app(Tenancy::class)->enter(2, function () use ($siteTwo): void {
        $answer = atcPart($siteTwo, atcPage($siteTwo));
        expect($answer['ok'])->toBeTrue()
            ->and($answer['left'])->toBe(0);
    });
    expect(atcUsed())->toBe(60_000);
});

it('never lets one website take every slot of the platform', function (): void {
    config(['bs-ai.translate.concurrent' => 2, 'bs-ai.translate.platform' => 2]);
    expect(AiGateway::perSite(AiTask::Translate))->toBe(1)
        ->and(AiGateway::parts(AiTask::Translate))->toBe(1);

    $ai = app(AiGateway::class);
    $a = $ai->acquire(AiTask::Translate, 1);
    expect($a)->not->toBeNull()
        // the website's one slot is taken; the platform's second is left for another website
        ->and($ai->acquire(AiTask::Translate, 1))->toBeNull();
    $b = $ai->acquire(AiTask::Translate, 2);
    expect($b)->not->toBeNull();
    $a?->release();
    $b?->release();

    config(['bs-ai.translate.platform' => 3]);
    expect(AiGateway::perSite(AiTask::Translate))->toBe(2);
    config(['bs-ai.translate.platform' => 1]);
    expect(AiGateway::perSite(AiTask::Translate))->toBe(1);
});

it('prices tokens at the model\'s list price, rounded up, and 0 for a model without a price', function (): void {
    expect(AiGateway::costMicroUsd(AiTask::Translate, 1, 0))->toBe(1)
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 1_000_000))->toBe(6_000_000)
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 0, 0))->toBe(0)
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 3, 1))->toBe(atcCost(3, 1));

    config(['bs-ai.translate.model' => 'claude-sonnet-4-6']);
    expect(AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 1_000_000))->toBe(18_000_000);

    config(['bs-ai.translate.model' => 'a-model-without-a-price']);
    expect(AiGateway::costMicroUsd(AiTask::Translate, 1000, 1000))->toBe(0);
});

/** One answer of the Anthropic Messages API (faked over HTTP) with the cache buckets it reports. */
function atcHttpAnswer(array $translations, int $plain, int $output, int $cacheRead, int $cacheWrite): array
{
    return [
        'id' => 'msg_test',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-4-5',
        'content' => [['type' => 'text', 'text' => json_encode(['translations' => $translations], JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn',
        // Anthropic counts `input_tokens` without the cache buckets; laravel/ai adds them back
        'usage' => ['input_tokens' => $plain, 'output_tokens' => $output, 'cache_read_input_tokens' => $cacheRead, 'cache_creation_input_tokens' => $cacheWrite],
    ];
}

/** @return list<array<string, int>> each event's input, cache and cost columns, oldest first */
function atcCacheEvents(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')
        ->get(['units_charged', 'input_tokens', 'cache_read_tokens', 'cache_write_tokens', 'output_tokens', 'cost_micro_usd'])
        ->map(fn (object $row): array => array_map('intval', (array) $row))->all();
}

const ATC_EN = ['CNC milling and turning', 'From prototype to series production', 'Contact us now', 'Same-day quote'];

it('prices prompt-cache writes at 1.25× and reads at 0.1× the input price, the plain input and the output as before', function (): void {
    // Haiku 4.5: input 1, cache write 1.25, cache read 0.10, output 5 USD per million tokens
    expect(config('bs-ai.prices.claude-haiku-4-5'))->toBe(['input' => 1_000_000, 'output' => 5_000_000, 'cache_write' => 1_250_000, 'cache_read' => 100_000])
        // 2,100 input tokens of which 2,000 written to the cache: 100 × 1 + 2,000 × 1.25 + 20 × 5 = 2,700 micro-USD
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 2_100, 20, 0, 2_000))->toBe(2_700)
        // the same 2,000 read back from the cache: 100 × 1 + 2,000 × 0.1 + 20 × 5 = 400
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 2_100, 20, 2_000, 0))->toBe(400)
        // no cache: exactly the plain price, as before
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 2_100, 20, 0, 0))->toBe(atcCost(2_100, 20))
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 2_100, 20))->toBe(2_200)
        // a cache write is never priced below the plain input it would otherwise be
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 2_100, 20, 0, 2_000))->toBeGreaterThan(atcCost(2_100, 20))
        // rounded up once, on the sum: 1 cache-read token is 0.1 micro-USD → 1
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 1, 0, 1, 0))->toBe(1)
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 0, 0, 0, 0))->toBe(0)
        // a cache count past the total is priced in full (never less than it says), with no plain part
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 10, 0, 0, 2_000))->toBe(2_500);

    // every priced model: cache write = 1.25 × input and read = 0.1 × input, exactly
    foreach (config('bs-ai.prices') as $model => $price) {
        expect($price['cache_write'] * 4)->toBe($price['input'] * 5, $model)
            ->and($price['cache_read'] * 10)->toBe($price['input'], $model);
    }

    config(['bs-ai.translate.model' => 'claude-sonnet-4-6']);
    expect(AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 1_000_000, 400_000, 500_000))
        // 100,000 plain × 3 + 500,000 written × 3.75 + 400,000 read × 0.30 + 1,000,000 out × 15 USD per million
        ->toBe(300_000 + 1_875_000 + 120_000 + 15_000_000);

    // a model priced without cache prices: writes at 1.25 × input (rounded up), reads at the full input price
    config(['bs-ai.translate.model' => 'claude-no-cache-price', 'bs-ai.prices.claude-no-cache-price' => ['input' => 3, 'output' => 0]]);
    expect(AiGateway::costMicroUsd(AiTask::Translate, 3_000_000, 0, 1_000_000, 1_000_000))->toBe(intdiv(1_000_000 * 3 + 1_000_000 * 4 + 1_000_000 * 3 + 999_999, 1_000_000));
});

it('adds the prompt cache\'s read and written tokens of every call to the meter, apart from the total', function (): void {
    config(['bs-ai.translate.repair' => false, 'bs-ai.translate.timeout' => 20, 'bs-ai.translate.budget' => 25]);
    $calls = 0;
    TextTranslationAgent::fake(function () use (&$calls): StructuredTextResponse {
        $calls++;
        $structured = ['translations' => $calls === 1 ? ['only one'] : ['Our machining', 'Contact']];

        // the first call writes the cache, the retry reads it
        return new StructuredTextResponse($structured, (string) json_encode($structured), $calls === 1
            ? new TextUsage(2_100, 10, cacheReadInputTokens: null, cacheWriteInputTokens: 2_000)
            : new TextUsage(2_150, 12, cacheReadInputTokens: 2_000, cacheWriteInputTokens: 0), new Meta('anthropic', 'claude-haiku-4-5'));
    });
    $meter = new AiUsageMeter;

    expect((new AnthropicTextTranslator)->translate(['Gia công', 'Liên hệ'], 'vi', 'en', null, $meter))->toBe(['Our machining', 'Contact'])
        ->and($meter->calls())->toBe(2)
        ->and($meter->inputTokens())->toBe(4_250)
        ->and($meter->cacheWriteTokens())->toBe(2_000)
        ->and($meter->cacheReadTokens())->toBe(2_000)
        ->and($meter->outputTokens())->toBe(22);
});

it('records the prompt cache\'s tokens on the attempt and prices them, the words charged as with no cache', function (): void {
    config(['bs-ai.translate.provider' => 'anthropic', 'bs-ai.translate.repair' => false]);
    $member = atcMember();
    $words = AiWordQuota::words(ATC_TEXTS);
    Http::fake(['*' => Http::sequence()
        // no cache: the cost and the words as before this change
        ->push(atcHttpAnswer(ATC_EN, 2_100, 20, 0, 0))
        // the first call with the guide writes 2,000 tokens to the cache; the next reads them
        ->push(atcHttpAnswer(ATC_EN, 100, 20, 0, 2_000))
        ->push(atcHttpAnswer(ATC_EN, 100, 20, 2_000, 0))]);
    for ($i = 0; $i < 3; $i++) {
        app(Tenancy::class)->enter(1, function () use ($member): void {
            expect(atcPart($member, atcPage($member))['ok'])->toBeTrue();
        });
    }
    Http::assertSentCount(3);

    expect(atcCacheEvents())->toBe([
        ['units_charged' => $words, 'input_tokens' => 2_100, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0, 'output_tokens' => 20, 'cost_micro_usd' => atcCost(2_100, 20)],
        ['units_charged' => $words, 'input_tokens' => 2_100, 'cache_read_tokens' => 0, 'cache_write_tokens' => 2_000, 'output_tokens' => 20, 'cost_micro_usd' => 2_700],
        ['units_charged' => $words, 'input_tokens' => 2_100, 'cache_read_tokens' => 2_000, 'cache_write_tokens' => 0, 'output_tokens' => 20, 'cost_micro_usd' => 400],
    ])
        // the customer pays the words, the same three times whatever the cache did
        ->and(atcUsed())->toBe(3 * $words)
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', 1)->sum('cost_micro_usd'))->toBe(2_200 + 2_700 + 400);
    // the day's rollup keeps all the input tokens and the priced cost
    $day = (array) DB::connection('pgsql_admin')->table('ai_usage_daily')->sole();
    expect($day)->toMatchArray(['calls' => 3, 'input_tokens' => 6_300, 'output_tokens' => 60, 'cost_micro_usd' => 5_300, 'words_charged' => 3 * $words]);
});
