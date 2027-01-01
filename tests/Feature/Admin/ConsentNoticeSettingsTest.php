<?php

use App\Modules\Admin\Livewire\ConsentNoticeSettings;
use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\ConsentNoticeAiRun;
use App\Modules\Admin\Support\Settings\ConsentNoticeWords;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Storefront\Tracking\Consent\ConsentChoiceTally;
use App\Modules\Storefront\Tracking\Consent\ConsentNotice;
use App\Modules\Storefront\Tracking\Consent\ConsentNoticeDraft;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Thông báo cookie» in Cài đặt › Tích hợp & theo dõi (board c-dong-y-cookie 5/5b): words per
 * language kept across tabs and as the member's draft, «Xuất bản bản N» publishing every changed
 * language under the number confirmed (another publish meanwhile is refused with its author and
 * time, the words kept), field lengths checked, the versions list, the 30-day shares from the daily
 * tally, and «Dịch từ … (AI)» filling only blank fields of one language, charging the words that
 * came back. Every request needs settings.manage; a support session cannot publish.
 */
beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    enableTrackingIntegrations(1, 2);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
});

function cnsetAdmin(string $name = 'Nguyễn Văn An', array $permissions = ['settings.manage']): User
{
    $admin = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'role-'.md5(implode(',', $permissions)), $permissions));

    return $admin->fresh() ?? $admin;
}

function cnsetEnglish(): void
{
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
    });
}

/** Runs $run in site 1 as $admin, with a Livewire test of the block. */
function cnsetOpen(User $admin, Closure $run): mixed
{
    return app(Tenancy::class)->enter(1, function () use ($admin, $run): mixed {
        test()->actingAs($admin);

        return $run(Livewire::actingAs($admin)->test(ConsentNoticeSettings::class));
    });
}

/**
 * Turns the AI on with 1,000 words for the month and a translator that answers $answer (by default
 * «EN: » before each text); every list of texts sent is kept in $GLOBALS['cnset_asked'].
 *
 * @param  (Closure(list<string>): array<string, mixed>)|null  $answer
 */
function cnsetAi(?Closure $answer = null): void
{
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    aiWordsPlan(1000);
    $GLOBALS['cnset_asked'] = [];
    $answer ??= fn (array $texts): array => ['translations' => array_map(fn (string $t): string => 'EN: '.$t, $texts)];
    TextTranslationAgent::fake(function (string $prompt) use ($answer): array {
        $texts = json_decode($prompt, true);
        $GLOBALS['cnset_asked'][] = $texts;

        return $answer($texts);
    });
}

/** The ledger as the open transaction sees it, or as committed outside one. */
function cnsetBook(): Connection
{
    return DB::connection(DB::transactionLevel() > 0 ? null : 'pgsql_admin');
}

function cnsetUsed(int $tenant = 1): int
{
    return (int) cnsetBook()->table('ai_usage_monthly')->where('tenant_id', $tenant)->sum('words_used');
}

function cnsetHolds(): int
{
    return cnsetBook()->table('ai_usage_holds')->count();
}

/** @return list<array<string, mixed>> */
function cnsetEvents(): array
{
    return cnsetBook()->table('ai_usage_events')->orderBy('id')
        ->get(['site_id', 'task', 'status', 'error_code', 'units_charged'])
        ->map(fn (object $row): array => (array) $row)->all();
}

/**
 * $other publishes $byLocale on the website while $me has the block open.
 *
 * @param  array<string, array<string, string>>  $byLocale
 */
function cnsetMeanwhile(User $other, User $me, array $byLocale): void
{
    test()->actingAs($other);
    app(ConsentNotices::class)->publishAll($byLocale);
    test()->actingAs($me);
}

/** @return list<string> the published rows: language:number:title / body */
function cnsetWords(): array
{
    return array_map(function (object $r): string {
        $text = json_decode($r->text, true);

        return $r->locale.':'.$r->version.':'.$text['title'].' / '.$text['body'];
    }, cnsetRows());
}

/** @return list<object> */
function cnsetRows(): array
{
    return DB::connection('pgsql_admin')->table('consent_notices')->where('site_id', 1)->orderBy('id')->get(['locale', 'version', 'text'])->all();
}

/** From here on every request is a support session: platform staff signed in as $admin. */
function cnsetSupport(User $admin): void
{
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($admin);
    app(SupportSession::class)->start($admin, $admin, 1, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware: hand each one this session, as StartSession does
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
}

/** The opening tag of the element with $id. */
function cnsetTag(string $html, string $id): string
{
    return preg_match('/<[a-z]+\s[^>]*\bid="'.preg_quote($id, '/').'"(?:[^>"]|"[^"]*")*>/', $html, $m) === 1 ? $m[0] : '';
}

/** @return array<string, string|null> the titles of the member's kept drafts, by language */
function cnsetDraftTitles(): array
{
    return array_map(
        fn (string $locale): ?string => app(ConsentNoticeDraft::class)->get($locale)['title'] ?? null,
        ['vi' => 'vi', 'en' => 'en'],
    );
}

it('is part of «Tích hợp & theo dõi» and needs settings.manage', function (): void {
    $admin = cnsetAdmin();
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)->assertSeeLivewire(ConsentNoticeSettings::class);
    });

    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'viewer', ['entries.view']));
    app(Tenancy::class)->enter(1, function () use ($viewer): void {
        Livewire::actingAs($viewer->fresh())->test(ConsentNoticeSettings::class)->assertForbidden();
    });
});

it('starts on the platform default: «Mặc định nền tảng · Đang dùng», its hint, and «Xuất bản bản 2»', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->assertSee('Thông báo cookie')
            ->assertSee('Mặc định nền tảng · câu chung cho mọi website')
            ->assertSee('Website chưa xuất bản bản riêng nào.')
            ->assertSet('next', '2')
            ->assertSeeHtml('role="tablist"')
            ->assertSee('English');
        // the confirmation names the number once there is something to publish
        $c->set('text.vi.title', 'Tiêu đề riêng')->assertSee('Xuất bản bản 2');
    });
});

it('shows no language tabs and no AI button on a website with one language', function (): void {
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->assertDontSeeHtml('role="tablist"')->assertDontSee('(AI)');
    });
});

it('keeps each language’s words across tabs, marks a changed tab and keeps the words as the draft', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Website dùng cookie riêng')
            ->call('selectTab', 'en')
            ->assertSet('tab', 'en')
            ->assertSet('text.vi.title', 'Website dùng cookie riêng')
            ->assertSee('(có thay đổi chưa xuất bản)')
            ->assertSee('Đổi thẻ không mất chữ');
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toMatchArray(['title' => 'Website dùng cookie riêng']);

        $c->call('selectTab', 'xx')->assertSet('tab', 'en');   // not a language of the website
    });
});

it('publishes the changed languages under the confirmed number, clears the drafts and lists the new version', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Website dùng cookie riêng')->call('publish')
            ->assertHasNoErrors()
            ->assertSee('Đã xuất bản bản 2 cho Tiếng Việt. Khách xem bằng Tiếng Việt sẽ được hỏi lại từ lần ghé tiếp theo.')
            ->assertSee('Bản 2 · ')
            ->assertSee('Nguyễn Văn An')
            ->assertSee('Đang dùng')
            ->assertSee('Bản 1 · Mặc định nền tảng')
            ->assertSet('next', '3');
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toBeNull();
    });
    $rows = cnsetRows();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->locale)->toBe('vi')
        ->and($rows[0]->version)->toBe('2')
        ->and(json_decode($rows[0]->text, true)['title'])->toBe('Website dùng cookie riêng');
});

it('reads a published language with blank fields as unchanged, right after publishing and on a fresh open', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    cnsetOpen($admin, function (Testable $c): void {
        $c->set('text.vi.title', 'Website riêng của tôi')->call('publish')
            ->assertHasNoErrors()
            ->assertDontSee('(có thay đổi chưa xuất bản)')
            ->assertSeeHtml('data-cn-dirty="0"')
            ->assertSet('text.vi.body', '')
            ->assertSet('base.vi.body', '');
        // a second click finds nothing to publish: no version with the same words again
        $c->call('publish')->assertSee('Chưa có thay đổi nào để xuất bản.');
    });
    expect(array_map(fn (object $r): string => $r->locale.':'.$r->version, cnsetRows()))->toBe(['vi:2']);
    cnsetOpen($admin, function (Testable $c): void {
        $c->assertSet('text.vi.title', 'Website riêng của tôi')
            ->assertSet('text.vi.body', '')
            ->assertSet('text.vi.accept', '')
            ->assertSeeHtml('data-cn-dirty="0"');
    });
});

it('opens the parts a website left blank as blank when its notice holds the default words of an earlier day, and leaves the notice as published', function (string $locale, string $body, string $accept): void {
    app(Tenancy::class)->enter(1, function () use ($locale): void {
        SiteLocale::query()->updateOrCreate(['locale' => $locale], ['is_default' => $locale === 'vi', 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
    });
    $admin = cnsetAdmin();
    // as published while $body and $accept were the defaults: the snapshot holds them beside the website's own title
    app(Tenancy::class)->enter(1, function () use ($admin, $locale, $body, $accept): void {
        test()->actingAs($admin);
        app(ConsentNotices::class)->publishAll([$locale => ['title' => 'Tên riêng', 'body' => $body, 'accept' => $accept]]);
    });
    $shown = fn (): array => app(Tenancy::class)->enter(1, fn (): array => app(ConsentNotices::class)->shown($locale, []));
    $before = $shown();
    expect($before['version'])->toBe('2')->and($before['text']['body'])->toBe($body)->and($before['text']['accept'])->toBe($accept);

    cnsetOpen($admin, fn (Testable $c): Testable => $c
        ->assertSet('text.'.$locale, ['title' => 'Tên riêng', 'body' => '', 'options' => '', 'reject' => '', 'accept' => ''])
        ->assertSeeHtml('data-cn-dirty="0"'));
    expect($shown())->toBe($before);

    // the website's next publish takes today's words for them
    cnsetOpen($admin, fn (Testable $c): Testable => $c->set('text.'.$locale.'.title', 'Tên mới')->call('publish')->assertHasNoErrors());
    expect($shown()['text'])->toMatchArray([
        'title' => 'Tên mới',
        'body' => __('storefront.cookie.body', [], $locale),
        'accept' => __('storefront.cookie.accept', [], $locale),
    ]);
})->with([
    'vi' => ['vi', 'Cookie cần thiết giúp website chạy. Nếu bạn đồng ý, chúng tôi dùng thêm cookie để đếm lượt xem và hiện quảng cáo phù hợp. Đổi lựa chọn bất cứ lúc nào ở «Cài đặt cookie» cuối trang.', 'Đồng ý tất cả'],
    'en' => ['en', 'Essential cookies keep the site working. With your consent we also use cookies to count visits and show relevant ads. Change your choice any time under “Cookie settings” at the bottom of the page.', 'Accept all'],
    'ja' => ['ja', '必須の Cookie はサイトの動作に必要です。同意いただいた場合は、閲覧数の計測と関連する広告の表示のために追加の Cookie を使用します。ページ下部の「Cookie 設定」からいつでも選択を変更できます。', 'すべて同意'],
    'zh' => ['zh', '必要的 Cookie 用于保证网站正常运行。如您同意，我们还会使用 Cookie 统计访问量并展示相关广告。您可随时在页面底部的“Cookie 设置”中更改选择。', '全部同意'],
]);

it('says under an empty field that the website still shows an earlier default, with the words it shows', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    $body = 'Cookie cần thiết giúp website chạy. Nếu bạn đồng ý, chúng tôi dùng thêm cookie để đếm lượt xem và hiện quảng cáo phù hợp. Đổi lựa chọn bất cứ lúc nào ở «Cài đặt cookie» cuối trang.';
    $warning = 'Website đang hiện câu mặc định cũ, khác câu mặc định hiện nay. Muốn đổi, hãy viết câu của riêng bạn rồi xuất bản.';

    // never published: the website shows today's defaults
    cnsetOpen($admin, fn (Testable $c): Testable => $c->assertDontSee($warning)->assertDontSeeHtml('placeholder="Theo mặc định"'));

    app(Tenancy::class)->enter(1, function () use ($admin, $body): void {
        test()->actingAs($admin);
        app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'Tên riêng', 'body' => $body, 'accept' => 'Đồng ý tất cả']]);
    });

    cnsetOpen($admin, function (Testable $c) use ($warning, $body): void {
        $c->assertSee($warning)->assertSee('Xem câu đang hiện')->assertSee($body)->assertSee('Đồng ý tất cả')
            // words opened there stay open when another field is left
            ->assertSeeHtml('<details wire:ignore.self>');
        expect(cnsetTag($c->html(), 'cn-body'))->toContain('placeholder="Theo mặc định"')->toContain('aria-describedby="cn-body-old"')
            ->and(cnsetTag($c->html(), 'cn-accept'))->toContain('placeholder="Theo mặc định"')->toContain('aria-describedby="cn-accept-old"')
            ->and(cnsetTag($c->html(), 'cn-reject'))->not->toContain('Theo mặc định');
        // words of the website's own in the field: nothing to say about it
        $c->set('text.vi.body', 'Câu riêng')->set('text.vi.accept', 'Vâng')->assertDontSee($warning);
    });
});

