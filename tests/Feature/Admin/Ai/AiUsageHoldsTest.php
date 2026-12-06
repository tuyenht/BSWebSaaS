<?php

use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Entries\EntryAiTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiHold;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The translate gateway on the pooled ledger (migration 2108_01_01_000200, coordinator comment
 * 7460623777 on PR #1263): a running part's words are held as one row of ai_usage_holds that expires,
 * committed at once on its own connection; the part is charged through ai_usage_settle() once its
 * version is written. The quota is the customer's, shared by its websites (seedTenancy: tenant 1 owns
 * sites 1 and 2), for the calendar month of Asia/Ho_Chi_Minh. The AI is faked, never called.
 */

beforeEach(function (): void {
    seedTenancy();
    resetAiLedger();
    Cache::flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily restart identity');
});

/** Every text comes back as "EN: <text>". */
function auhFake(?Closure $during = null): void
{
    TextTranslationAgent::fake(function (string $prompt) use ($during): array {
        if ($during !== null) {
            $during();
        }

        return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
    });
}

/** A page of the current site with an English language switched on; its Vietnamese version's words. */
function auhPage(): Entry
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu công ty', 'slug' => 'gt-'.Str::lower(Str::random(6)), 'status' => 'draft', 'body' => ['blocks' => []]]);

    return $page->fresh() ?? $page;
}

function auhWords(): int
{
    return AiWordQuota::words(['Giới thiệu công ty']);
}

/** The customer's used words, the live holds and the rows, as the database has them committed. */
function auhLedger(): array
{
    $admin = DB::connection('pgsql_admin');

    return [
        'used' => (int) $admin->table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used'),
        'holds' => (int) $admin->table('ai_usage_holds')->count(),
        'events' => (int) $admin->table('ai_usage_events')->count(),
    ];
}

/** Translate a fresh page of $site with a monthly limit of $limit words; the run's result. */
function auhRun(int $site, int $limit): array
{
    return app(Tenancy::class)->enter($site, function () use ($limit): array {
        SiteFeature::query()->updateOrCreate(['feature_key' => AiWordQuota::FEATURE], ['value' => $limit]);

        return app(EntryAiTranslation::class)->run(auhPage(), 'vi', 'en');
    });
}

/** A hold of $site committed as another worker's, expiring in $seconds (negative: already expired). */
function auhHold(int $site, int $units, int $seconds = 300): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('ai_usage_holds')->insert([
        'ulid' => $ulid, 'site_id' => $site, 'period' => app(AiQuotaBook::class)->period(),
        'book' => 'words', 'units' => $units, 'expires_at' => now()->addSeconds($seconds),
        'created_at' => now()->addSeconds(min(0, $seconds) - 1),
    ]);

    return $ulid;
}

it('binds the Shared book to the pooled ledger, month by calendar month in Asia/Ho_Chi_Minh', function (): void {
    expect(app(AiUsageBook::class))->toBeInstanceOf(AiQuotaBook::class)
        ->and(app(AiUsageBook::class)->period())->toBe(now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString())
        ->and(AiGateway::holdSeconds(AiTask::Translate))->toBe(25 + 15 + 120);
});

it('pools the limit across two websites of one customer: the second never passes what the first used', function (): void {
    auhFake();
    $words = auhWords();

    expect(auhRun(1, $words * 2 - 1)['ok'])->toBeTrue()
        ->and(auhLedger())->toMatchArray(['used' => $words, 'holds' => 0, 'events' => 1]);

    // site 2 is the same customer: only $words - 1 are left of the shared month
    $second = auhRun(2, $words * 2 - 1);
    expect($second['ok'])->toBeFalse()
        ->and($second['message'])->toBe(__('entries.ai.err_quota', ['words' => number_format($words, 0, ',', '.'), 'left' => number_format($words - 1, 0, ',', '.')]))
        ->and(auhLedger())->toMatchArray(['used' => $words, 'holds' => 0, 'events' => 1]);
    TextTranslationAgent::assertPromptedTimes(1);
});

it('refuses a part whose words another website of the customer holds right now, then lets it run once the hold goes', function (): void {
    auhFake();
    $words = auhWords();
    $other = auhHold(2, $words + 1);

    $refused = auhRun(1, $words * 2);
    expect($refused['ok'])->toBeFalse()
        ->and($refused['message'])->toBe(__('entries.ai.err_held'));
    TextTranslationAgent::assertNeverPrompted();

    DB::connection('pgsql_admin')->table('ai_usage_holds')->where('ulid', $other)->delete();
    expect(auhRun(1, $words * 2)['ok'])->toBeTrue()
        ->and(auhLedger())->toMatchArray(['used' => $words, 'holds' => 0]);
});

it('frees the words of an expired hold without any sweep', function (): void {
    auhFake();
    $words = auhWords();
    // a part that ran out of time a minute ago holds all of the month: it no longer counts
    auhHold(2, $words * 2, -60);

    expect(auhRun(1, $words * 2)['ok'])->toBeTrue()
        ->and(auhLedger()['used'])->toBe($words)
        ->and(app(Tenancy::class)->enter(1, fn (): array => app(AiUsageBook::class)->pool('words', app(AiUsageBook::class)->period())))
        ->toBe(['used' => $words, 'held' => 0]);
});

