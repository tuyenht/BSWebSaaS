<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Dịch sang N ngôn ngữ» as a run of PARTS (AI P0, docs/notes/ai-platform.md §2.3, board 07): the plan
 * of the whole run, then one part per language, several at once through Shared\Ai\AiGateway. A part
 * holds its words while it runs and is charged only once its version is written: a failed part leaves
 * the finished ones alone, a cancelled run (no further part sent) charges only what finished, and a
 * cache outage never charges twice. The AI is faked (laravel/ai), never called.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 / 2; the cascade empties site_features
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
});

/** Every text comes back as "<n>: <text>", n counting the calls; $fail names calls that throw. */
function aipFake(array $fail = []): void
{
    $call = 0;
    TextTranslationAgent::fake(function (string $prompt) use (&$call, $fail): array {
        $call++;
        if (in_array($call, $fail, true)) {
            throw new RuntimeException('provider down');
        }

        return ['translations' => array_map(fn (string $text): string => "T{$call}: {$text}", json_decode($prompt, true))];
    });
}

function aipMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'aip-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']));

    return $user->fresh() ?? $user;
}

function aipLanguages(string ...$codes): void
{
    foreach ($codes as $code) {
        SiteLocale::query()->updateOrCreate(['locale' => $code], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    }
    app(SiteLanguages::class)->forget();
}

function aipPage(User $by): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Gia công Phay-Tiện CNC', 'slug' => 'phay-tien-'.Str::lower(Str::random(6)), 'status' => 'draft',
        'excerpt' => 'Từ chi tiết mẫu đến sản xuất loạt',
        'body' => ['blocks' => [['id' => 'blk-one-01', 'type' => 'cta', 'props' => ['heading' => 'Liên hệ ngay', 'text' => 'Báo giá trong ngày']]]]]);

    return $page->fresh() ?? $page;
}

/** The words one part of aipPage() sends. */
function aipWords(): int
{
    return AiWordQuota::words(['Gia công Phay-Tiện CNC', 'Từ chi tiết mẫu đến sản xuất loạt', 'Liên hệ ngay', 'Báo giá trong ngày']);
}

function aipOpen(User $member, Entry $entry, string $locale = 'vi'): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => $locale]);
}

function aipReturned(Testable $c): mixed
{
    return $c->effects['returns'][0] ?? null;
}

function aipVersion(Entry $entry, string $locale): ?EntryTranslation
{
    return EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', $locale)->first();
}

/** The AI words of the customer of sites 1 and 2 (tenant 1), read in the test's own transaction. */
function aipUsed(): int
{
    return (int) DB::table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used');
}

/** A running part of $site holding $units, as another worker would have committed it. */
function aipHoldOf(int $site, int $units, int $seconds = 300): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('ai_usage_holds')->insert([
        'ulid' => $ulid, 'site_id' => $site, 'period' => now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString(),
        'book' => 'words', 'units' => $units, 'expires_at' => now()->addSeconds($seconds),
    ]);

    return $ulid;
}