it('counts the platform\'s own words typed into a field as no change', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', __('storefront.cookie.title', [], 'vi'))
            ->assertDontSee('(có thay đổi chưa xuất bản)')
            ->assertSeeHtml('data-cn-dirty="0"');
    });
});

it('refuses a publish with nothing changed and locks the button with its reason', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->assertSee('Chưa có thay đổi nào để xuất bản.')
            ->assertSeeHtml('aria-describedby="cn-publish-why"')
            ->call('publish')
            ->assertSet('done', '');
    });
    expect(cnsetRows())->toBe([]);
});

it('after «Tải lại bản mới nhất» takes a colleague\'s words into the fields the member did not touch, and publishes only what the member changed', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->set('text.en.title', 'My English title');
        test()->actingAs($other);
        app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'Chữ của người khác']]);
        test()->actingAs($me);

        $c->call('publish')->assertSee('Trần Thị Bích Ngọc');
        $c->call('reloadLatest')
            ->assertSet('text.vi.title', 'Chữ của người khác')
            ->assertSet('text.en.title', 'My English title')
            ->call('publish')
            ->assertHasNoErrors()
            ->assertSee('Đã xuất bản bản 3 cho English.');
    });
    $rows = array_map(fn (object $r): string => $r->locale.':'.$r->version.':'.json_decode($r->text, true)['title'], cnsetRows());
    expect($rows)->toBe(['vi:2:Chữ của người khác', 'en:3:My English title']);
});

it('on a fresh open takes a colleague\'s words into the parts the member\'s kept draft did not change, and publishes both', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của tôi'));
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.body', 'Thân bài của người khác')->call('publish')->assertHasNoErrors());
    cnsetOpen($me, function (Testable $c): void {
        $c->assertSet('text.vi.title', 'Tiêu đề của tôi')
            ->assertSet('text.vi.body', 'Thân bài của người khác')
            ->assertSet('conflict', null)
            ->assertSet('next', '3');
        // the preview reads the same words as the form
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toMatchArray(['title' => 'Tiêu đề của tôi', 'body' => 'Thân bài của người khác']);
        $c->call('publish')->assertHasNoErrors()->assertSee('Đã xuất bản bản 3.');
    });
    $rows = array_map(fn (object $r): string => $r->version.':'.json_decode($r->text, true)['title'].' / '.json_decode($r->text, true)['body'], cnsetRows());
    expect($rows)->toBe(['2:Website dùng cookie / Thân bài của người khác', '3:Tiêu đề của tôi / Thân bài của người khác']);
});

it('on a fresh open shows the colleague\'s publish when the member\'s kept draft changed the same part, and writes nothing over it until reloaded', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của tôi'));
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của Ngọc')->call('publish')->assertHasNoErrors());
    cnsetOpen($me, function (Testable $c): void {
        $c->assertSee('Trần Thị Bích Ngọc vừa xuất bản bản 2 lúc')
            ->assertSee('Tải lại bản mới nhất')
            ->assertSet('text.vi.title', 'Tiêu đề của tôi');
        $c->call('publish')->assertSee('Trần Thị Bích Ngọc vừa xuất bản bản 2 lúc');
        expect(cnsetRows())->toHaveCount(1);

        $c->call('reloadLatest')
            ->assertSet('conflict', null)
            ->assertSet('next', '3')
            ->assertSet('text.vi.title', 'Tiêu đề của tôi')
            ->call('publish')
            ->assertHasNoErrors()
            ->assertSee('Đã xuất bản bản 3.');
    });
    $rows = array_map(fn (object $r): string => $r->version.':'.json_decode($r->text, true)['title'], cnsetRows());
    expect($rows)->toBe(['2:Tiêu đề của Ngọc', '3:Tiêu đề của tôi']);
});

it('reads a kept draft without the words it was typed over as no draft, so it never writes them back', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.body', 'Thân bài của người khác')->call('publish')->assertHasNoErrors());
    app(Tenancy::class)->enter(1, function () use ($me): void {
        test()->actingAs($me);
        app(ConsentNoticeDraft::class)->put('vi', ['title' => 'Cũ', 'body' => '']);
    });
    cnsetOpen($me, fn (Testable $c) => $c->assertSet('text.vi.title', '')->assertSet('text.vi.body', 'Thân bài của người khác'));
});

it('never publishes a colleague\'s older words as the member\'s: another publish between the clash and the reload', function (bool $reopened): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của tôi'));
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của Ngọc')->set('text.vi.body', 'Thân bài v2')->call('publish')->assertHasNoErrors());
    $newer = ['vi' => ['title' => 'Tiêu đề của Ngọc', 'body' => 'Thân bài v3']];
    $finish = function (Testable $c): void {
        $c->call('reloadLatest')
            ->assertSet('text.vi.title', 'Tiêu đề của tôi')
            ->assertSet('text.vi.body', 'Thân bài v3')
            ->assertSet('next', '4')
            ->call('publish')
            ->assertHasNoErrors()
            ->assertSee('Đã xuất bản bản 4.');
    };
    cnsetOpen($me, function (Testable $c) use ($me, $other, $newer, $reopened, $finish): void {
        $c->assertSee('Trần Thị Bích Ngọc vừa xuất bản bản 2 lúc')
            ->assertSet('text.vi.body', 'Thân bài v2')
            ->assertSet('base.vi', ['title' => '', 'body' => 'Thân bài v2', 'options' => '', 'reject' => '', 'accept' => '']);
        cnsetMeanwhile($other, $me, $newer);
        if (! $reopened) {
            $finish($c);
        }
    });
    if ($reopened) {
        cnsetOpen($me, function (Testable $c) use ($finish): void {
            $c->assertSee('vừa xuất bản bản 3 lúc')->assertSet('text.vi.body', 'Thân bài v3');
            $finish($c);
        });
    }
    expect(cnsetWords())->toBe([
        'vi:2:Tiêu đề của Ngọc / Thân bài v2',
        'vi:3:Tiêu đề của Ngọc / Thân bài v3',
        'vi:4:Tiêu đề của tôi / Thân bài v3',
    ]);
})->with(['in one open' => [false], 'across a reopen' => [true]]);

it('shows the conflict again when a colleague publishes the same part after the reload', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của tôi'));
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.title', 'Ngọc v2')->call('publish')->assertHasNoErrors());
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->call('reloadLatest')->assertSet('conflict', null);
        cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Ngọc v3']]);
        $c->call('publish')->assertSee('vừa xuất bản bản 3 lúc')->assertSet('done', '');
    });
    // left there: the draft stands on version 2, so the next open shows version 3 as a conflict too
    cnsetOpen($me, function (Testable $c): void {
        $c->assertSee('vừa xuất bản bản 3 lúc')
            ->assertSet('text.vi.title', 'Tiêu đề của tôi')
            ->assertSet('base.vi.title', 'Ngọc v2')
            ->call('reloadLatest')
            ->assertSet('base.vi.title', 'Ngọc v3')
            ->call('publish')
            ->assertSee('Đã xuất bản bản 4.');
    });
    expect(array_map(fn (string $row): string => strstr($row, ' / ', true) ?: '', cnsetWords()))->toBe(['vi:2:Ngọc v2', 'vi:3:Ngọc v3', 'vi:4:Tiêu đề của tôi']);
});

it('counts the member\'s words as no longer changed once a colleague published the same ones', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, fn (Testable $c) => $c->set('text.vi.title', 'Cùng một câu'));
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.title', 'Cùng một câu')->call('publish')->assertHasNoErrors());
    cnsetOpen($me, function (Testable $c): void {
        $c->assertSet('conflict', null)->assertSeeHtml('data-cn-dirty="0"')->assertSet('base.vi.title', 'Cùng một câu');
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toBeNull();
        $c->call('publish')->assertSet('done', '');
    });
    expect(cnsetRows())->toHaveCount(1);
});

it('holds back every language while one of them is in conflict, then publishes all the member changed', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, fn (Testable $c) => $c->set('text.vi.title', 'VI của tôi')->set('text.en.title', 'EN mine'));
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.title', 'VI của Ngọc')->set('text.en.body', 'EN body of Ngọc')->call('publish')->assertHasNoErrors());
    cnsetOpen($me, function (Testable $c): void {
        $c->assertSee('vừa xuất bản bản 2 lúc')
            ->assertSet('base.vi.title', '')
            ->assertSet('text.en.body', 'EN body of Ngọc')
            ->assertSet('base.en.body', 'EN body of Ngọc')
            ->call('publish')
            ->assertSet('done', '');
        expect(cnsetRows())->toHaveCount(2);
        $c->call('reloadLatest')->call('publish')->assertSee('Đã xuất bản bản 3.');
    });
    $rows = array_values(array_filter(cnsetWords(), fn (string $row): bool => str_contains($row, ':3:')));
    expect($rows)->toBe(['vi:3:VI của tôi / '.__('storefront.cookie.body', [], 'vi'), 'en:3:EN mine / EN body of Ngọc']);
});

