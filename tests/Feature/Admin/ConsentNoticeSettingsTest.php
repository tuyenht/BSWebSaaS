<?php

use App\Modules\Admin\Livewire\ConsentNoticeSettings;
use App\Modules\Admin\Livewire\IntegrationsSettings;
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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
            ->assertSee('Xuất bản bản 2')
            ->assertSeeHtml('role="tablist"')
            ->assertSee('English');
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
        $c->set('text.vi.title', 'Website dùng cookie')->call('publish')
            ->assertHasNoErrors()
            ->assertSee('Đã xuất bản bản 2. Khách sẽ được hỏi lại từ lần ghé tiếp theo.')
            ->assertSee('Bản 2 · ')
            ->assertSee('Nguyễn Văn An')
            ->assertSee('Đang dùng')
            ->assertSee('Bản 1 · Mặc định nền tảng')
            ->assertSee('Xuất bản bản 3');
        expect(app(ConsentNoticeDraft::class)->get('vi'))->toBeNull();
    });
    $rows = cnsetRows();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->locale)->toBe('vi')
        ->and($rows[0]->version)->toBe('2')
        ->and(json_decode($rows[0]->text, true)['title'])->toBe('Website dùng cookie');
});

it('publishes every language when none changed', function (): void {
    cnsetEnglish();
    cnsetOpen(cnsetAdmin(), fn (Testable $c) => $c->call('publish')->assertHasNoErrors());
    expect(array_map(fn (object $r): string => $r->locale.':'.$r->version, cnsetRows()))->toBe(['vi:2', 'en:2']);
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
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    TextTranslationAgent::fake(fn (string $prompt): array => ['translations' => array_map(fn (string $t): string => 'EN: '.$t, json_decode($prompt, true))]);
    aiWordsPlan(1000);
    cnsetOpen(cnsetAdmin(), function (Testable $c): void {
        $c->set('text.vi.title', 'Website dùng cookie')
            ->set('text.vi.accept', 'Đồng ý')
            ->call('selectTab', 'en')
            ->set('text.en.accept', 'OK');
        $c->assertSee('Dịch từ Tiếng Việt (AI)')
            ->call('translate')
            ->assertSet('text.en.title', 'EN: Website dùng cookie')
            ->assertSet('text.en.accept', 'OK');
        expect(app(ConsentNoticeDraft::class)->get('en'))->toMatchArray(['title' => 'EN: Website dùng cookie']);
    });
    expect((int) DB::table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used'))->toBeGreaterThan(0)
        ->and(cnsetRows())->toBe([]);   // nothing published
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