it('plans the whole run — the empty languages, the words of one part, how many at once — charging nothing', function (): void {
    aipFake();
    config(['bs-ai.translate.concurrent' => 3, 'bs-ai.translate.platform' => 2]);
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja', 'zh');
        $page = aipPage($member);
        $page->translations()->create(['locale' => 'ja', 'title' => '会社概要', 'slug' => 'kaisha-'.Str::lower(Str::random(6)), 'status' => 'draft', 'body' => ['blocks' => []]]);

        $c = aipOpen($member, $page)->call('aiTranslatePlan', ['en', 'ja', 'zh']);
        // adapted: a website gets one slot fewer than the platform has, so another website is never
        // shut out — 3 a website, 2 on the platform: 1 at a time
        expect(aipReturned($c))->toBe(['ok' => true, 'tone' => 'ok', 'message' => '', 'codes' => ['en', 'zh'], 'words' => aipWords(), 'parts' => 1, 'version' => ''])
            ->and(aipUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('keeps the posts\' own privacy line and left-out sentence: what AI writes there is a draft', function (): void {
    TextTranslationAgent::fake(fn (string $prompt): array => ['translations' => array_map(fn (string $text): string => $text === 'Báo giá trong ngày' ? '' : 'EN: '.$text, json_decode($prompt, true))]);
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en');
        $page = aipPage($member);
        $c = aipOpen($member, $page);
        expect($c->get('aiBar')['privacy'])->toEndWith('Bản dịch có thể sai — kiểm tra trước khi đăng.')
            ->and($c->html())->not->toContain('áp dụng ngay trên website — đọc lại')
            ->and(aipReturned($c->call('aiTranslatePart', 'en'))['lines'])->toContain('1 đoạn chưa dịch được — vẫn là chữ bản Tiếng Việt.');
    });
});

it('refuses a run whose parts together need more words than the month has left, sending nothing', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja', 'zh');
        aiWordsPlan(aipWords() * 3 - 1); // the customer's plan (ai.words_monthly is customer-wide)
        $page = aipPage($member);

        $c = aipOpen($member, $page)->call('aiTranslatePlan', ['en', 'ja', 'zh']);
        expect(aipReturned($c)['ok'])->toBeFalse()
            ->and(aipReturned($c)['message'])->toBe(__('entries.ai.err_quota_month', ['words' => (string) (aipWords() * 3), 'left' => (string) (aipWords() * 3 - 1)]))
            ->and(aipReturned($c)['codes'])->toBe([]);

        // a language that is not one of the website's, the default one or an unsaved form: refused too
        expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePlan', ['en', 'vi']))['message'])->toBe(__('entries.ai.err_language'))
            ->and(aipReturned(aipOpen($member, $page)->call('aiTranslatePlan', ['fr']))['message'])->toBe(__('entries.ai.err_language'))
            ->and(aipReturned(aipOpen($member, $page)->set('title', 'Chưa lưu')->call('aiTranslatePlan', ['en']))['message'])->toBe(__('entries.ai.err_unsaved'));
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('runs the parts of a run side by side: a failed part leaves the finished ones, and only they are charged', function (): void {
    // the second call and its retry fail: that is the Japanese part
    aipFake([2, 3]);
    // adapted: a website gets one slot fewer than the platform, so two side by side need 3 on the platform
    config(['bs-ai.translate.timeout' => 1, 'bs-ai.translate.budget' => 5, 'bs-ai.translate.platform' => 3]);
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja', 'zh');
        $page = aipPage($member);
        $c = aipOpen($member, $page);
        $bar = $c->get('langBar');

        $en = aipReturned($c->call('aiTranslatePart', 'en'));
        $ja = aipReturned($c->call('aiTranslatePart', 'ja'));
        $zh = aipReturned($c->call('aiTranslatePart', 'zh'));

        expect($en['ok'])->toBeTrue()->and($en['words'])->toBe(aipWords())
            ->and($ja['ok'])->toBeFalse()->and($ja['message'])->toBe(__('entries.ai.err_failed'))->and($ja['words'])->toBe(0)
            ->and($zh['ok'])->toBeTrue()->and($zh['left'])->toBe($en['left'] - aipWords())
            ->and(aipVersion($page, 'en')->title)->toBe('T1: Gia công Phay-Tiện CNC')
            ->and(aipVersion($page, 'ja'))->toBeNull()
            ->and(aipVersion($page, 'zh')->title)->toBe('T4: Gia công Phay-Tiện CNC')
            ->and(aipUsed())->toBe(2 * aipWords())
            // a part changes nothing of the editor; reading the bar again shows what was written
            ->and($c->get('langBar'))->toBe($bar);

        $c->call('aiTranslateShow', 'en');
        expect(collect($c->get('langBar'))->firstWhere('code', 'en')['kind'])->not->toBe('empty')
            ->and(collect($c->get('langBar'))->firstWhere('code', 'ja')['kind'])->toBe('empty');
    });
});

it('charges only the finished parts of a cancelled run: the parts never sent cost nothing', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja', 'zh');
        $page = aipPage($member);
        $c = aipOpen($member, $page);
        expect(aipReturned($c->call('aiTranslatePlan', ['en', 'ja', 'zh']))['codes'])->toBe(['en', 'ja', 'zh']);

        // «Hủy» after the first part: the browser sends no further one
        expect(aipReturned($c->call('aiTranslatePart', 'en'))['ok'])->toBeTrue();

        expect(aipVersion($page, 'en'))->not->toBeNull()
            ->and(aipVersion($page, 'ja'))->toBeNull()
            ->and(aipVersion($page, 'zh'))->toBeNull()
            ->and(aipUsed())->toBe(aipWords())
            // adapted: no hold left behind (P0 checked the cache's hold keys)
            ->and((int) DB::table('ai_usage_holds')->count())->toBe(0);
        TextTranslationAgent::assertPromptedTimes(1);
    });

    // once the request commits, no word stays held (adapted: ledger rows, no longer cache values)
    expect(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
});