it('keeps the conflict and publishes nothing until the newest version is reloaded, whatever is typed or clicked', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi');
        cnsetMeanwhile($other, $me, ['vi' => ['body' => 'Thân bài của Ngọc']]);
        $c->call('publish')->assertSee('vừa xuất bản bản 2 lúc');
        $c->call('publish')
            ->set('text.vi.accept', 'Đồng ý nhé')
            ->call('publish')
            ->assertSee('vừa xuất bản bản 2 lúc')
            ->assertSee('Tải lại bản mới nhất')
            ->assertSet('done', '');
        expect(app(ConsentNotices::class)->versions(5))->toHaveCount(1);
        // the locked button points at the line that says why
        expect($c->html())->toMatch('/aria-disabled="true"\s+aria-describedby="cn-conflict"/')->toContain('id="cn-conflict"');

        $c->call('reloadLatest')->call('publish')->assertSee('Đã xuất bản bản 3.');
    });
    expect(cnsetWords()[1])->toBe('vi:3:Tiêu đề của tôi / Thân bài của Ngọc');
});

it('refuses a publish when a colleague published while the block was reading the newest words', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    $armed = true;
    DB::listen(function (QueryExecuted $query) use (&$armed, $me, $other): void {
        if ($armed && preg_match('/distinct on \(locale\)|max\(version::bigint\)/', $query->sql) === 1) {
            $armed = false;   // after the first of the two reads, before the second
            cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Tiêu đề của Ngọc']]);
        }
    });
    cnsetOpen($me, function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi')->call('publish')
            ->assertSet('done', '')
            ->assertSee('Trần Thị Bích Ngọc vừa xuất bản bản 2 lúc');
        expect(app(ConsentNotices::class)->versions(5))->toHaveCount(1);
        $c->call('reloadLatest')->call('publish')->assertSee('Đã xuất bản bản 3.');
    });
    expect($armed)->toBeFalse();
});

it('shows the newest published words, and no conflict, after «Bỏ thay đổi» on a clash', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của tôi'));
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của Ngọc')->call('publish')->assertHasNoErrors());
    cnsetOpen($me, function (Testable $c): void {
        $c->assertSee('vừa xuất bản bản 2 lúc')
            ->call('discard')
            ->assertSet('conflict', null)
            ->assertSet('text.vi.title', 'Tiêu đề của Ngọc')
            ->assertSet('base.vi.title', 'Tiêu đề của Ngọc')
            ->assertSet('next', '3')
            ->assertSeeHtml('data-cn-dirty="0"');
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toBeNull();
        $c->set('text.vi.body', 'Thân bài mới')->call('publish')->assertSee('Đã xuất bản bản 3.');
    });
    expect(cnsetWords()[1])->toBe('vi:3:Tiêu đề của Ngọc / Thân bài mới');
});

it('stands every part on the newest published words by one rule', function (string $typed, string $base, string $newest, string $text, string $newBase, array $clash): void {
    $words = fn (string $title): array => ['title' => $title, 'body' => '', 'options' => '', 'reject' => '', 'accept' => ''];
    $r = ConsentNoticeWords::rebase('vi', $words($typed), $words($base), $words($newest));
    expect($r['text']['title'])->toBe($text)
        ->and($r['base']['title'])->toBe($newBase)
        ->and($r['clash'])->toBe($clash)
        ->and($r['text']['body'])->toBe('')
        ->and($r['base']['body'])->toBe('');
})->with([
    'not changed, nothing new' => ['A', 'A', 'A', 'A', 'A', []],
    'not changed, newer words' => ['A', 'A', 'B', 'B', 'B', []],
    'not changed but for spaces around, newer words' => ["\u{00A0}A ", 'A', 'B', 'B', 'B', []],
    'not changed: the platform words typed over a blank part' => ['Website dùng cookie', '', 'B', 'B', 'B', []],
    'changed, nothing new' => [' M ', 'A', 'A', ' M ', 'A', []],
    'changed, nothing new: the member emptied it' => ['', 'A', 'A', '', 'A', []],
    'changed, the same words published since' => [' M', 'A', 'M', 'M', 'M', []],
    'changed, other words published since' => ['M', 'A', 'B', 'M', 'A', ['title']],
    'changed, the part emptied since' => ['M', 'A', '', 'M', 'A', ['title']],
    'emptied by the member, other words published since' => ['', 'A', 'B', '', 'A', ['title']],
]);

it('reads the spaces of any keyboard around the words as no words, for the change, the length and the AI', function (string $space): void {
    cnsetEnglish();
    cnsetAi();
    cnsetOpen(cnsetAdmin(), function (Testable $c) use ($space): void {
        $c->set('text.vi.body', $space.$space)->assertSeeHtml('data-cn-dirty="0"')
            ->set('text.vi.title', $space.str_repeat('a', 60).$space)
            ->assertHasNoErrors()
            ->call('selectTab', 'en')
            ->set('text.en.title', $space)   // reads as blank, so the AI may fill it
            ->call('translate')
            ->assertSet('text.en.title', 'EN: '.str_repeat('a', 60));
        expect($GLOBALS['cnset_asked'])->toBe([[str_repeat('a', 60)]]);
        $c->set('text.en.title', '')->call('publish')->assertHasNoErrors()->assertSee('Đã xuất bản bản 2 cho Tiếng Việt.');
    });
    expect(cnsetWords())->toBe(['vi:2:'.str_repeat('a', 60).' / '.__('storefront.cookie.body', [], 'vi')]);
})->with(['no-break' => ["\u{00A0}"], 'ideographic' => ["\u{3000}"], 'thin' => ["\u{2009}"]]);

it('checks and keeps as drafts the words of a whole language, or of every language, sent at once', function (): void {
    cnsetEnglish();
    $all = fn (string $w): array => ['title' => $w.' title', 'body' => $w.' body', 'options' => $w, 'reject' => $w, 'accept' => $w];
    cnsetOpen(cnsetAdmin(), function (Testable $c) use ($all): void {
        // the browser sends one update for a language whose every field changed since the last answer
        $c->set('text.vi', ['title' => str_repeat('x', 61)] + $all('VI'))->assertHasErrors('text.vi.title');
        expect(app(ConsentNoticeDraft::class)->held('vi'))->toMatchArray(['base' => array_fill_keys(array_keys(ConsentNoticeSettings::FIELDS), '')])
            ->and(app(ConsentNoticeDraft::class)->get('vi')['body'] ?? null)->toBe('VI body');
        $c->set('text', ['vi' => $all('VI'), 'en' => $all('EN')])->assertHasNoErrors();
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toBe($all('VI'))
            ->and(app(ConsentNoticeDraft::class)->get('en'))->toBe($all('EN'));
    });
});

it('gives every element its own id, so each label names its own field', function (): void {
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        preg_match_all('/\sid="([^"]+)"/', $c->html(), $ids);
        expect(array_diff_assoc($ids[1], array_unique($ids[1])))->toBe([]);
        expect($ids[1])->toContain('cn-heading', 'cn-title', 'cn-body');
    });
});

it('sends every field when it is left, and marks what the leave question and the preview read', function (): void {
    cnsetEnglish();
    seedHomepage(1);
    cnsetOpen(cnsetAdmin(permissions: ['settings.manage', 'entries.view', 'entries.edit.any']), function (Testable $c): void {
        $html = $c->html();
        foreach (array_keys(ConsentNoticeSettings::FIELDS) as $part) {
            expect($html)->toContain('wire:model.live.blur="text.vi.'.$part.'"');
        }
        expect($html)->not->toContain('wire:model.blur=')
            ->and($html)->toMatch('/<a [^>]*data-cn-preview[^>]*target="_blank" rel="noopener"/')
            // words still in the browser: the question names the open language
            ->and($html)->toContain('data-cn-body="Bạn đã sửa câu chữ của Tiếng Việt nhưng chưa xuất bản.');
    });
});

it('counts spaces around the words as no change and publishes the words without them', function (): void {
    $admin = cnsetAdmin();
    cnsetOpen($admin, function (Testable $c): void {
        $c->set('text.vi.accept', __('storefront.cookie.accept', [], 'vi').' ')
            ->assertSeeHtml('data-cn-dirty="0"')
            ->set('text.vi.title', '  Tiêu đề riêng ')
            ->call('publish')
            ->assertHasNoErrors()
            ->assertSet('text.vi.title', 'Tiêu đề riêng')
            ->set('text.vi.title', 'Tiêu đề riêng ')
            ->assertSeeHtml('data-cn-dirty="0"');
    });
    $rows = cnsetRows();
    expect($rows)->toHaveCount(1)
        ->and(json_decode($rows[0]->text, true)['title'])->toBe('Tiêu đề riêng')
        ->and(json_decode($rows[0]->text, true)['accept'])->toBe(__('storefront.cookie.accept', [], 'vi'));
});

it('counts again the fields still too long after «Tải lại bản mới nhất» or a fix', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    $long = str_repeat('Rất dài ', 9);   // 72 characters
    app(Tenancy::class)->enter(1, function () use ($other, $long): void {
        test()->actingAs($other);
        app(ConsentNotices::class)->publishAll(['vi' => ['title' => $long]]);
    });
    cnsetOpen($me, function (Testable $c) use ($me, $other, $long): void {
        $c->set('text.en.title', $long)->set('text.en.body', str_repeat('x', 300))
            ->call('publish')
            ->assertSet('invalid', 3);
        $c->set('text.en.body', '')->assertSet('invalid', 2)->assertSee('Chưa xuất bản được — sửa 2 ô bên dưới.');
        test()->actingAs($other);
        app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'Ngắn']]);
        test()->actingAs($me);
        $c->call('reloadLatest')
            ->assertSet('text.vi.title', 'Ngắn')
            ->assertSet('invalid', 1)
            ->assertSee('Chưa xuất bản được — sửa 1 ô bên dưới.');
    });
});

it('keeps one publish button, focusable, that sends the words still in a field before it asks', function (): void {
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $locked = $c->html();
        $c->set('text.vi.title', 'Tiêu đề riêng');
        $live = $c->html();
        foreach ([$locked, $live] as $html) {
            expect(substr_count($html, 'wire:key="cn-publish"'))->toBe(1)
                ->and($html)->not->toContain('cn-publish-locked')
                ->and($html)->toContain('$wire.$commit()')
                ->and($html)->toContain('data-cn-confirm="Xuất bản bản 2"');
        }
        expect($locked)->toContain('aria-disabled="true" aria-describedby="cn-publish-why"')
            ->and($live)->not->toContain('aria-describedby="cn-publish-why"');
    });
});

it('says plainly that publishing failed when a language was switched off meanwhile, keeping the words', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.en.title', 'My English title');
        SiteLocale::query()->where('locale', 'en')->update(['enabled' => false, 'is_public' => false]);
        app(SiteLanguages::class)->forget();
        $c->call('publish')
            ->assertSee('Chưa xuất bản được lúc này')
            ->assertSet('text.en.title', 'My English title')
            ->assertSet('done', '');
    });
    expect(cnsetRows())->toBe([]);
});

