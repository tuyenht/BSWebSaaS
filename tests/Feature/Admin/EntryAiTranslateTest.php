<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Support\UntranslatedTextTranslator;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of the content editor (board 07): the SAVED source version
 * translated by AI (laravel/ai, faked here — never a real call) into an EMPTY version, stored as a
 * draft; the month's AI words counted against the website's quota, atomically, and nothing charged
 * when nothing is written. The AI is on only with the provider's key (phpunit.xml forces it empty;
 * aitOn() sets a placeholder in config).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 / 2; the cascade empties site_features
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
});

function aitOn(): void
{
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
}

/** Every text sent comes back as "EN: <text>" (formatted text keeps its markup); counts the calls. */
function aitFake(): void
{
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => preg_match('/^\s*</', $text) === 1
            ? preg_replace('/>([^<>]+)</u', '>EN: $1<', $text)
            : 'EN: '.$text, json_decode($prompt, true)),
    ]);
}

function aitMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'ait-'.md5(implode(',', $permissions)), $permissions));

    return $user->fresh() ?? $user;
}

function aitLanguages(string ...$codes): void
{
    foreach ($codes as $code) {
        SiteLocale::query()->updateOrCreate(['locale' => $code], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    }
    app(SiteLanguages::class)->forget();
}

/** A page of site 1 whose Vietnamese version is a layout of two blocks with ids. */
function aitPage(?User $by = null): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by?->id, 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu công ty', 'slug' => 'gioi-thieu-'.Str::lower(Str::random(6)), 'status' => 'draft',
        'excerpt' => 'Một đoạn tóm tắt', 'seo_title' => 'Tiêu đề Google', 'seo_description' => 'Mô tả Google',
        'body' => ['blocks' => [
            ['id' => 'blk-one-01', 'type' => 'cta', 'props' => ['heading' => 'Liên hệ ngay', 'text' => 'Chúng tôi trả lời trong ngày']],
            ['id' => 'blk-two-02', 'type' => 'cta', 'props' => ['heading' => 'Liên hệ ngay', 'text' => 'Gọi cho chúng tôi']],
        ]]]);

    return $page->fresh() ?? $page;
}

/** A post of site 1 whose Vietnamese version is written text. */
function aitPost(?User $by = null): Entry
{
    $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $by?->id, 'meta' => []]);
    $post->translations()->create(['locale' => 'vi', 'title' => 'Tin mới', 'slug' => 'tin-moi-'.Str::lower(Str::random(6)), 'status' => 'draft',
        'body' => ['blocks' => [['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>Xin chào <strong>bạn</strong></p>']]]]]);

    return $post->fresh() ?? $post;
}

function aitOpen(User $member, Entry $entry, string $locale = 'vi'): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => $locale]);
}

function aitReturned(Testable $c): mixed
{
    return $c->effects['returns'][0] ?? null;
}

function aitVersion(Entry $entry, string $locale): ?EntryTranslation
{
    return EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', $locale)->first();
}

/**
 * The AI words of the current site's customer (tenant 1: sites 1 and 2 share the pool), read in the
 * test's own transaction: a charge not committed yet counts.
 */
function aitUsed(): int
{
    return (int) DB::table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used');
}

/** The words the running parts of the current site hold (rows committed on their own connection). */
function aitHeld(): int
{
    return (int) DB::table('ai_usage_holds')->sum('units');
}