it('lets as many parts of one website run at once as it may, never more, and never on another website\'s slots', function (): void {
    aipFake();
    config(['bs-ai.translate.concurrent' => 2, 'bs-ai.translate.platform' => 3]);
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja', 'zh');
        $page = aipPage($member);
        // another website's parts fill its own slots: this website's are free
        $other = [Cache::lock('ai-translate:site:2:0', 60), Cache::lock('ai-translate:site:2:1', 60)];
        // one part of this website is running (its slot and a platform slot)
        $running = [Cache::lock('ai-translate:site:1:0', 60), Cache::lock('ai-translate:slot:0', 60)];
        foreach ([...$other, ...$running] as $lock) {
            expect($lock->get())->toBeTrue();
        }

        try {
            expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'en'))['ok'])->toBeTrue();

            // the finished part keeps its slot until its charge commits: with the running one, both of
            // this website's slots are taken, so the next part is refused as busy, calling nothing
            expect(Cache::lock('ai-translate:site:1:1', 60)->get())->toBeFalse();
            expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'ja'))['message'])->toBe(__('entries.ai.err_busy'));
        } finally {
            foreach ([...$other, ...$running] as $lock) {
                $lock->release();
            }
        }
        TextTranslationAgent::assertPromptedTimes(1);
        expect(aipVersion($page, 'ja'))->toBeNull();
    });
});

it('holds a part\'s words beside the website\'s other running parts, so two never pass on the same last words', function (): void {
    aipFake();
    config(['bs-ai.translate.concurrent' => 2]);
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja');
        aiWordsPlan(aipWords() * 2); // the customer's plan (ai.words_monthly is customer-wide)
        $page = aipPage($member);
        // the website's other running part holds one word more than half the month (adapted: a row of
        // the ledger instead of the cache's hold key)
        $other = aipHoldOf(1, aipWords() + 1);

        $c = aipOpen($member, $page)->call('aiTranslatePart', 'en');
        expect(aipReturned($c)['ok'])->toBeFalse()
            ->and(aipReturned($c)['message'])->toBe(__('entries.ai.err_held'))
            ->and(aipUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();

        // once it has finished (its hold gone), the part fits
        DB::connection('pgsql_admin')->table('ai_usage_holds')->where('ulid', $other)->delete();
        expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'en'))['ok'])->toBeTrue()
            ->and(aipUsed())->toBe(aipWords());
    });
});

it('never charges twice when the cache store loses everything while the AI works', function (): void {
    // the cache store restarts during the call: the part's locks and hold are gone
    TextTranslationAgent::fake(function (string $prompt): array {
        Cache::flush();

        return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
    });
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en');
        $page = aipPage($member);
        $c = aipOpen($member, $page);

        expect(aipReturned($c->call('aiTranslatePart', 'en'))['ok'])->toBeTrue()
            ->and(aipUsed())->toBe(aipWords());

        // asked again (the browser retried): the version is filled, nothing more is charged
        $again = aipReturned($c->call('aiTranslatePart', 'en'));
        expect($again['ok'])->toBeFalse()
            ->and($again['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']))
            ->and(aipUsed())->toBe(aipWords());
        TextTranslationAgent::assertPromptedTimes(1);
    });
});

it('answers a part in plain words, charging and writing nothing, when an error escapes after the AI answered', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en');
        $page = aipPage($member);
        $c = aipOpen($member, $page);
        EntryTranslation::saving(fn (): never => throw new RuntimeException('disk full'));

        $answer = aipReturned($c->call('aiTranslatePart', 'en'));
        expect($answer['ok'])->toBeFalse()
            ->and($answer['message'])->toBe(__('entries.ai.err_failed'))
            ->and(aipVersion($page, 'en'))->toBeNull()
            ->and(aipUsed())->toBe(0)
            ->and(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeTrue()
            ->and(Cache::lock('ai-translate:slot:0', 5)->get())->toBeTrue();
    });
});