it('keeps another member\'s draft when one member publishes', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.title', 'Bản nháp của Ngọc'));
    cnsetOpen($me, fn (Testable $c) => $c->set('text.vi.title', 'Chữ của tôi')->call('publish')->assertHasNoErrors());
    app(Tenancy::class)->enter(1, function () use ($other): void {
        test()->actingAs($other);
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toMatchArray(['title' => 'Bản nháp của Ngọc']);
    });
});

it('takes the open language only from its own tab button', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), fn (Testable $c) => $c->set('tab', '../../composer'));
})->throws(CannotUpdateLockedPropertyException::class);

it('answers words that are not text with a field error, not a failure', function (string $path, mixed $value): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c) use ($path, $value): void {
        $c->set($path, $value)->assertHasErrors()->assertStatus(200);
        expect($c->get('text'))->toBeArray()->and($c->get('text.vi'))->toBeArray()->and($c->get('text.vi.title'))->toBeString();
    });
})->with([
    'a language as a scalar' => ['text.vi', 'x'],
    'a field as a list' => ['text.vi.title', ['x']],
]);

it('refuses all the words replaced by a scalar, without a failure, the words kept', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    config(['app.debug' => false]); // in debug Livewire throws its own error instead of the answer a member gets
    cnsetOpen($admin, function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề riêng')->set('text', 'x')->assertStatus(419);
    });
    cnsetOpen($admin, fn (Testable $c) => $c->assertSet('text.vi.title', 'Tiêu đề riêng'));   // the draft kept
});

it('refuses a publish when someone else published meanwhile, naming them, writing nothing and keeping the words', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->set('text.vi.title', 'Chữ của tôi');
        test()->actingAs($other);
        app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'Chữ của người khác']]);
        test()->actingAs($me);

        $c->call('publish')
            ->assertSee('Trần Thị Bích Ngọc vừa xuất bản bản 2 lúc')
            ->assertSee('Tải lại bản mới nhất')
            ->assertSet('text.vi.title', 'Chữ của tôi');
        expect(app(ConsentNotices::class)->versions(5))->toHaveCount(1);

        $c->call('reloadLatest')
            ->assertSet('conflict', null)
            ->assertSet('next', '3')
            ->assertSet('text.vi.title', 'Chữ của tôi');
    });
});

it('refuses a field over its length, sends the member to that language and publishes nothing', function (): void {
    cnsetEnglish();
    $long = 'This website uses cookies to improve your experience, count visits and show relevant ads';
    cnsetOpen(cnsetAdmin(), function (Testable $c) use ($long): void {
        $c->set('text.en.title', $long)
            ->assertHasErrors('text.en.title')
            ->call('selectTab', 'vi')
            ->call('publish')
            ->assertSet('tab', 'en')
            ->assertSet('invalid', 1)
            ->assertDispatched('cn-first-error')
            ->assertSee('Chưa xuất bản được — sửa 1 ô bên dưới.')
            ->assertSee('Tiêu đề tối đa 60 ký tự (đang '.mb_strlen($long).')')
            ->assertSee('Ô để trống là hợp lệ')
            ->assertSeeHtml('aria-invalid="true"');
    });
    expect(cnsetRows())->toBe([]);
});

it('drops the unpublished words and drafts on «Bỏ thay đổi»', function (): void {
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.body', 'Chưa xuất bản')->call('discard')->assertSet('text.vi.body', '');
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toBeNull();
    });
});

it('lists the 10 newest versions and says how many older ones are kept', function (): void {
    $admin = cnsetAdmin();
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        test()->actingAs($admin);
        foreach (range(1, 13) as $i) {
            app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'Bản '.$i]]);
        }
    });
    cnsetOpen($admin, function (Testable $c): void {
        $c->assertSee('Bản 14 · ')->assertSee('Bản 5 · ')->assertDontSee('Bản 4 · ')
            ->assertSee('Hiện 10 bản mới nhất. 3 bản cũ hơn vẫn được lưu làm bằng chứng.')
            ->assertDontSee('Bản 1 · Mặc định nền tảng');
    });
});

it('reads the choices of 30 days from the daily tally: loading, none yet, shares, and a failed read', function (): void {
    $admin = cnsetAdmin();
    cnsetOpen($admin, function (Testable $c): void {
        $c->assertSeeHtml('aria-busy="true"')->assertSee('Đang tải số lượt chọn');
        $c->call('loadShares')->assertSee('Chưa có khách nào chọn trong 30 ngày qua.');
    });
    DB::connection('pgsql_admin')->table('consent_choice_daily')->insert([
        'site_id' => 1, 'day' => now('Asia/Ho_Chi_Minh')->toDateString(), 'accepted' => 58, 'rejected' => 31, 'customized' => 11, 'withdrawn' => 4,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    cnsetOpen($admin, fn (Testable $c) => $c->call('loadShares')->assertSee('58%')->assertSee('31%')->assertSee('11%')->assertSee('Tùy chọn từng mục'));

    app()->bind(ConsentChoiceTally::class, fn () => throw new RuntimeException('the tally cannot be read'));
    cnsetOpen($admin, fn (Testable $c) => $c->call('loadShares')
        ->assertSee('Chưa tải được số lượt chọn. Phần sửa câu chữ vẫn dùng bình thường.')
        ->assertSee('Tải lại'));
});

it('locks the AI button with its reason when the AI is off, paused or out of words', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    cnsetOpen($admin, fn (Testable $c) => $c->call('selectTab', 'en')
        ->assertSee('Trợ lý AI chưa bật trên nền tảng. Bạn vẫn nhập tay bản English bình thường.')
        ->assertSeeHtml('aria-describedby="cn-ai-why"'));

    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    aiWordsPlan(0);
    cnsetOpen($admin, fn (Testable $c) => $c->call('selectTab', 'en')
        ->assertSee('Đã hết từ AI trong tháng này — bạn vẫn nhập tay bình thường')
        ->assertSeeHtml('aria-disabled="true"'));

    aiWordsPlan(1000);
    foreach (range(1, 5) as $ignored) {
        app(AiGateway::class)->failed(AiTask::Translate, 1);
    }
    cnsetOpen($admin, fn (Testable $c) => $c->call('selectTab', 'en')->assertSee('AI đang tạm dừng — thử lại sau ít phút. Không trừ từ AI nào.'));
});

it('translates the default language’s words into the blank fields of the open language only, charging the words', function (): void {
    cnsetEnglish();
    cnsetAi();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề riêng')
            ->set('text.vi.accept', 'Đồng ý hết')
            ->call('selectTab', 'en')
            ->set('text.en.accept', 'OK');
        $c->assertSee('Dịch từ Tiếng Việt (AI)')
            ->call('translate')
            ->assertSet('text.en.title', 'EN: Tiêu đề riêng')
            ->assertSet('text.en.accept', 'OK');
        expect(app(ConsentNoticeDraft::class)->get('en'))->toMatchArray(['title' => 'EN: Tiêu đề riêng']);
    });
    // only the title was sent (the accept field of English is the member's own): its 3 words
    expect(cnsetUsed())->toBe(3)
        ->and(cnsetUsed(2))->toBe(0)
        ->and(cnsetHolds())->toBe(0)
        ->and(cnsetEvents())->toHaveCount(1)
        ->and(cnsetEvents()[0])->toMatchArray(['site_id' => 1, 'status' => 'ok', 'units_charged' => 3])
        ->and(cnsetRows())->toBe([]);   // nothing published
});

it('sends and charges nothing for a language switched off since the screen opened', function (): void {
    cnsetEnglish();
    cnsetAi();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en');
        SiteLocale::query()->where('locale', 'en')->update(['enabled' => false, 'is_public' => false]);
        app(SiteLanguages::class)->forget();
        // typing already kept the draft: only the refusal itself can keep it again
        app(ConsentNoticeDraft::class)->forget('vi');
        $c->call('translate')
            ->assertSet('aiNote', '')
            ->assertSee('English vừa bị tắt trên website nên chưa xem trước, chưa dịch được bản English. Bật lại English cho website rồi tải lại trang này.')
            ->assertSee('Tải lại trang')
            // the drafts are kept first; the page reloads also when keeping fails
            ->assertSeeHtml('x-on:click="$wire.keepDrafts().catch(() => {}).finally(() => window.location.reload())"')
            ->assertSet('text.en.title', '');
        expect($c->html())->toMatch('/<div role="alert"[^>]*>(?:(?!<\/div>).)*<svg(?:(?!<\/div><\/div>).)*English vừa bị tắt/s');
        expect(substr_count($c->html(), 'id="cn-off-why"'))->toBe(1);
        // the reload it asks for keeps the words typed: the drafts are kept again
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toMatchArray(['title' => 'Tiêu đề riêng']);
        $c->call('selectTab', 'vi')->assertDontSee('vừa bị tắt');
    });
    expect($GLOBALS['cnset_asked'])->toBe([])->and(cnsetUsed())->toBe(0)->and(cnsetHolds())->toBe(0);
});

it('lists the button words in the bar’s order, each with the platform’s word as its placeholder', function (): void {
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        preg_match_all('/<input id="cn-(options|reject|accept)"[^>]*placeholder="([^"]*)"/', $c->html(), $fields, PREG_SET_ORDER);
        expect(array_map(fn (array $f): array => [$f[1], $f[2]], $fields))->toBe([['options', 'Tùy chọn'], ['reject', 'Từ chối'], ['accept', 'Đồng ý']]);
    });
});

it('does not send a part again whose translation is the platform\'s own words', function (): void {
    cnsetEnglish();
    $default = ConsentNotices::defaultText('en')['accept'];
    cnsetAi(fn (array $texts): array => ['translations' => array_fill(0, count($texts), $default)]);
    $c = cnsetOpen(cnsetAdmin(), fn (Testable $c): Testable => $c->set('text.vi.accept', 'Đồng ý hết')->call('selectTab', 'en')->call('translate'));
    $c->assertSet('text.en.accept', $default);
    $used = cnsetUsed();
    // a request of its own: the first one's place in the line is given back once it has committed
    app(Tenancy::class)->enter(1, fn () => $c->call('translate')->assertSet('aiNote', __('admin.int.cn.ai_nothing', ['lang' => 'Tiếng Việt'])));
    expect($GLOBALS['cnset_asked'])->toHaveCount(1)->and($used)->toBeGreaterThan(0)->and(cnsetUsed())->toBe($used);
});

it('charges only the words of the parts the AI brought back', function (): void {
    cnsetEnglish();
    cnsetAi(fn (array $texts): array => ['translations' => ['EN title', '']]);   // the body comes back blank
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề riêng')
            ->set('text.vi.body', 'Một hai ba bốn năm sáu bảy tám chín mười')
            ->call('selectTab', 'en')
            ->call('translate')
            ->assertSet('text.en.title', 'EN title')
            ->assertSet('text.en.body', '');
    });
    expect(cnsetUsed())->toBe(3)->and(cnsetHolds())->toBe(0)->and(cnsetEvents()[0]['units_charged'])->toBe(3);
});

