<?php

use App\Modules\Admin\Livewire\ConsentNoticeSettings;
use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Admin\Support\Ai\ConsentNoticeAiRun;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Storefront\Tracking\Consent\ConsentChoiceTally;
use App\Modules\Storefront\Tracking\Consent\ConsentNoticeDraft;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

function cnsetAdmin(string $name = 'Nguyễn Văn An'): User
{
    $admin = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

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

/** @return list<object> */
function cnsetRows(): array
{
    return DB::connection('pgsql_admin')->table('consent_notices')->where('site_id', 1)->orderBy('id')->get(['locale', 'version', 'text'])->all();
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
            ->assertSee('Đã xuất bản bản 2. Khách sẽ được hỏi lại từ lần ghé tiếp theo.')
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
            ->assertSet('published.vi.body', '');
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
            ->assertSee('Đã xuất bản bản 3.');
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

it('refuses before the call, sending nothing, when too few words are left or the language is already being translated', function (): void {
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
            ->assertSet('aiNote', 'AI đang tạm dừng — thử lại sau ít phút. Không trừ từ AI nào.');
        $running?->release();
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
    expect($many)->toBeLessThanOrEqual($one + 1)   // + the count of the older versions
        ->and($many)->toBeLessThanOrEqual(12);
});