it('counts a paid call that writes nothing toward the pause: the language was filled while the AI worked', function (): void {
    $page = null;
    // another request writes the English version while the AI works on it
    TextTranslationAgent::fake(function (string $prompt) use (&$page): array {
        $page->translations()->create(['locale' => 'en', 'title' => 'Written by hand', 'slug' => 'by-hand-'.Str::lower(Str::random(6)), 'status' => 'draft']);

        return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
    });
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member, &$page): void {
        aipLanguages('en');
        $page = aipPage($member);

        $answer = aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'en'));
        expect($answer['ok'])->toBeFalse()
            ->and($answer['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']))
            ->and(aipVersion($page, 'en')?->title)->toBe('Written by hand')
            ->and(aipUsed())->toBe(0)
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(1)
            // refused: the slot goes at once, not with the request
            ->and(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeTrue();
        Cache::lock('ai-translate:site:1:0')->forceRelease();

        // a later part that writes never clears the count
        aipLanguages('ja');
        aipFake();
        expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'ja'))['ok'])->toBeTrue();
    });

    expect(RateLimiter::attempts('ai-translate-fail:1'))->toBe(1);
});

it('counts a paid call that writes nothing toward the pause: the month\'s words went elsewhere while the AI worked', function (): void {
    // another part takes the month's last words while the AI works on this one
    // adapted to the ledger (PR #1266): a live hold keeps its words, so they can go elsewhere only once
    // the part's hold has run out (a stalled worker); another part then charges them
    TextTranslationAgent::fake(function (string $prompt): array {
        $admin = DB::connection('pgsql_admin');
        $admin->table('ai_usage_holds')->where('site_id', 1)->update(['expires_at' => now()->subSecond()]);
        $admin->statement(
            'insert into ai_usage_monthly (tenant_id, period, words_used) values (1, ?::date, ?) '
            .'on conflict (tenant_id, period) do update set words_used = ai_usage_monthly.words_used + excluded.words_used',
            [now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString(), aipWords()],
        );

        return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
    });
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en');
        aiWordsPlan(aipWords()); // the customer's plan (ai.words_monthly is customer-wide)
        $page = aipPage($member);

        $answer = aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'en'));
        expect($answer['ok'])->toBeFalse()
            ->and(aipVersion($page, 'en'))->toBeNull()
            ->and(aipUsed())->toBe(aipWords())
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(1)
            // refused: the slot goes at once, not with the request
            ->and(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeTrue();
        Cache::lock('ai-translate:site:1:0')->forceRelease();
    });
});

it('keeps a finished part\'s slot and words held until its charge commits, then lets them go', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en');
        $page = aipPage($member);

        expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'en'))['ok'])->toBeTrue()
            // the request's transaction is still open: the charge is not visible to other requests yet,
            // and they still see the part's hold row (adapted: a ledger row, no longer a cache value)
            ->and((int) DB::connection('pgsql_admin')->table('ai_usage_holds')->where('site_id', 1)->sum('units'))->toBe(aipWords())
            ->and(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeFalse();
    });

    // committed: the hold and the locks are gone
    expect(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0)
        ->and(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeTrue()
        ->and(Cache::lock('ai-translate:slot:0', 5)->get())->toBeTrue();
});

it('pauses a website after 5 calls that wrote nothing in an hour, a part that writes between them clearing none', function (): void {
    aipFake();
    $member = aipMember();
    foreach (range(1, 4) as $i) {
        app(AiGateway::class)->failed(AiTask::Translate, 1);
    }

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja');
        $page = aipPage($member);
        expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'en'))['ok'])->toBeTrue();
    });
    app(AiGateway::class)->failed(AiTask::Translate, 1);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $page = Entry::query()->latest('id')->firstOrFail();
        expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'ja'))['message'])->toBe(__('entries.ai.err_paused', ['minutes' => 60]));
        TextTranslationAgent::assertPromptedTimes(1);
    });
});