it('fills the blank fields of a language published before', function (): void {
    cnsetEnglish();
    cnsetAi();
    $admin = cnsetAdmin();
    cnsetOpen($admin, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề riêng')->set('text.en.accept', 'OK')->call('publish')->assertHasNoErrors());
    cnsetOpen($admin, function (Testable $c): void {
        $c->assertSet('text.en.title', '')
            ->call('selectTab', 'en')
            ->call('translate')
            ->assertSet('aiNote', '')
            ->assertSet('text.en.title', 'EN: Tiêu đề riêng')
            ->assertSet('text.en.accept', 'OK');
    });
    expect(cnsetUsed())->toBe(3);
});

it('names the default language when it has no words of its own to translate', function (): void {
    cnsetEnglish();
    cnsetAi();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->call('selectTab', 'en')->call('translate')
            ->assertSet('aiNote', 'Không có ô nào để dịch: các ô của bản này đã có chữ, hoặc bản Tiếng Việt chưa có câu riêng.');
    });
    expect($GLOBALS['cnset_asked'])->toBe([])->and(cnsetEvents())->toBe([]);
});

it('sends nothing and charges nothing while a field of the default language is over its length', function (): void {
    cnsetEnglish();
    cnsetAi();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', str_repeat('cookie ', 30000))
            ->set('text.vi.accept', 'Đồng ý hết')
            ->call('selectTab', 'en')
            ->call('translate')
            ->assertSet('text.en.accept', '')
            ->assertSee('Bản Tiếng Việt có ô quá dài');
    });
    expect($GLOBALS['cnset_asked'])->toBe([])->and(cnsetUsed())->toBe(0)->and(cnsetEvents())->toBe([])->and(cnsetHolds())->toBe(0);
});

it('refuses in the run itself, sending nothing, words over what the block\'s fields hold', function (): void {
    cnsetEnglish();
    cnsetAi();
    expect(array_sum(ConsentNoticeSettings::FIELDS))->toBeLessThanOrEqual(ConsentNoticeAiRun::MAX_CHARS);
    $result = app(Tenancy::class)->enter(1, function (): array {
        test()->actingAs(cnsetAdmin());

        return app(ConsentNoticeAiRun::class)->run(['body' => str_repeat('a ', ConsentNoticeAiRun::MAX_CHARS)], 'vi', 'en');
    });
    expect($result['texts'])->toBe([])->and($result['failed'])->toBeFalse()->and($result['message'])->not->toBe('')
        ->and($GLOBALS['cnset_asked'])->toBe([])->and(cnsetEvents())->toBe([]);
});

it('charges nothing when the AI brings nothing back, releases the hold and counts toward the pause', function (): void {
    cnsetEnglish();
    cnsetAi(fn (array $texts): array => ['translations' => []]);
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en')->call('translate')
            ->assertSet('text.en.title', '')
            ->assertSet('aiNote', 'Chưa dịch được lúc này — không trừ từ AI nào. Thử lại sau ít phút.');
    });
    expect(cnsetUsed())->toBe(0)->and(cnsetHolds())->toBe(0)
        ->and(cnsetEvents())->toHaveCount(1)
        ->and(cnsetEvents()[0])->toMatchArray(['status' => 'failed', 'error_code' => 'no_answer', 'units_charged' => 0]);
    $ai = app(AiGateway::class);
    foreach (range(1, 4) as $ignored) {
        expect($ai->pausedFor(AiTask::Translate, 1))->toBe(0);
        $ai->failed(AiTask::Translate, 1);
    }
    expect($ai->pausedFor(AiTask::Translate, 1))->toBeGreaterThan(0);
});

it('refuses before the call, sending nothing, when too few words are left, the language is already being translated or no place is free', function (): void {
    cnsetEnglish();
    cnsetAi();
    aiWordsPlan(2);
    $admin = cnsetAdmin();
    cnsetOpen($admin, function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en')->call('translate')
            ->assertSet('text.en.title', '')
            ->assertSee('Đã hết từ AI trong tháng này');
    });
    aiWordsPlan(1000);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $running = app(AiGateway::class)->acquire(AiTask::Translate, 1, 'consent-notice:en');
        test()->actingAs($admin);
        Livewire::actingAs($admin)->test(ConsentNoticeSettings::class)
            ->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en')->call('translate')
            ->assertSet('text.en.title', '')
            ->assertSet('aiNote', $busy = 'Hệ thống đang bận nên chưa dịch được lúc này — chưa trừ từ AI nào. Thử lại sau ít phút.');
        $running?->release();
        $places = holdWaitingPlaces(WaitingPlaces::PLACES);
        Livewire::actingAs($admin)->test(ConsentNoticeSettings::class)
            ->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en')->call('translate')
            ->assertSet('text.en.title', '')
            ->assertSet('aiNote', $busy);
        array_walk($places, WaitingPlaces::giveBack(...));
    });
    expect($GLOBALS['cnset_asked'])->toBe([])->and(cnsetUsed())->toBe(0)->and(cnsetEvents())->toBe([]);
});

it('says the month\'s last AI words are in use elsewhere while another website of the customer holds them, sending nothing', function (): void {
    cnsetEnglish();
    cnsetAi();
    // all but one of the month's words: the one left is too few for the title, though none is used yet
    DB::connection('pgsql_admin')->table('ai_usage_holds')->insert(['ulid' => (string) Str::ulid(), 'site_id' => 2, 'period' => app(AiQuotaBook::class)->period(),
        'book' => 'words', 'units' => 999, 'expires_at' => now()->addMinutes(5), 'created_at' => now()->subSecond()]);
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en')->call('translate')
            ->assertSet('text.en.title', '')
            ->assertSet('aiNote', 'Những từ AI cuối cùng của tháng đang được dùng ở nơi khác — chưa trừ từ AI nào. Thử lại sau ít phút.');
    });
    expect($GLOBALS['cnset_asked'])->toBe([])->and(cnsetUsed())->toBe(0)->and(cnsetEvents())->toBe([]);
});

it('charges nothing when the hold ran out while the AI worked', function (): void {
    cnsetEnglish();
    cnsetAi(function (array $texts): array {
        DB::connection('pgsql_admin')->table('ai_usage_holds')->delete();

        return ['translations' => array_map(fn (string $t): string => 'EN: '.$t, $texts)];
    });
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en')->call('translate')
            ->assertSet('text.en.title', '')
            ->assertSet('aiNote', 'Chưa dịch được lúc này — không trừ từ AI nào. Thử lại sau ít phút.');
    });
    expect(cnsetUsed())->toBe(0)->and(cnsetEvents()[0])->toMatchArray(['status' => 'skipped', 'error_code' => 'expired', 'units_charged' => 0]);
});

it('takes the charge back when the transaction that holds it is rolled back', function (): void {
    cnsetEnglish();
    cnsetAi();
    $admin = cnsetAdmin();
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        test()->actingAs($admin);
        $c = Livewire::actingAs($admin)->test(ConsentNoticeSettings::class)->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en');
        try {
            DB::transaction(function () use ($c): void {
                $c->call('translate');
                throw new RuntimeException('roll the transaction back');
            });
        } catch (RuntimeException) {
        }
    });
    expect(cnsetUsed())->toBe(0)->and(cnsetEvents())->toBe([])->and(cnsetHolds())->toBe(0);
    $ai = app(AiGateway::class);
    foreach (range(1, 4) as $ignored) {
        expect($ai->pausedFor(AiTask::Translate, 1))->toBe(0);
        $ai->failed(AiTask::Translate, 1);
    }
    expect($ai->pausedFor(AiTask::Translate, 1))->toBeGreaterThan(0);
});

it('refuses publishing, the privacy page and the AI to a support session', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    cnsetSupport($admin);
    cnsetOpen($admin, function (Testable $c): void {
        $c->set('text.vi.title', 'Chữ mới')->call('publish')->assertForbidden();
    });
    cnsetOpen($admin, function (Testable $c): void {
        $c->call('selectTab', 'en')->call('translate')->assertForbidden();
    });
    cnsetOpen($admin, function (Testable $c): void {
        $c->set('policy', '')->assertForbidden();
    });
    expect(cnsetRows())->toBe([]);
});

it('keeps its queries flat whatever the number of versions', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    $one = cnsetOpen($admin, fn (Testable $c) => countQueries(fn () => $c->call('selectTab', 'en')));
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        test()->actingAs($admin);
        foreach (range(1, 12) as $i) {
            app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'Bản '.$i], 'en' => ['title' => 'V '.$i]]);
        }
    });
    $many = cnsetOpen($admin, fn (Testable $c) => countQueries(fn () => $c->call('selectTab', 'en')));
    expect($many)->toBeLessThanOrEqual($one + 2)   // + the current versions and the count of the older ones
        ->and($many)->toBeLessThanOrEqual(12);
});

it('holds every field still while an answer that rewrites the words is on its way', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        foreach (['vi', 'en'] as $tab) {
            $html = $c->call('selectTab', $tab)->html();
            foreach (array_keys(ConsentNoticeSettings::FIELDS) as $part) {
                expect(cnsetTag($html, 'cn-'.$part))
                    ->toContain('wire:model.live.blur="text.'.$tab.'.'.$part.'"')
                    ->toContain('wire:loading.attr="readonly" wire:target="translate,publish,reloadLatest,discard"');
            }
        }
    });
});

it('keeps the drafts of every changed language again for the preview, after they expired or another tab replaced them', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    cnsetOpen($admin, function (Testable $c) use ($admin): void {
        $c->set('text.vi.title', 'Chữ của tôi')->set('text.en.title', 'My words');
        $this->travel(ConsentNoticeDraft::TTL + 1)->seconds();
        expect(cnsetDraftTitles())->toBe(['vi' => null, 'en' => null]);
        $c->call('keepDrafts');
        expect(cnsetDraftTitles())->toBe(['vi' => 'Chữ của tôi', 'en' => 'My words']);

        // a second tab of the same member
        Livewire::actingAs($admin)->test(ConsentNoticeSettings::class)->set('text.vi.title', 'Chữ ở thẻ kia')->set('text.en.title', '');
        expect(cnsetDraftTitles())->toBe(['vi' => 'Chữ ở thẻ kia', 'en' => null]);
        $c->call('keepDrafts');
        expect(cnsetDraftTitles())->toBe(['vi' => 'Chữ của tôi', 'en' => 'My words']);
    });
});

it('leaves the other tab\'s draft of a language this one did not change', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    cnsetOpen($admin, function (Testable $c) use ($admin): void {
        $c->set('text.vi.title', 'Chữ của tôi');
        Livewire::actingAs($admin)->test(ConsentNoticeSettings::class)->set('text.en.title', 'Other tab');
        $c->call('keepDrafts');
        expect(cnsetDraftTitles())->toBe(['vi' => 'Chữ của tôi', 'en' => 'Other tab']);
    });
});