it('translates the saved source into an empty version as a draft, keeping the layout and charging the words sent', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en', 'ja');
        $page = aitPage($member);
        // the Japanese version already has words: AI never touches it
        $page->translations()->create(['locale' => 'ja', 'title' => '会社概要', 'slug' => 'kaisha-'.Str::lower(Str::random(6)), 'status' => 'draft', 'body' => ['blocks' => []]]);

        $c = aitOpen($member, $page);
        expect($c->get('aiBar')['targets'])->toBe(['en'])
            ->and($c->get('aiBar')['label'])->toBe('Dịch sang 1 ngôn ngữ');

        $c->call('aiTranslate', 'en');
        $result = aitReturned($c);
        expect($result['ok'])->toBeTrue()
            ->and($result['message'])->toStartWith('Đã dịch bản Tiếng Anh — dùng ')
            ->and($result['lines'][0])->toBe('Bản Tiếng Anh: giữ 2 khối đúng bố cục bản nguồn · dịch 8 đoạn chữ');

        $en = aitVersion($page, 'en');
        expect($en)->not->toBeNull()
            ->and($en->status)->toBe('draft')
            ->and($en->title)->toBe('EN: Giới thiệu công ty')
            ->and($en->excerpt)->toBe('EN: Một đoạn tóm tắt')
            ->and($en->seo_title)->toBe('EN: Tiêu đề Google')
            ->and($en->seo_description)->toBe('EN: Mô tả Google')
            ->and($en->slug)->not->toBe('');
        $blocks = $en->body['blocks'];
        expect($blocks)->toHaveCount(2)
            ->and(array_column($blocks, 'type'))->toBe(['cta', 'cta'])
            ->and(array_column($blocks, 'src'))->toBe(['blk-one-01', 'blk-two-02'])
            ->and($blocks[0]['id'])->not->toBe('blk-one-01')
            ->and($blocks[0]['props'])->toEqual(['heading' => 'EN: Liên hệ ngay', 'text' => 'EN: Chúng tôi trả lời trong ngày'])
            ->and($blocks[1]['props']['heading'])->toBe('EN: Liên hệ ngay');

        // one call, each distinct text once; the words of the texts sent are charged
        TextTranslationAgent::assertPromptedTimes(1);
        $sent = ['Giới thiệu công ty', 'Một đoạn tóm tắt', 'Tiêu đề Google', 'Mô tả Google', 'Liên hệ ngay', 'Chúng tôi trả lời trong ngày', 'Gọi cho chúng tôi'];
        expect(aitUsed())->toBe(AiWordQuota::words($sent))
            ->and(aitVersion($page, 'ja')->title)->toBe('会社概要')
            ->and(aitVersion($page, 'vi')->title)->toBe('Giới thiệu công ty');

        // nothing is left to fill: the button says so and is off
        expect($c->get('aiBar')['targets'])->toBe([])
            ->and($c->get('aiBar')['why'])->toBe(__('entries.ai.none_empty'));
    });
});

it('translates written text through the sanitizer and stores it without a source id', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $post = aitPost($member);

        $c = aitOpen($member, $post)->call('aiTranslate', 'en');
        expect(aitReturned($c)['lines'][0])->toBe('Bản Tiếng Anh: dịch 2 đoạn chữ');

        $blocks = aitVersion($post, 'en')->body['blocks'];
        expect($blocks)->toHaveCount(1)
            ->and($blocks[0]['type'])->toBe(EntryProseBody::TYPE)
            ->and($blocks[0])->not->toHaveKey('src')
            ->and($blocks[0]['props']['html'])->toBe('<p>EN: Xin chào <strong>EN: bạn</strong></p>');
    });
});

it('charges nothing for written text the AI answered with nothing left once sanitized, keeping it in the source language', function (): void {
    aitOn();
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => str_starts_with($text, '<') ? '<p>&nbsp;</p>' : 'EN: '.$text, json_decode($prompt, true)),
    ]);
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $post = aitPost($member);

        $result = aitReturned(aitOpen($member, $post)->call('aiTranslate', 'en'));
        expect($result['ok'])->toBeTrue()
            ->and($result['lines'])->toBe(['Bản Tiếng Anh: dịch 1 đoạn chữ', __('entries.ai.r_left', ['count' => 1, 'lang' => 'Tiếng Việt'])])
            // only the title is paid for
            ->and($result['words'])->toBe(AiWordQuota::words(['Tin mới']))
            ->and(aitUsed())->toBe(AiWordQuota::words(['Tin mới']))
            ->and(aitVersion($post, 'en')->title)->toBe('EN: Tin mới')
            ->and(aitVersion($post, 'en')->body['blocks'][0]['props']['html'])->toBe('<p>Xin chào <strong>bạn</strong></p>');
    });
});