it('never lets a dead worker keep the words: its hold stops counting once it expires', function (): void {
    auhFake();
    $words = auhWords();
    $ai = app(AiGateway::class);

    // a worker took a slot and held the whole month, then died: no settle, no release, and its
    // cache locks lapse with their own expiry
    app(Tenancy::class)->enter(2, function () use ($ai, $words): void {
        $slot = $ai->acquire(AiTask::Translate, 2);
        expect($ai->reserve($slot, $words * 2, $words * 2))->toBeTrue();
    });
    Cache::flush();
    expect(auhLedger()['holds'])->toBe(1);

    // the hold still counts while it lives
    expect(auhRun(1, $words * 2)['message'])->toBe(__('entries.ai.err_held'));
    TextTranslationAgent::assertNeverPrompted();

    // its time passes (the database clock decides: the row is moved into the past)
    DB::connection('pgsql_admin')->table('ai_usage_holds')->update(['created_at' => now()->subHours(3), 'expires_at' => now()->subSecond()]);
    expect(auhRun(1, $words * 2)['ok'])->toBeTrue()
        ->and(auhLedger()['used'])->toBe($words);
});

it('settles an attempt once, and refuses to charge through a hold that ran out, writing nothing', function (): void {
    $book = app(AiUsageBook::class);
    $period = $book->period();
    $hold = new AiHold((string) Str::ulid(), AiTask::Translate, 30, 100, $period, 300);
    $attempt = (string) Str::ulid();

    app(Tenancy::class)->enter(1, fn () => expect($book->hold($hold))->toBe(70));
    $first = app(Tenancy::class)->enter(1, fn (): ?int => $book->settle($hold, $attempt, 'ok', 25));
    $again = app(Tenancy::class)->enter(1, fn (): ?int => $book->settle($hold, $attempt, 'ok', 25));
    expect([$first, $again])->toBe([25, 25])
        ->and(auhLedger())->toMatchArray(['used' => 25, 'holds' => 0, 'events' => 1]);

    // a hold with less than a minute to live cannot be charged: its request might commit after it
    // stopped counting
    $late = new AiHold((string) Str::ulid(), AiTask::Translate, 10, 100, $period, 300);
    app(Tenancy::class)->enter(1, fn () => $book->hold($late));
    DB::connection('pgsql_admin')->table('ai_usage_holds')->where('ulid', $late->ulid)->update(['expires_at' => now()->addSeconds(30)]);
    expect(app(Tenancy::class)->enter(1, fn (): ?int => $book->settle($late, (string) Str::ulid(), 'ok', 10)))->toBeNull()
        ->and(auhLedger())->toMatchArray(['used' => 25, 'holds' => 1, 'events' => 1]);

    // a call that charges nothing is recorded and lets its hold go
    expect(app(Tenancy::class)->enter(1, fn (): ?int => $book->settle($late, (string) Str::ulid(), 'failed', 0, 'no_answer')))->toBe(25)
        ->and(auhLedger())->toMatchArray(['used' => 25, 'holds' => 0, 'events' => 2]);
});

it('loses no hold and charges once when the cache store loses everything while the AI works', function (): void {
    $words = auhWords();
    $other = null;
    // the cache store restarts during the call; another worker of the customer's other website then
    // asks for the same last words
    auhFake(function () use (&$other, $words): void {
        Cache::flush();
        $admin = DB::connection('pgsql_admin');
        $admin->beginTransaction();
        try {
            $admin->select('select set_config(?, ?, true)', ['app.current_site_id', '2']);
            $other = $admin->scalar('select public.ai_usage_hold(?, ?::date, ?, ?::bigint, ?::bigint, ?::integer)', [
                (string) Str::ulid(), app(AiQuotaBook::class)->period(), 'words', $words, $words * 2 - 1, 300,
            ]);
        } finally {
            $admin->commit();
        }
    });

    $first = auhRun(1, $words * 2 - 1);
    expect($first['ok'])->toBeTrue()
        // the running part's hold was in the database, not in the cache: the other was refused
        ->and($other)->toBeNull()
        ->and(auhLedger())->toMatchArray(['used' => $words, 'holds' => 0, 'events' => 1]);
});

it('keeps a website\'s holds to itself (RLS FORCE, fail closed) and lets the app write them only through the functions', function (): void {
    auhHold(1, 5);
    auhHold(2, 7);
    $state = function (int $site, Closure $run): ?string {
        try {
            app(Tenancy::class)->enter($site, $run);
        } catch (QueryException $e) {
            return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
        }

        return null;
    };
    $rls = (array) DB::connection('pgsql_admin')->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'ai_usage_holds'");

    expect($rls)->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true])
        ->and(app(Tenancy::class)->enter(1, fn (): array => DB::table('ai_usage_holds')->pluck('units')->all()))->toBe([5])
        ->and(app(Tenancy::class)->enter(2, fn (): array => DB::table('ai_usage_holds')->pluck('units')->all()))->toBe([7])
        // with no website chosen, none is visible
        ->and(DB::transaction(fn (): int => DB::table('ai_usage_holds')->count()))->toBe(0)
        ->and($state(1, fn () => DB::table('ai_usage_holds')->update(['units' => 1])))->toBe('42501')
        ->and($state(1, fn () => DB::table('ai_usage_holds')->delete()))->toBe('42501')
        ->and($state(1, fn () => DB::insert("insert into ai_usage_holds (ulid, site_id, period, book, units, expires_at) values ('01ARZ3NDEKTSV4RRFFQ69G5FAV', 1, date_trunc('month', now())::date, 'words', 1, now() + interval '1 hour')")))->toBe('42501')
        // the aggregate holds that never expire are closed to the app
        ->and($state(1, fn () => DB::scalar("select public.ai_usage_hold(date_trunc('month', now())::date, 'words', 1::bigint, 10::bigint)")))->toBe('42501')
        // a hold is released only by its own website
        ->and(app(Tenancy::class)->enter(2, fn (): int => (int) DB::scalar('select public.ai_usage_release(?)', [
            (string) DB::connection('pgsql_admin')->table('ai_usage_holds')->where('site_id', 1)->value('ulid'),
        ])))->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(2);
});