it('keeps the words for a reload from a refused publish on, however long ago they were typed', function (string $why): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($why, $me, $other): void {
        $c->set('text.vi.title', 'Chữ của tôi')->set('text.en.title', 'My words');
        $this->travel(ConsentNoticeDraft::TTL + 1)->seconds();
        if ($why === 'a language switched off') {
            SiteLocale::query()->where('locale', 'en')->update(['enabled' => false, 'is_public' => false]);
            app(SiteLanguages::class)->forget();
            $c->call('publish')->assertSee('Tải lại trang trong vòng 10 phút');
        } else {
            cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Chữ của Ngọc']]);
            $c->call('publish')->assertSee('vừa xuất bản bản 2 lúc');
        }
        expect(cnsetDraftTitles()['vi'])->toBe('Chữ của tôi');
    });
    cnsetOpen($me, fn (Testable $c) => $c->assertSet('text.vi.title', 'Chữ của tôi'));
})->with(['a language switched off', 'another publish first']);

it('neither writes nor drops the member\'s drafts in a support session', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($admin, fn (Testable $c) => $c->set('text.vi.title', 'Chữ của thành viên')->set('text.en.title', 'Same words'));
    // opening would stand the drafts on these: the English one reads as no longer changed
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.body', 'Thân bài của Ngọc')->set('text.en.title', 'Same words')->call('publish')->assertHasNoErrors());
    $held = fn (): array => array_map(fn (string $l): ?array => app(ConsentNoticeDraft::class)->held($l), ['vi', 'en']);
    $before = app(Tenancy::class)->enter(1, function () use ($admin, $held): array {
        test()->actingAs($admin);

        return $held();
    });
    expect($before[0]['text']['title'] ?? null)->toBe('Chữ của thành viên')->and($before[1]['text']['title'] ?? null)->toBe('Same words');

    cnsetSupport($admin);
    cnsetOpen($admin, function (Testable $c) use ($held, $before): void {
        expect($held())->toBe($before, 'opening');
        $c->set('text.vi.title', 'Chữ của nhân viên')->assertSet('text.vi.title', 'Chữ của nhân viên');
        expect($held())->toBe($before, 'typing');
        foreach (['keepDrafts', 'reloadLatest', 'discard'] as $action) {
            $c->call($action);
            expect($held())->toBe($before, $action);
        }
    });
});

it('names the newest published version after «Tải lại bản mới nhất», also when it is newer than the one the conflict named', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi');
        cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Ngọc v2']]);
        $c->call('publish')->assertSee('vừa xuất bản bản 2 lúc');
        cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Ngọc v3']]);
        $c->call('reloadLatest')->assertSet('conflict', null);
        // the field both changed is compared, so the line about what was loaded names it
        $c->assertViewHas('loaded', fn (?array $l): bool => ($l['version'] ?? '') === '3' && $l['author'] === 'Trần Thị Bích Ngọc')->assertSet('done', '')
            ->assertSee('Đã tải bản 3 của Trần Thị Bích Ngọc (');
    });
});

it('moves between the language tabs by keyboard, one of them in the tab order, and names the panel by the open one', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        foreach (['vi' => 'en', 'en' => 'vi'] as $open => $closed) {
            $html = $c->call('selectTab', $open)->html();
            expect(cnsetTag($html, 'cn-tab-'.$open))->toContain('aria-selected="true"')->toContain('tabindex="0"')
                ->and(cnsetTag($html, 'cn-tab-'.$closed))->toContain('aria-selected="false"')->toContain('tabindex="-1"')
                ->and(cnsetTag($html, 'cn-panel'))->toContain('aria-labelledby="cn-tab-'.$open.'"');
        }
        expect($html)->toMatch('/role="tablist"(?:[^>"]|"[^"]*")*x-on:keydown="[^"]*ArrowLeft[^"]*ArrowRight[^"]*Home[^"]*End/');
    });
});

it('keeps one AI button, focusable, while it works: never taken off the page', function (): void {
    cnsetEnglish();
    cnsetAi();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $ready = cnsetTag($c->call('selectTab', 'en')->html(), 'cn-ai');
        expect($ready)->toStartWith('<button')
            ->toContain('$wire.translate()')->toContain('x-bind:aria-busy')->toContain('x-bind:aria-disabled')
            ->not->toContain('wire:loading.remove')->not->toContain(' aria-disabled="true"')->not->toContain('data-cn-locked aria-disabled');
        expect($c->html())->toContain('Đang dịch…');
    });
    config(['ai.providers.anthropic.key' => null]);
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        expect(cnsetTag($c->call('selectTab', 'en')->html(), 'cn-ai'))
            ->toContain('data-cn-locked aria-disabled="true" aria-describedby="cn-ai-why"');
    });
});

it('charges nothing for an answer that holds only the spaces of any keyboard', function (): void {
    cnsetEnglish();
    cnsetAi(fn (array $texts): array => ['translations' => ["\u{00A0}\u{3000}"]]);
    cnsetOpen(cnsetAdmin(), fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en')->call('translate')
        ->assertSet('text.en.title', '')
        ->assertSet('aiNote', 'Chưa dịch được lúc này — không trừ từ AI nào. Thử lại sau ít phút.'));
    expect(cnsetUsed())->toBe(0)->and(cnsetHolds())->toBe(0);
});

/** @return array<string, string> the label of each row of the versions list, by the row's line */
function cnsetVersions(string $html): array
{
    preg_match_all('~<span>([^<]*(?:Bản \d|Mặc định nền tảng)[^<]*)</span>\s*<span class="[^"]*">([^<]*)</span>~u', $html, $m);

    return array_combine(array_map(fn (string $line): string => preg_replace('~ · \d\d/\d\d/\d{4} \d\d:\d\d~', '', $line), $m[1]), $m[2]);
}

it('shows the colleague\'s words under each field both changed, after «Tải lại bản mới nhất», until published', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.accept', 'Nút cũ')->call('publish')->assertHasNoErrors());
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi')
            ->set('text.vi.accept', 'Nút của tôi')
            ->set('text.vi.body', 'Chỉ tôi sửa nội dung');
        cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Tiêu đề của Ngọc', 'reject' => 'Chỉ Ngọc sửa']]);
        $c->call('publish')->assertDontSeeHtml('cn-title-cmp');
        $c->call('reloadLatest')
            ->assertSee('Đã tải bản 3 của Trần Thị Bích Ngọc (')
            ->assertSee('Ô viền cam là ô cả hai cùng sửa: chữ của bạn vẫn trong ô, chữ bản 3 hiện ngay dưới để so. Chọn xong thì xuất bản bản 4.')
            ->assertSee('Bản 3 đang dùng (Trần Thị Bích Ngọc):')
            ->assertSee('Tiêu đề của Ngọc')
            ->assertSee('Bản 3 để trống — thanh dùng câu mặc định của nền tảng.')
            ->assertSet('done', '')
            ->assertSet('text.vi.title', 'Tiêu đề của tôi')
            ->assertSet('text.vi.reject', 'Chỉ Ngọc sửa');
        $html = $c->html();
        expect(cnsetTag($html, 'cn-title'))->toContain('aria-describedby="cn-title-cmp"')->toContain('border-warning-text')->not->toContain('aria-invalid')
            ->and(cnsetTag($html, 'cn-accept'))->toContain('aria-describedby="cn-accept-cmp"')->toContain('border-warning-text')
            // only one side changed these
            ->and(cnsetTag($html, 'cn-body'))->not->toContain('aria-describedby')->not->toContain('border-warning')
            ->and(cnsetTag($html, 'cn-reject'))->not->toContain('aria-describedby')->not->toContain('border-warning')
            ->and($html)->not->toContain('cn-body-cmp')->not->toContain('cn-reject-cmp')->toContain('(có thay đổi chưa xuất bản)');

        // an error keeps its id beside the comparison, also across the next edit
        $c->set('text.vi.title', str_repeat('x', 61));
        expect(cnsetTag($c->html(), 'cn-title'))->toContain('aria-describedby="cn-title-err cn-title-cmp"')->toContain('border-danger-text');

        $c->set('text.vi.title', 'Tiêu đề chọn lại')->call('publish')
            ->assertSee('Đã xuất bản bản 4')
            ->assertSet('compare', [])
            ->assertViewHas('loaded', fn (?array $loaded): bool => $loaded === null)
            ->assertDontSeeHtml('cn-title-cmp')
            ->assertDontSee('Ô viền cam');
    });
});

it('keeps a comparison, on the newest words, through a later reload, and drops it with «Bỏ thay đổi»', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi');
        cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Ngọc v2']]);
        $c->call('publish')->call('reloadLatest')->assertSee('Ngọc v2');
        cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Ngọc v2', 'body' => 'Thân bài v3']]);
        // the refused publish says why instead of the older loaded line
        $c->call('publish')->assertSee('vừa xuất bản bản 3 lúc')->assertDontSee('Ô viền cam')
            ->assertDontSeeHtml('cn-title-cmp')->assertDontSee('đang dùng (');
        $c->call('reloadLatest')
            ->assertSee('Đã tải bản 3 của')
            ->assertSee('Bản 3 đang dùng (Trần Thị Bích Ngọc):')
            ->assertSet('compare.vi.title.words', 'Ngọc v2')
            ->call('discard')
            ->assertSet('compare', [])
            ->assertDontSee('Ô viền cam');
    });
});

it('loads with today\'s line and no comparison when only one side changed each field', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi');
        cnsetMeanwhile($other, $me, ['vi' => ['body' => 'Thân bài của Ngọc']]);
        $c->call('publish')->call('reloadLatest')
            ->assertSet('compare', [])
            ->assertViewHas('loaded', fn (?array $loaded): bool => $loaded === null)
            ->assertDontSee('Ô viền cam')
            ->assertDontSeeHtml('-cmp"');
        expect($c->get('done'))->toStartWith('Bản 2 · ');
    });
});

it('names no one when the compared version has no recorded author', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của tôi'));
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề của Ngọc')->call('publish')->assertHasNoErrors());
    DB::connection('pgsql_admin')->table('consent_notices')->where('site_id', 1)->update(['published_by' => null]);
    cnsetOpen($me, fn (Testable $c) => $c->call('reloadLatest')
        ->assertSee('Đã tải bản 2 của người khác (')
        ->assertSee('Bản 2 đang dùng (người khác):'));
});

it('names the changed languages in the confirmation and the success line, and the ones that keep their choice', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->assertSee('Xuất bản bản mới thì khách xem ngôn ngữ vừa sửa sẽ được hỏi lại. Bản cũ giữ nguyên');
        $c->set('text.vi.title', 'Chỉ tiếng Việt')
            ->assertSeeHtml('data-cn-text="Khách xem bằng Tiếng Việt sẽ được hỏi lại về cookie ở lần ghé tiếp theo. Khách xem bằng English giữ lựa chọn cũ. Việc này không hoàn tác được; bản đang dùng vẫn được lưu làm bằng chứng."')
            ->assertSeeHtml('text: $el.dataset.cnText')
            ->call('publish')
            ->assertSet('done', 'Đã xuất bản bản 2 cho Tiếng Việt. Khách xem bằng Tiếng Việt sẽ được hỏi lại từ lần ghé tiếp theo.');
        $c->set('text.vi.title', 'Cả hai')->set('text.en.title', 'Both')
            ->assertSeeHtml('data-cn-text="Mọi khách sẽ được hỏi lại về cookie')
            ->call('publish')
            ->assertSet('done', 'Đã xuất bản bản 3. Khách sẽ được hỏi lại từ lần ghé tiếp theo.');
    });
});