it('opens the version it filled again, marked «AI vừa dịch — chưa kiểm» with its report, until it is saved', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    // «Dịch bản Tiếng Anh» from the empty version itself: it opens again with what was written. The mark
    // is written once the request's transaction commits (here: when the site's context closes).
    $page = app(Tenancy::class)->enter(1, function () use ($member): Entry {
        aitLanguages('en');
        $page = aitPage($member);
        $here = aitOpen($member, $page, 'en');
        expect($here->get('aiBar')['label'])->toBe('Dịch bản Tiếng Anh')
            ->and($here->get('aiBar')['targets'])->toBe(['en']);
        $here->call('aiTranslate', 'en')->assertRedirect(route('admin.entries.edit', ['ulid' => $page->ulid, 'locale' => 'en']));

        return $page;
    });

    app(Tenancy::class)->enter(1, function () use ($member, $page): void {
        $en = aitOpen($member, $page, 'en');
        expect(collect($en->get('langBar'))->firstWhere('code', 'en')['kind'])->toBe('ai');
        $html = $en->html();
        expect($html)->toContain(e(__('admin.lb.k_ai')))
            ->and($html)->toContain(e(__('admin.lb.n_ai', ['lang' => 'Tiếng Anh', 'source' => 'Tiếng Việt'])))
            ->and($html)->toContain(e('Bản Tiếng Anh: giữ 2 khối đúng bố cục bản nguồn · dịch 8 đoạn chữ'))
            ->and($html)->toContain(e(__('entries.ai.privacy')));

        // saved from the editor: it is the member's version now
        $en->set('title', 'About the company')->call('save')->assertHasNoErrors();
        expect(collect(aitOpen($member, $page, 'en')->get('langBar'))->firstWhere('code', 'en')['kind'])->not->toBe('ai');
    });
});

it('never fills a version that has content, and calls nothing', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        $page->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about-'.Str::lower(Str::random(6)), 'status' => 'draft', 'body' => ['blocks' => []]]);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeFalse()
            ->and(aitReturned($c)['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']))
            ->and(aitVersion($page, 'en')->title)->toBe('About')
            ->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses past the month\'s AI words in plain words, calling nothing and charging nothing', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        aiWordsPlan(5); // the customer's plan (ai.words_monthly is customer-wide)
        $page = aitPage($member);

        $c = aitOpen($member, $page);
        expect($c->html())->toContain('Còn 5 từ AI');
        $c->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeFalse()
            ->and(aitReturned($c)['message'])->toStartWith('Cần ')
            ->and(aitReturned($c)['message'])->toContain('chỉ còn 5 từ')
            ->and(aitVersion($page, 'en'))->toBeNull()
            ->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('writes nothing and charges nothing when the AI fails', function (): void {
    aitOn();
    TextTranslationAgent::fake(fn (): array => throw new RuntimeException('provider down'));
    config(['bs-ai.translate.timeout' => 1, 'bs-ai.translate.budget' => 5]);
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeFalse()
            ->and(aitReturned($c)['message'])->toBe(__('entries.ai.err_failed'))
            ->and(aitVersion($page, 'en'))->toBeNull()
            ->and(aitUsed())->toBe(0);
        // tried once more within the time budget, then given up
        TextTranslationAgent::assertPromptedTimes(2);
    });
});