it('refuses a part, paying nothing, when the language was written by a part that finished just before it took the job', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en');
        $page = aipPage($member);
        $c = aipOpen($member, $page);
        // another tab's part writes English right after this part's first look at the languages, before
        // it takes the job's lock
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $page): void {
            if ($armed && str_contains($query->sql, 'regexp_replace(title')) {
                $armed = false;
                $page->translations()->create(['locale' => 'en', 'title' => 'Written by the other tab', 'slug' => 'other-'.Str::lower(Str::random(6)), 'status' => 'draft']);
            }
        });

        expect(aipReturned($c->call('aiTranslatePart', 'en'))['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']));
        TextTranslationAgent::assertNeverPrompted();
        expect($armed)->toBeFalse()
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(0)
            ->and(Cache::lock('ai-translate:job:1:'.$page->id.':en', 5)->get())->toBeTrue()
            ->and(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeTrue()
            ->and(Cache::lock('ai-translate:slot:0', 5)->get())->toBeTrue();
    });
});

it('lets the slot and the job go when the second look at the languages fails, paying and counting nothing', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en');
        $page = aipPage($member);
        $c = aipOpen($member, $page);
        $looks = 0;
        DB::listen(function (QueryExecuted $query) use (&$looks): void {
            if (str_contains($query->sql, 'regexp_replace(title') && ++$looks === 2) {
                throw new RuntimeException('connection lost');
            }
        });

        expect(aipReturned($c->call('aiTranslatePart', 'en'))['message'])->toBe(__('entries.ai.err_failed'))
            ->and($looks)->toBe(2)
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(0)
            ->and(Cache::lock('ai-translate:job:1:'.$page->id.':en', 5)->get())->toBeTrue()
            ->and(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeTrue()
            ->and(Cache::lock('ai-translate:slot:0', 5)->get())->toBeTrue();
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a second request for the same entry and language as busy while the first runs, before it pays', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja');
        $page = aipPage($member);
        // another tab is translating this page into English
        $running = Cache::lock('ai-translate:job:1:'.$page->id.':en', 60);
        expect($running->get())->toBeTrue();

        try {
            expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'en'))['message'])->toBe(__('entries.ai.err_busy'));
            TextTranslationAgent::assertNeverPrompted();
            // another language of the same page is not held up
            expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'ja'))['ok'])->toBeTrue();
        } finally {
            $running->release();
        }
        expect(RateLimiter::attempts('ai-translate-fail:1'))->toBe(0);
    });
});

it('counts a finished part whose request rolls back toward the pause, and lets its slot go at once', function (): void {
    aipFake();
    $member = aipMember();

    try {
        app(Tenancy::class)->enter(1, function () use ($member): void {
            aipLanguages('en');
            $page = aipPage($member);
            expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'en'))['ok'])->toBeTrue();

            throw new RuntimeException('the request failed after the part');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('the request failed after the part');
    }

    expect(aipUsed())->toBe(0)
        ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(1)
        // the rolled-back settle put the hold row back: let go at once (adapted: a ledger row)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0)
        ->and(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeTrue()
        ->and(Cache::lock('ai-translate:slot:0', 5)->get())->toBeTrue();
});

it('draws the run\'s job card of board 07 and names no AI provider on the website\'s screens', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja');
        $page = aipPage($member);
        $c = aipOpen($member, $page);

        $html = $c->html();
        expect($html)->toContain('data-ai-job')
            ->and($html)->toContain(e(__('entries.ai.job_note')))
            ->and($c->get('aiBar')['many'])->toBeTrue()
            ->and($c->get('aiBar')['job']['unitMany'])->toBe('Xong :done/:total ngôn ngữ · ~:words từ AI')
            ->and($c->get('aiBar')['job']['note'])->toBe('Đang dịch các bản cùng lúc — bản nào xong điền ngay. Chỉ điền ô còn trống, không đè chữ bạn đã sửa. Hủy giữa chừng: giữ bản đã xong, chỉ trừ từ AI của phần đó.')
            ->and($html)->not->toContain('Anthropic');

        // a run of one language from its own empty version: «Dịch bản X», no side-by-side parts
        expect(aipOpen($member, $page, 'en')->get('aiBar')['many'])->toBeFalse();
    });

    foreach (['en', 'vi', 'ja', 'zh'] as $lang) {
        $strings = json_decode((string) file_get_contents(lang_path("{$lang}.json")), true);
        foreach ($strings as $key => $value) {
            if (str_starts_with($key, 'entries.ai.')) {
                expect($value)->not->toMatch('/anthropic|claude|openai|gemini|haiku|sonnet/i');
            }
        }
    }
});