it('joins several changed languages with «và», and keeps today\'s sentences on a one-language website', function (): void {
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->assertSee('Xuất bản bản mới thì mọi khách sẽ được hỏi lại.')
            ->set('text.vi.title', 'Một ngôn ngữ')
            ->assertSeeHtml('data-cn-text="Mọi khách sẽ được hỏi lại về cookie')
            ->call('publish')
            ->assertSet('done', 'Đã xuất bản bản 2. Khách sẽ được hỏi lại từ lần ghé tiếp theo.');
    });
    cnsetEnglish();
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'ja'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
    });
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Hai')->set('text.en.title', 'Two')
            ->assertSee('Khách xem bằng Tiếng Việt và English sẽ được hỏi lại')
            ->call('publish')
            ->assertSee('Đã xuất bản bản 3 cho Tiếng Việt và English.');
    });
});

it('lists each version\'s languages and says which of them it is still shown in', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    cnsetOpen($admin, fn (Testable $c) => $c->set('text.vi.title', 'Chỉ Việt')->call('publish')->assertHasNoErrors());
    cnsetOpen($admin, function (Testable $c): void {
        // English has no version of its own: the platform's row is still its words
        expect(cnsetVersions($c->html()))->toBe([
            'Bản 2 · Tiếng Việt · Nguyễn Văn An' => 'Đang dùng',
            'Bản 1 · Mặc định nền tảng' => 'Đang dùng cho English',
        ]);
        $c->set('text.vi.title', 'Cả hai')->set('text.en.title', 'Both')->call('publish')
            ->set('text.vi.title', 'Việt mới')->call('publish');
        expect(cnsetVersions($c->html()))->toBe([
            'Bản 4 · Tiếng Việt · Nguyễn Văn An' => 'Đang dùng',
            'Bản 3 · Tiếng Việt, English · Nguyễn Văn An' => 'Đang dùng cho English',
            'Bản 2 · Tiếng Việt · Nguyễn Văn An' => 'Đã thay',
            'Bản 1 · Mặc định nền tảng' => 'Đã thay',
        ]);
    });
});

it('names no language on the versions of a one-language website', function (): void {
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Một')->call('publish')->set('text.vi.title', 'Hai')->call('publish');
        expect(cnsetVersions($c->html()))->toBe([
            'Bản 3 · Nguyễn Văn An' => 'Đang dùng',
            'Bản 2 · Nguyễn Văn An' => 'Đã thay',
            'Bản 1 · Mặc định nền tảng' => 'Đã thay',
        ]);
    });
});

it('reads the languages\' current versions in the same queries, however many versions and languages', function (): void {
    cnsetEnglish();
    seedHomepage(1);
    $admin = cnsetAdmin(permissions: ['settings.manage', 'entries.view', 'entries.edit.any']);
    $publish = fn (array $byLocale) => app(Tenancy::class)->enter(1, function () use ($admin, $byLocale): void {
        test()->actingAs($admin);
        app(ConsentNotices::class)->publishAll($byLocale);
    });
    $count = fn (): int => cnsetOpen($admin, fn (Testable $c) => countQueries(fn () => $c->call('selectTab', 'vi')));
    $publish(['vi' => ['title' => 'A']]);
    $one = $count();
    foreach (range(1, 6) as $i) {
        $publish($i % 2 === 0 ? ['vi' => ['title' => 'B'.$i]] : ['en' => ['title' => 'C'.$i]]);
    }
    expect($count())->toBe($one);
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'ja'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
    });
    expect($count())->toBe($one);
});

it('tells only a member who handles billing to buy more AI words, anyone else whom to ask', function (array $extra, string $sentence): void {
    cnsetEnglish();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    aiWordsPlan(0);
    $member = cnsetAdmin(permissions: ['settings.manage', ...$extra]);
    cnsetOpen($member, function (Testable $c) use ($sentence): void {
        $c->call('selectTab', 'en')->assertSee($sentence)->assertSeeHtml('aria-describedby="cn-ai-why"');
    });
    // the same sentence when some words are left but fewer than the call sends
    cnsetAi();
    aiWordsPlan(2);
    cnsetOpen($member, fn (Testable $c) => $c->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en')->call('translate')
        ->assertSee($sentence));
})->with([
    'billing' => [['billing.manage'], 'bạn vẫn nhập tay bình thường, hoặc mua thêm từ AI để dịch tiếp.'],
    'no billing' => [[], 'Đã hết từ AI trong tháng này — bạn vẫn nhập tay bình thường. Cần dịch tiếp bằng AI thì nhờ người quản lý thanh toán của website mua thêm từ AI.'],
]);

/** The opening tag of the preview control, a link or the locked button. */
function cnsetPreview(string $html): string
{
    preg_match('~<(?:a|button)\s(?:[^>"]|"[^"]*")*wire:key="cn-preview(?:-locked)?"(?:[^>"]|"[^"]*")*>~', $html, $m);

    return $m[0] ?? '';
}

it('locks «Xem trước trên website» without a Home page in the open language, or without the right to preview it', function (): void {
    cnsetEnglish();
    $editor = cnsetAdmin(permissions: ['settings.manage', 'entries.view', 'entries.edit.any']);
    $settingsOnly = cnsetAdmin('Trần Thị Bích Ngọc');
    $locked = fn (string $html) => expect(cnsetPreview($html))->toStartWith('<button')
        ->toContain('type="button"')->toContain('aria-disabled="true"')->toContain('aria-describedby="cn-preview-why"')
        ->not->toContain('data-cn-preview')->not->toContain('href=')->not->toContain('click');
    $noHome = 'Chưa xem trước được: website chưa có Trang chủ bằng Tiếng Việt. Tạo bản Tiếng Việt của Trang chủ rồi xem trước.';
    $noRight = 'Chưa xem trước được: xem trước mở Trang chủ, mà nhóm quyền của bạn chưa được xem và sửa trang. Nhờ người quản lý thành viên thêm quyền; phần sửa câu chữ vẫn dùng bình thường.';

    // neither: the Home page line comes first
    cnsetOpen($settingsOnly, function (Testable $c) use ($locked, $noHome, $noRight): void {
        $c->assertSee($noHome)->assertDontSee($noRight);
        $locked($c->html());
    });
    seedHomepage(1);
    cnsetOpen($settingsOnly, function (Testable $c) use ($locked, $noRight): void {
        $c->assertSee($noRight);
        $locked($c->html());
    });
    cnsetOpen($editor, function (Testable $c) use ($locked): void {
        $c->assertDontSee('Chưa xem trước được');
        expect(cnsetPreview($c->html()))->toStartWith('<a ')->toContain('data-cn-preview')->toContain('target="_blank"')->not->toContain('aria-disabled');
        // the Home page has no English version
        $c->call('selectTab', 'en')->assertSee('website chưa có Trang chủ bằng English. Tạo bản English của Trang chủ rồi xem trước.');
        $locked($c->html());
    });
});

/** Switches $locale on or off for site 1, in the open website context. */
function cnsetLanguage(string $locale, bool $on): void
{
    SiteLocale::query()->updateOrCreate(['locale' => $locale], ['is_default' => false, 'enabled' => $on, 'is_public' => $on]);
    app(SiteLanguages::class)->forget();
}

it('says a language was switched off, not that its Home page is missing, as soon as the screen sees it', function (): void {
    cnsetEnglish();
    seedHomepage(1);
    cnsetOpen(cnsetAdmin(permissions: ['settings.manage', 'entries.view', 'entries.edit.any']), function (Testable $c): void {
        $c->call('selectTab', 'en')->assertDontSee('vừa bị tắt');
        cnsetLanguage('en', false);
        $c->call('selectTab', 'en')
            ->assertSee('English vừa bị tắt trên website nên chưa xem trước, chưa dịch được bản English. Bật lại English cho website rồi tải lại trang này.')
            ->assertDontSee('Chưa dịch được:')
            ->assertSee('Tải lại trang')
            ->assertDontSee('website chưa có Trang chủ')
            ->assertDontSeeHtml('cn-preview-why');
        $html = $c->html();
        expect(cnsetPreview($html))->toStartWith('<button')->toContain('aria-disabled="true"')->toContain('aria-describedby="cn-off-why"')
            ->and(substr_count($html, 'id="cn-off-why"'))->toBe(1);
        // the default language keeps its link
        $c->call('selectTab', 'vi')->assertDontSee('vừa bị tắt');
        expect(cnsetPreview($c->html()))->toStartWith('<a ');
    });
});

it('names in «Đã tải bản …» the version of the open language’s boxes, else the newest compared', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $ngoc = cnsetAdmin('Trần Thị Bích Ngọc');
    $binh = cnsetAdmin('Lê Văn Bình');
    cnsetOpen($me, function (Testable $c) use ($me, $ngoc, $binh): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi');
        cnsetMeanwhile($ngoc, $me, ['vi' => ['title' => 'Chữ của Ngọc']]);
        cnsetMeanwhile($binh, $me, ['en' => ['title' => 'By Binh']]);
        $c->call('publish')->call('reloadLatest')
            ->assertSee('Đã tải bản 2 của Trần Thị Bích Ngọc (')
            ->assertSee('chữ bản 2 hiện ngay dưới')
            ->assertSee('Bản 2 đang dùng (Trần Thị Bích Ngọc):')
            ->assertDontSee('Đã tải bản 3');
        // a tab with nothing compared names the newest compared one
        $c->call('selectTab', 'en')->assertSee('Đã tải bản 2 của Trần Thị Bích Ngọc (');
    });
});

it('follows the open tab when both languages are compared with different publishes', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $ngoc = cnsetAdmin('Trần Thị Bích Ngọc');
    $binh = cnsetAdmin('Lê Văn Bình');
    cnsetOpen($me, function (Testable $c) use ($me, $ngoc, $binh): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi')->set('text.en.title', 'My title');
        cnsetMeanwhile($ngoc, $me, ['vi' => ['title' => 'Chữ của Ngọc']]);
        cnsetMeanwhile($binh, $me, ['en' => ['title' => 'By Binh']]);
        $c->call('publish')->call('reloadLatest')
            ->assertSee('Đã tải bản 2 của Trần Thị Bích Ngọc (')
            ->call('selectTab', 'en')
            ->assertSee('Đã tải bản 3 của Lê Văn Bình (')
            ->assertSee('Bản 3 đang dùng (Lê Văn Bình):');
        // a publish not yet reloaded: neither the box nor the line may still say its version is in use, in
        // either language; that publish is named with its reload instead
        cnsetMeanwhile($ngoc, $me, ['en' => ['title' => 'Newer']]);
        foreach (['en', 'vi'] as $tab) {
            $c->call('selectTab', $tab)->assertDontSee('đang dùng (')->assertDontSee('Đã tải bản')->assertDontSeeHtml('cn-title-cmp')
                ->assertSet('conflict.version', '4')->assertSee('Tải lại bản mới nhất');
        }
        $c->call('reloadLatest')->assertSee('Đã tải bản 2 của')->call('selectTab', 'en')->assertSee('Đã tải bản 4 của');
    });
});