it('refuses while the form holds unsaved changes: AI translates the saved version', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);

        $c = aitOpen($member, $page)->set('title', 'Tiêu đề chưa lưu')->call('aiTranslate', 'en');
        expect(aitReturned($c)['message'])->toBe(__('entries.ai.err_unsaved'))
            ->and(aitVersion($page, 'en'))->toBeNull();
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses the source language and a language the site does not write in', function (): void {
    aitOn();
    aitFake();
    $owner = aitMember();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        aitLanguages('en');
        $page = aitPage($owner);

        foreach (['vi', 'fr', ['en']] as $code) {
            $c = aitOpen($owner, $page)->call('aiTranslate', $code);
            expect(aitReturned($c)['message'])->toBe(__('entries.ai.err_language'));
        }
        expect(aitVersion($page, 'en'))->toBeNull()->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a member whose edit right is gone', function (): void {
    aitOn();
    aitFake();

    app(Tenancy::class)->enter(1, function (): void {
        aitLanguages('en');
        $editor = User::factory()->create();
        grantRole($editor, 'ait-editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = aitPage($editor);
        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid]);

        grantRole($editor, 'ait-editor', ['entries.view']);
        app(TeamContext::class)->forget();
        $c->call('aiTranslate', 'en')->assertForbidden();
        expect(aitVersion($page, 'en'))->toBeNull()->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('draws the button off with the reason, and refuses, while no AI key is set', function (): void {
    TextTranslationAgent::fake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);

        $c = aitOpen($member, $page);
        expect($c->get('aiBar')['why'])->toBe(__('entries.ai.off'))
            ->and($c->get('aiBar')['quota'])->toBeNull();
        $html = $c->html();
        expect($html)->toContain('data-ai-translate')
            ->and($html)->toMatch('/<button[^>]*data-ai-translate[^>]*aria-disabled="true"|<button[^>]*aria-disabled="true"[^>]*data-ai-translate/')
            ->and($html)->toContain(e(__('entries.ai.off')))
            ->and($html)->not->toContain('lb-ai-q');

        $c->call('aiTranslate', 'en');
        expect(aitReturned($c)['message'])->toBe(__('entries.ai.off'))->and(aitVersion($page, 'en'))->toBeNull();
        TextTranslationAgent::assertNeverPrompted();
        expect(app(TextTranslator::class))->toBeInstanceOf(UntranslatedTextTranslator::class);
        aitOn();
        expect(app(TextTranslator::class))->toBeInstanceOf(AnthropicTextTranslator::class);
    });
});

it('reads the month\'s words in one statement when the editor opens, whatever the number of languages', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        $open = function () use ($member, $page): array {
            $usage = 0;
            $all = countQueries(function () use ($member, $page, &$usage): void {
                DB::listen(function ($query) use (&$usage): void {
                    $usage += str_contains($query->sql, 'ai_usage_pool') ? 1 : 0;
                });
                aitOpen($member, $page);
            });

            return [$all, $usage];
        };
        $open();
        [$few, $fewUsage] = $open();

        aitLanguages('ja', 'zh', 'ko');
        $open();
        [$many, $manyUsage] = $open();

        expect($fewUsage)->toBe(1)->and($manyUsage)->toBe(1)->and($many)->toBe($few);
    });
});

it('holds the words while the AI works without charging the month, then charges what came back translated', function (): void {
    aitOn();
    $seen = null;
    $held = null;
    // while the call runs, the month's row is untouched (a website's other parts never wait on it) and
    // the words are held in a row of the ledger (adapted: P0 held them in the cache beside the part's
    // slot); it answers every text but the excerpt
    TextTranslationAgent::fake(function (string $prompt) use (&$seen, &$held): array {
        $seen = aitUsed();
        $held = aitHeld();

        return ['translations' => array_map(fn (string $text): string => $text === 'Một đoạn tóm tắt' ? '' : 'EN: '.$text, json_decode($prompt, true))];
    });
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member, &$seen, &$held): void {
        aitLanguages('en');
        $page = aitPage($member);
        $sent = ['Giới thiệu công ty', 'Một đoạn tóm tắt', 'Tiêu đề Google', 'Mô tả Google', 'Liên hệ ngay', 'Chúng tôi trả lời trong ngày', 'Gọi cho chúng tôi'];
        $paid = AiWordQuota::words($sent) - AiWordQuota::words(['Một đoạn tóm tắt']);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeTrue()
            ->and($seen)->toBe(0)
            ->and($held)->toBe(AiWordQuota::words($sent))
            ->and(aitUsed())->toBe($paid)
            ->and(aitReturned($c)['words'])->toBe($paid)
            // inside the request the settle took the hold row; others see it until the commit
            ->and(aitHeld())->toBe(0)
            ->and(aitVersion($page, 'en')->excerpt)->toBe('Một đoạn tóm tắt');
    });

    // the hold goes once the charge has committed (adapted: a ledger row, no longer a cache value)
    expect(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
});