it('draws «Đang dịch…» on the language bar for the languages whose part is queued or running (board 07), never on the source', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja');
        $page = aipPage($member);
        // Js::from writes non-ASCII as \uXXXX and the attribute escapes quotes: read the page as the browser's script does
        $c = aipOpen($member, $page);
        $html = html_entity_decode(preg_replace_callback('/\\\\u([0-9a-f]{4})/i', fn (array $m): string => mb_chr((int) hexdec($m[1])) ?: '', str_replace('\\/', '/', $c->html())) ?? '');
        $total = collect($c->get('langBar'))->firstWhere('code', 'en')['total'];
        $tip = fn (string $lang, string $state): string => __('admin.lb.pill_tip', ['lang' => $lang, 'state' => $state, 'fields' => __('admin.lb.fields', ['done' => 0, 'total' => $total])]);

        expect(__('admin.lb.k_busy'))->toBe('Đang dịch…')
            // the run's state: nobody is busy before it starts
            ->and($html)->toContain('aiPending: []')
            ->and($html)->not->toContain('aria-busy="true"');

        // a target's pill: «Đang dịch…» is its accessible name (and tip), aria-busy and accent dot while it is pending...
        expect(preg_match('/<a href="[^"]*" class="lb-pill" data-lb-pill="en"[^>]*>/', $html, $en))->toBe(1)
            ->and($en[0])->toContain("x-bind:aria-busy=\"aiPending.includes('en') ? 'true' : null\"")
            ->and($en[0])->toContain("x-bind:data-k=\"aiPending.includes('en') ? 'busy' : 'empty'\"")
            ->and($en[0])->toContain("x-bind:aria-label=\"aiPending.includes('en') ? '".$tip('Tiếng Anh', 'Đang dịch…')."' : '".$tip('Tiếng Anh', __('admin.lb.k_empty'))."'\"")
            ->and($en[0])->toContain("x-bind:title=\"aiPending.includes('en') ? '".$tip('Tiếng Anh', 'Đang dịch…')."'")
            // ...and its own state again (as drawn) once its part is done, failed or cancelled
            ->and($en[0])->toContain('data-k="empty"');

        // the source is never busy: its pill carries no binding
        expect(preg_match('/<a href="[^"]*" class="lb-pill" data-lb-pill="vi"[^>]*>/', $html, $vi))->toBe(1)
            ->and($vi[0])->not->toContain('aiPending')->not->toContain('aria-busy');

        // the panel's row names the state too
        expect($html)->toContain("x-text=\"aiPending.includes('ja') ? 'Đang dịch…' : '".__('admin.lb.k_empty')."'\"");
    });
});

it('leaves the language bar without busy bindings on a screen that never runs the translation (busy off)', function (): void {
    $langs = LangBar::items([], ['vi', 'en'], 'vi', ['vi', 'en'], 'vi', 4, fn (string $code): string => '/x?locale='.$code);
    $html = Blade::render('<x-bs-admin::lang-bar :langs="$langs" />', ['langs' => $langs]);
    $busy = Blade::render('<x-bs-admin::lang-bar :langs="$langs" :busy="true" />', ['langs' => $langs]);

    expect($html)->toContain('data-lb-pill="en"')->not->toContain('aiPending')->not->toContain('aria-busy')
        ->and($busy)->toContain('aiPending.includes');
});

it('clears the busy state when a part is done, failed or cancelled (the run\'s script, exercised by tests/js/admin-ai-translate-pending.test.mjs)', function (): void {
    $view = (string) file_get_contents(base_path('app/Modules/Admin/resources/views/partials/ai-lang-bar.blade.php'));

    expect($view)->toContain('this.aiPending = [...plan.codes]')
        ->and($view)->toContain('.finally(() => this.aiDrop([code]))')
        ->and($view)->toContain('if (failed || this.aiStop) this.aiDrop(queue)')
        ->and(substr_count($view, 'this.aiPending = []'))->toBe(2);
});