it('counts a language switched on after the screen opened in the confirmation, the result and the versions', function (): void {
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        cnsetLanguage('en', true);
        $c->set('text.vi.title', 'Chữ mới')
            ->assertSeeHtml('Khách xem bằng English giữ lựa chọn cũ.')
            ->assertDontSeeHtml('Mọi khách sẽ được hỏi lại về cookie')
            ->call('publish')
            ->assertSee('Đã xuất bản bản 2 cho Tiếng Việt.');
        expect(cnsetVersions($c->html()))->toBe([
            'Bản 2 · Tiếng Việt · Nguyễn Văn An' => 'Đang dùng',
            'Bản 1 · Mặc định nền tảng' => 'Đang dùng cho English',
        ]);
    });
});

it('lists a version a language is still shown, however old, beside the 10 newest', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        test()->actingAs($admin);
        app(ConsentNotices::class)->publishAll(['en' => ['title' => 'Once']]);
        foreach (range(1, 11) as $i) {
            app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'Bản '.$i]]);
        }
    });
    cnsetOpen($admin, function (Testable $c): void {
        $rows = cnsetVersions($c->html());
        expect($rows)->toHaveCount(11)
            ->and($rows['Bản 2 · English · Nguyễn Văn An'])->toBe('Đang dùng')
            ->and(array_key_last($rows))->toBe('Bản 2 · English · Nguyễn Văn An');
        $c->assertSee('1 bản cũ hơn vẫn được lưu làm bằng chứng.')->assertDontSee('Bản 3 · ')->assertDontSee('Bản 1 · Mặc định nền tảng');
    });
});

it('keeps the platform’s row while a language has no version of its own, past 10 versions', function (): void {
    cnsetEnglish();
    $admin = cnsetAdmin();
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        test()->actingAs($admin);
        foreach (range(1, 11) as $i) {
            app(ConsentNotices::class)->publishAll(['vi' => ['title' => 'Bản '.$i]]);
        }
    });
    cnsetOpen($admin, function (Testable $c): void {
        expect(cnsetVersions($c->html())['Bản 1 · Mặc định nền tảng'])->toBe('Đang dùng cho English');
    });
});

it('drops a comparison once the member takes the colleague’s words, typed or blank, and its line with the last one', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($other, fn (Testable $c) => $c->set('text.vi.accept', 'Nút cũ')->call('publish')->assertHasNoErrors());
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi')->set('text.vi.accept', 'Nút của tôi');
        cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Tiêu đề của Ngọc']]);   // accept left blank
        $c->call('publish')->call('reloadLatest')->assertSeeHtml('cn-title-cmp')->assertSeeHtml('cn-accept-cmp');
        $c->set('text.vi.title', 'Tiêu đề của Ngọc')
            ->assertDontSeeHtml('cn-title-cmp')->assertSeeHtml('cn-accept-cmp')->assertSee('Đã tải bản 3 của');
        $c->set('text.vi.accept', '')
            ->assertSet('compare', [])
            ->assertDontSeeHtml('cn-accept-cmp')
            ->assertDontSee('Đã tải bản');
    });
});

it('takes the compared words, version and author from one read, whatever is published meanwhile', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi');
        cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Ngọc v2']]);
        $c->call('publish');
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $me, $other): void {
            if ($armed && str_contains($query->sql, 'distinct on (locale)')) {
                $armed = false;   // right after the words were read
                cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Ngọc v3']]);
            }
        });
        $c->call('reloadLatest')
            ->assertSet('compare.vi.title.words', 'Ngọc v2')
            ->assertSet('compare.vi.title.version', '2')
            // the box would say «đang dùng» of a version already replaced: the newer publish is shown instead
            ->assertSet('conflict.version', '3')->assertSet('conflict.author', 'Trần Thị Bích Ngọc')
            ->assertSee('Tải lại bản mới nhất')->assertDontSee('Ngọc v2')
            ->assertSet('base.vi.title', '');   // its box was not on screen: the typed words do not stand on it
        expect($armed)->toBeFalse();

        $c->call('publish')->assertSet('conflict.version', '3');
        $c->call('reloadLatest')->assertSet('conflict', null)->assertSee('Ngọc v3');
    });
});

it('names the version whose words it loaded, not one published since', function (): void {
    $me = cnsetAdmin();
    $other = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $other): void {
        cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Ngọc v2']]);
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $me, $other): void {
            if ($armed && str_contains($query->sql, 'distinct on (locale)')) {
                $armed = false;
                cnsetMeanwhile($other, $me, ['vi' => ['title' => 'Ngọc v3']]);
            }
        });
        $c->call('reloadLatest')->assertSet('text.vi.title', 'Ngọc v2');
        expect($armed)->toBeFalse()
            ->and($c->get('done'))->toStartWith('Bản 2 · ')->toEndWith(' · Trần Thị Bích Ngọc');
        // the list below says what is published now
        $list = [
            'Bản 3 · Trần Thị Bích Ngọc' => 'Đang dùng',
            'Bản 2 · Trần Thị Bích Ngọc' => 'Đã thay',
            'Bản 1 · Mặc định nền tảng' => 'Đã thay',
        ];
        expect(cnsetVersions($c->html()))->toBe($list);

        $armed = true;   // the same while «Bỏ thay đổi» reads the words
        $c->call('discard');
        expect($armed)->toBeFalse()
            ->and(cnsetVersions($c->html()))->toBe(['Bản 4 · Trần Thị Bích Ngọc' => 'Đang dùng', ...$list, 'Bản 3 · Trần Thị Bích Ngọc' => 'Đã thay']);
    });
});

it('opens a language with a colleague\'s words never shown before it publishes over them', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $ngoc = cnsetAdmin('Trần Thị Bích Ngọc');
    $binh = cnsetAdmin('Lê Văn Bình');
    cnsetOpen($me, function (Testable $c) use ($me, $ngoc, $binh): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi')->set('text.en.title', 'My title');
        cnsetMeanwhile($ngoc, $me, ['vi' => ['title' => 'Ngọc v2']]);
        cnsetMeanwhile($binh, $me, ['en' => ['title' => 'Binh v3']]);
        $c->call('publish')->call('selectTab', 'en')->call('selectTab', 'vi')   // opened before the reload: does not count
            ->call('reloadLatest')->assertDispatched('cn-compared')->assertSeeHtml('id="cn-loaded"')->assertSet('tab', 'vi')->assertSee('Ngọc v2')->assertDontSee('Binh v3');
    });
    // the page opened again from the drafts, as when the answer above was lost: both are a conflict again
    cnsetOpen($me, function (Testable $c): void {
        $c->assertSet('conflict.version', '3')->assertSet('base.vi.title', '')->assertSet('base.en.title', '');
        $c->call('publish');
        expect(ConsentNotice::query()->count())->toBe(2);

        $c->call('reloadLatest')->assertDontSee('Binh v3');
        $c->call('publish')->assertDispatched('cn-compared')->assertSet('tab', 'en')->assertSet('done', '')->assertSee('Binh v3');
        expect(ConsentNotice::query()->count())->toBe(2);

        $c->call('publish')->assertSet('compare', []);
    });
    expect(cnsetWords())->toHaveCount(4)->and(implode(' ', cnsetWords()))->toContain('vi:4:Tiêu đề của tôi')->toContain('en:4:My title');
});

it('keeps a compared language settled in the draft once the member types on under the comparison', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $ngoc = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $ngoc): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi');
        cnsetMeanwhile($ngoc, $me, ['vi' => ['title' => 'Ngọc v2']]);
        $c->call('publish')->call('reloadLatest')->assertSee('Ngọc v2')->set('text.vi.title', 'Tiêu đề của tôi, sửa tiếp');
    });
    cnsetOpen($me, fn (Testable $c) => $c->assertSet('conflict', null)->assertSet('base.vi.title', 'Ngọc v2')->assertSet('text.vi.title', 'Tiêu đề của tôi, sửa tiếp'));
});

it('says plainly that publishing failed when a compared language not opened yet was switched off', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $binh = cnsetAdmin('Lê Văn Bình');
    cnsetOpen($me, function (Testable $c) use ($me, $binh): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi')->set('text.en.title', 'My title');
        cnsetMeanwhile($binh, $me, ['en' => ['title' => 'Binh v2']]);
        $c->call('publish')->call('reloadLatest');
        cnsetLanguage('en', false);
        $c->call('publish')->assertSet('tab', 'vi')->assertSee('Chưa xuất bản được lúc này')->assertSet('text.en.title', 'My title');
        expect(ConsentNotice::query()->count())->toBe(1);
    });
});

it('gives the focus to the line that says what was loaded, else the conflict, else the published line', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $ngoc = cnsetAdmin('Trần Thị Bích Ngọc');
    $focusable = static fn (Testable $c, string $id): int => preg_match('/<div\b(?=[^>]*\bid="'.$id.'")(?=[^>]*\btabindex="-1")/', $c->html());
    cnsetOpen($me, function (Testable $c) use ($me, $ngoc, $focusable): void {
        expect(preg_match('/x-on:cn-compared="[^"]*#cn-loaded[^"]*#cn-conflict[^"]*#cn-done[^"]*\.focus\(\)/', html_entity_decode($c->html())))->toBe(1);
        $c->set('text.vi.title', 'Tiêu đề của tôi');
        cnsetMeanwhile($ngoc, $me, ['vi' => ['title' => 'Ngọc v2']]);
        $c->call('publish');
        expect($focusable($c, 'cn-conflict'))->toBe(1);
        $c->call('reloadLatest');
        expect($focusable($c, 'cn-loaded'))->toBe(1);
        $c->call('publish');
        expect($focusable($c, 'cn-done'))->toBe(1);
    });
});

it('publishes at once after a too long field was put right in a language shown by the refusal', function (): void {
    cnsetEnglish();
    $me = cnsetAdmin();
    $ngoc = cnsetAdmin('Trần Thị Bích Ngọc');
    cnsetOpen($me, function (Testable $c) use ($me, $ngoc): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi')->call('selectTab', 'en');
        cnsetMeanwhile($ngoc, $me, ['vi' => ['title' => 'Ngọc v2']]);
        $c->call('publish')->set('text.vi.title', str_repeat('a', ConsentNoticeSettings::FIELDS['title'] + 1))->call('reloadLatest');
        $c->call('publish')->assertDispatched('cn-first-error')->assertSet('tab', 'vi')->assertSee('Ngọc v2');
        $c->set('text.vi.title', 'Tiêu đề ngắn')->call('publish')->assertSet('compare', []);
        expect($c->get('done'))->not->toBe('');
    });
});

it('drops the switched-off block once the language is on again', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Tiêu đề của tôi')->call('selectTab', 'en');
        cnsetLanguage('en', false);
        $c->call('translate')->assertSee('vừa bị tắt');
        cnsetLanguage('en', true);
        $c->set('text.en.title', 'My title')->assertDontSee('vừa bị tắt');
    });
});