it('refuses in plain words while the AI is busy, calling nothing and charging nothing', function (string $key): void {
    aitOn();
    aitFake();
    config(['bs-ai.translate.concurrent' => 1, 'bs-ai.translate.platform' => 1]);
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member, $key): void {
        aitLanguages('en');
        $page = aitPage($member);
        $held = Cache::lock($key, 60);
        expect($held->get())->toBeTrue();

        try {
            $c = aitOpen($member, $page)->call('aiTranslate', 'en');
            expect(aitReturned($c)['ok'])->toBeFalse()
                ->and(aitReturned($c)['message'])->toBe(__('entries.ai.err_busy'))
                ->and(aitVersion($page, 'en'))->toBeNull()
                ->and(aitUsed())->toBe(0);
            TextTranslationAgent::assertNeverPrompted();
        } finally {
            $held->release();
        }

        // once free, it runs
        expect(aitReturned(aitOpen($member, $page)->call('aiTranslate', 'en'))['ok'])->toBeTrue();
    });

    // and once the request commits, it leaves no lock behind
    expect(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeTrue()
        ->and(Cache::lock('ai-translate:slot:0', 5)->get())->toBeTrue();
})->with([
    'the platform\'s one slot' => ['ai-translate:slot:0'],
    'another translation of this website' => ['ai-translate:site:1:0'],
]);

it('charges no word when the version was filled while the AI worked', function (): void {
    aitOn();
    $member = aitMember();
    $page = null;
    // someone writes the English version while the call runs
    TextTranslationAgent::fake(function (string $prompt) use (&$page): array {
        $page->translations()->create(['locale' => 'en', 'title' => 'Written by hand', 'slug' => 'by-hand-'.Str::lower(Str::random(6)), 'status' => 'draft', 'body' => ['blocks' => []]]);

        return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
    });

    app(Tenancy::class)->enter(1, function () use ($member, &$page): void {
        aitLanguages('en');
        $page = aitPage($member);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeFalse()
            ->and(aitReturned($c)['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Anh']))
            ->and(aitVersion($page, 'en')->title)->toBe('Written by hand')
            ->and(aitUsed())->toBe(0);
    });
});

it('lets as many translations run at once as the platform allows', function (): void {
    aitOn();
    aitFake();
    config(['bs-ai.translate.platform' => 2]);
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        // another website's translation holds the first slot: the second is free
        $held = Cache::lock('ai-translate:slot:0', 60);
        expect($held->get())->toBeTrue();

        try {
            $c = aitOpen($member, $page)->call('aiTranslate', 'en');
            expect(aitReturned($c)['ok'])->toBeTrue();
        } finally {
            $held->release();
        }
    });
});

it('refuses as busy, never as an error, while the cache store is down', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        $c = aitOpen($member, $page);
        Cache::partialMock()->shouldReceive('lock')->andThrow(new RuntimeException('cache down'));

        $c->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeFalse()
            ->and(aitReturned($c)['message'])->toBe(__('entries.ai.err_busy'))
            ->and(aitVersion($page, 'en'))->toBeNull()
            ->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('charges nothing, writes nothing and frees the locks when an error escapes after the AI answered', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        $c = aitOpen($member, $page);
        // not a database error, and the transaction around the component stays open: the run cleans up itself
        EntryTranslation::saving(fn (): never => throw new RuntimeException('disk full'));

        expect(fn () => $c->call('aiTranslate', 'en'))->toThrow(RuntimeException::class, 'disk full');
        expect(aitVersion($page, 'en'))->toBeNull()
            ->and(aitUsed())->toBe(0)
            ->and(Cache::lock('ai-translate:site:1:0', 5)->get())->toBeTrue()
            ->and(Cache::lock('ai-translate:slot:0', 5)->get())->toBeTrue()
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(1);
    });
});

