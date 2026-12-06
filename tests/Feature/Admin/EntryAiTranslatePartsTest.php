<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
    seedTenancy(); // sites 1 / 2; the cascade empties ai_word_usage and site_features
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

function aipUsed(): int
{
    return (int) DB::table('ai_word_usage')->sum('words_used');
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
        expect(aipReturned($c))->toBe(['ok' => true, 'tone' => 'ok', 'message' => '', 'codes' => ['en', 'zh'], 'words' => aipWords(), 'parts' => 2])
            ->and(aipUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a run whose parts together need more words than the month has left, sending nothing', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en', 'ja', 'zh');
        SiteFeature::query()->create(['feature_key' => AiWordQuota::FEATURE, 'value' => aipWords() * 3 - 1]);
        $page = aipPage($member);

        $c = aipOpen($member, $page)->call('aiTranslatePlan', ['en', 'ja', 'zh']);
        expect(aipReturned($c)['ok'])->toBeFalse()
            ->and(aipReturned($c)['message'])->toBe(__('entries.ai.err_quota', ['words' => (string) (aipWords() * 3), 'left' => (string) (aipWords() * 3 - 1)]))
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
    config(['bs-ai.translate.timeout' => 1, 'bs-ai.translate.budget' => 5]);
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
            ->and(Cache::get('ai-translate:hold:1:0'))->toBeNull()
            ->and(Cache::get('ai-translate:hold:1:1'))->toBeNull();
        TextTranslationAgent::assertPromptedTimes(1);
    });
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

            // both of this website's slots taken: the next part is refused as busy, calling nothing
            $second = Cache::lock('ai-translate:site:1:1', 60);
            expect($second->get())->toBeTrue();
            expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'ja'))['message'])->toBe(__('entries.ai.err_busy'));
            $second->release();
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
        SiteFeature::query()->create(['feature_key' => AiWordQuota::FEATURE, 'value' => aipWords() * 2]);
        $page = aipPage($member);
        // the website's other running part holds all but one word less than a part needs
        Cache::put('ai-translate:hold:1:1', aipWords() + 1, 60);

        $c = aipOpen($member, $page)->call('aiTranslatePart', 'en');
        expect(aipReturned($c)['ok'])->toBeFalse()
            ->and(aipReturned($c)['message'])->toBe(__('entries.ai.err_held'))
            ->and(aipUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();

        // once it has finished (its hold gone), the part fits
        Cache::forget('ai-translate:hold:1:1');
        expect(aipReturned(aipOpen($member, $page)->call('aiTranslatePart', 'en'))['ok'])->toBeTrue()
            ->and(aipUsed())->toBe(aipWords());
    });
});

it('never charges twice while the cache store fails after the AI answered', function (): void {
    aipFake();
    $member = aipMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aipLanguages('en');
        $page = aipPage($member);
        $c = aipOpen($member, $page);
        // locks are taken as usual, then every release fails: the cache store went down mid-part
        $store = Cache::store()->getStore();
        Cache::partialMock()->shouldReceive('lock')->andReturnUsing(function (string $name, int $seconds = 0) use ($store): mixed {
            $lock = Mockery::mock($store->lock($name, $seconds));
            $lock->shouldReceive('release')->andThrow(new RuntimeException('cache down'));

            return $lock;
        });

        $first = aipReturned($c->call('aiTranslatePart', 'en'));
        expect($first['message'])->toBe(__('entries.ai.done', ['lang' => 'Tiếng Anh', 'words' => (string) aipWords(), 'left' => number_format((int) $first['left'], 0, ',', '.')]))
            ->and($first['ok'])->toBeTrue()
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