it('keeps a translated short field to what its column stores, after a whole word, and says so', function (): void {
    aitOn();
    $long = [
        'Giới thiệu công ty' => str_repeat('word ', 60),
        'Một đoạn tóm tắt' => 'SEO: '.str_repeat('x', 300),
        'Tiêu đề Google' => str_repeat('e', 254).'e'."\u{0301}".'tail',
        'Mô tả Google' => str_repeat('f', 254)."\u{1F468}\u{200D}\u{1F469}".'tail',
    ];
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => $long[$text] ?? str_repeat('y ', 200), json_decode($prompt, true)),
    ]);
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        $en = aitVersion($page, 'en');
        expect(aitReturned($c)['ok'])->toBeTrue()
            // a whole word that keeps most of the field, the title within what the editor saves (200)
            ->and($en->title)->toBe(trim(str_repeat('word ', 40)))
            // one early space: cut at the size, not after «SEO:»
            ->and($en->excerpt)->toBe('SEO: '.str_repeat('x', 250))
            // the Google title and description are first held to Google's limits (60, 160), before the column's
            ->and($en->seo_title)->toBe(str_repeat('e', 60))
            ->and($en->seo_description)->toBe(str_repeat('f', 160))
            ->and(aitReturned($c)['lines'])->toContain(__('entries.ai.r_cut', ['count' => 2, 'max' => 255]));
    });
});

it('cuts a field to its column never between a letter and its accent mark, nor inside an emoji sequence', function (string $excerpt, string $kept): void {
    aitOn();
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => $text === 'Một đoạn tóm tắt' ? $excerpt : $text, json_decode($prompt, true)),
    ]);
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member, $kept): void {
        aitLanguages('en');
        $page = aitPage($member);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeTrue()
            ->and(aitVersion($page, 'en')->excerpt)->toBe($kept);
    });
})->with([
    'accent mark' => [str_repeat('e', 254).'e'."\u{0301}".'tail', str_repeat('e', 254)],
    'emoji sequence' => [str_repeat('f', 254)."\u{1F468}\u{200D}\u{1F469}".'tail', str_repeat('f', 254)],
]);

it('pauses, calling nothing, after five calls of a website reached the AI and wrote nothing', function (): void {
    aitOn();
    TextTranslationAgent::fake(fn (): array => throw new RuntimeException('provider down'));
    config(['bs-ai.translate.timeout' => 1, 'bs-ai.translate.budget' => 5]);
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        for ($i = 0; $i < 5; $i++) {
            $c = aitOpen($member, $page)->call('aiTranslate', 'en');
            expect(aitReturned($c)['message'])->toBe(__('entries.ai.err_failed'));
        }
        TextTranslationAgent::assertPromptedTimes(10);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['message'])->toBe(__('entries.ai.err_paused', ['minutes' => 60]))
            ->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertPromptedTimes(10);
    });
});

it('keeps the failure count when a call writes its version, so a cheap success never resets it', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit('ai-translate-fail:1', 3600);
        }

        expect(aitReturned(aitOpen($member, $page)->call('aiTranslate', 'en'))['ok'])->toBeTrue()
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(4);
    });

    expect(RateLimiter::attempts('ai-translate-fail:1'))->toBe(4);
});

it('refuses as busy, never as an error, while the failure count cannot be read', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        $c = aitOpen($member, $page);
        RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('cache down'));

        $c->call('aiTranslate', 'en');
        expect(aitReturned($c)['message'])->toBe(__('entries.ai.err_busy'))
            ->and(aitVersion($page, 'en'))->toBeNull()
            ->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses, calling nothing, a page whose text runs long with no spaces', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        // 250 letters with no space count by their length, so the page passes a cap of 30 words
        config(['bs-ai.translate.max_words' => 30]);
        EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'vi')
            ->update(['excerpt' => str_repeat('x', 250)]);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeFalse()
            ->and(aitReturned($c)['message'])->toContain('30')
            ->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses as busy, calling nothing, while the cache store\'s locks are not shared by every worker', function (string $driver): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member, $driver): void {
        aitLanguages('en');
        $page = aitPage($member);
        config(['cache.stores.array.driver' => $driver]);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['message'])->toBe(__('entries.ai.err_busy'))
            ->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
})->with(['database', 'file', 'failover']);

it('answers in plain words when the failure count cannot be written or cleared', function (string $answer): void {
    aitOn();
    if ($answer === 'fails') {
        TextTranslationAgent::fake(fn (): array => throw new RuntimeException('provider down'));
        config(['bs-ai.translate.timeout' => 1, 'bs-ai.translate.budget' => 5]);
    } else {
        aitFake();
    }
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member, $answer): void {
        aitLanguages('en');
        $page = aitPage($member);
        $c = aitOpen($member, $page);
        RateLimiter::shouldReceive('tooManyAttempts')->andReturn(false);
        RateLimiter::shouldReceive('hit')->andThrow(new RuntimeException('cache down'));
        RateLimiter::shouldReceive('clear')->andThrow(new RuntimeException('cache down'));

        $c->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBe($answer === 'writes')
            ->and(aitReturned($c)['tone'])->toBe($answer === 'writes' ? 'ok' : 'error');
        if ($answer === 'fails') {
            expect(aitReturned($c)['message'])->toBe(__('entries.ai.err_failed'));
        }
    });
})->with(['fails', 'writes']);

it('does not count a call refused before the AI was asked', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aiWordsPlan(1); // the customer's plan (ai.words_monthly is customer-wide)
        aitLanguages('en');
        $page = aitPage($member);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeFalse()
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('pays only for the texts that came back translated, however the missed ones count', function (): void {
    aitOn();
    $markup = '<b>'.str_repeat('<i></i>', 30).'x</b>';
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => $text === $markup ? '' : 'ok '.$text, json_decode($prompt, true)),
    ]);
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member, $markup): void {
        aitLanguages('en');
        $page = aitPage($member);
        EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'vi')->update(['excerpt' => $markup]);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['ok'])->toBeTrue()
            ->and(aitUsed())->toBe(AiWordQuota::words(['Giới thiệu công ty', 'Tiêu đề Google', 'Mô tả Google', 'Liên hệ ngay', 'Chúng tôi trả lời trong ngày', 'Gọi cho chúng tôi']));
    });
});

it('refuses, calling nothing, a page that sends more characters than one call may', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        // few words, each just under the long-part size: within 40 words, past 40 × 12 characters
        config(['bs-ai.translate.max_words' => 40]);
        EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'vi')
            ->update(['excerpt' => trim(str_repeat('abcdefghijklmnopqrstuvw ', 10)), 'seo_description' => trim(str_repeat('abcdefghijklmnopqrstuvw ', 8))]);

        $c = aitOpen($member, $page)->call('aiTranslate', 'en');
        expect(aitReturned($c)['message'])->toBe(__('entries.ai.err_size', ['max' => '480']))
            ->and(aitUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('writes a post\'s short fields on one line, as before, a line break in the source included', function (): void {
    aitOn();
    aitFake();
    $member = aitMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aitLanguages('en');
        $page = aitPage($member);
        EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'vi')->update(['excerpt' => "Một đoạn tóm tắt\n  dòng hai"]);

        expect(aitReturned(aitOpen($member, $page)->call('aiTranslate', 'en'))['ok'])->toBeTrue()
            ->and(aitVersion($page, 'en')?->excerpt)->toBe('EN: Một đoạn tóm tắt dòng hai');
    });
});
