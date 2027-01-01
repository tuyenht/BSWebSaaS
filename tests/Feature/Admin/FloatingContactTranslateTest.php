<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\FloatingContactSettings;
use App\Modules\Admin\Support\Ai\ContactLabelsAiRun;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\FloatingContact;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Dịch» on «Nút liên hệ nổi»: the blank hover labels of the channels switched on, translated by the AI
 * from the default language into one other language or into every one, one call and one charge per
 * language. The labels go into the form as typing would: a label a member wrote is never replaced and
 * nothing is stored before «Lưu».
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
});

/** @param  list<string>  $permissions */
function fctrAdmin(array $permissions = ['settings.manage']): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'role-'.md5(implode(',', $permissions)), $permissions));

    return $admin->fresh() ?? $admin;
}

/** Vietnamese by default, with $others beside it. */
function fctrLanguages(string ...$others): void
{
    app(Tenancy::class)->enter(1, function () use ($others): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
        SiteLocale::query()->where('locale', '!=', 'vi')->update(['enabled' => false, 'is_public' => false]);
        foreach ($others as $locale) {
            SiteLocale::query()->updateOrCreate(['locale' => $locale], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        }
        app(SiteLanguages::class)->forget();
    });
}

/**
 * The website's saved setting: these channels, then the built-in ones left out, switched off.
 *
 * @param  array<string, array<string, string>>  $tips  channel → language → label, each switched on
 */
function fctrStore(array $tips): void
{
    $values = ['phone' => '0901234567', 'zalo' => '0901234567', 'email' => 'lienhe@a.test', 'c1' => '/lien-he'];
    $channels = [];
    foreach ($tips as $key => $labels) {
        $channels[] = ['key' => $key, 'on' => true, 'value' => $values[$key] ?? '', 'tips' => $labels, ...(str_starts_with($key, 'c') ? ['icon' => 'ri-global-line', 'name' => 'Báo giá'] : [])];
    }
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'floating_contact'], ['value' => ['enabled' => true, 'channels' => $channels]]));
}

/** @return array<string, mixed>|null */
function fctrStored(): ?array
{
    return app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'floating_contact')->first()?->value);
}

/** Runs $run in site 1 as $admin, with a Livewire test of the page. */
function fctrOpen(User $admin, Closure $run): mixed
{
    return app(Tenancy::class)->enter(1, function () use ($admin, $run): mixed {
        test()->actingAs($admin);

        return $run(Livewire::actingAs($admin)->test(FloatingContactSettings::class));
    });
}

/**
 * Turns the AI on with $words for the month and a translator that answers $answer (by default «T: »
 * before each text); every list of texts sent is kept in $GLOBALS['fctr_asked'].
 *
 * @param  (Closure(list<string>, int): array<string, mixed>)|null  $answer  the texts, and the call's number from 1
 */
function fctrAi(int $words = 1000, ?Closure $answer = null): void
{
    config([
        'ai.providers.anthropic.key' => 'test-placeholder-not-a-key',
        // the fake's answers are not checked and asked for again: one call per language
        'bs-ai.translate.repair' => false,
        // a test is one transaction, so a language's slot is let go at its end only
        'bs-ai.translate.concurrent' => 6,
        'bs-ai.translate.platform' => 7,
    ]);
    aiWordsPlan($words);
    $GLOBALS['fctr_asked'] = [];
    $answer ??= fn (array $texts): array => ['translations' => array_map(fn (string $t): string => 'T: '.$t, $texts)];
    TextTranslationAgent::fake(function (string $prompt) use ($answer): array {
        $texts = json_decode($prompt, true);
        $GLOBALS['fctr_asked'][] = $texts;

        return $answer($texts, count($GLOBALS['fctr_asked']));
    });
}

/** A press of the button as the page plays it: the run starts, then one request per language. */
function fctrPress(Testable $c, ?string $to = null): Testable
{
    $c->call('translateStart', $to);
    for ($i = 0; $i < 10 && $c->get('aiRun') !== null; $i++) {
        $c->call('translateNext');
    }

    return $c;
}

/** @return array<string, string> the labels of a channel in the form, by language */
function fctrTips(Testable $c, string $key): array
{
    foreach ($c->get('channels') as $row) {
        if ($row['key'] === $key) {
            return $row['tips'];
        }
    }
    throw new RuntimeException("no channel $key");
}

function fctrIndex(Testable $c, string $key): int
{
    return (int) array_search($key, array_column($c->get('channels'), 'key'), true);
}

/** The words charged to a customer, as the open transaction sees them or as committed outside one. */
function fctrUsed(int $tenant = 1): int
{
    return (int) DB::connection(DB::transactionLevel() > 0 ? null : 'pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', $tenant)->sum('words_used');
}

/** @return list<string> the recorded calls: website:status:error:words charged */
function fctrEvents(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->get(['site_id', 'status', 'error_code', 'units_charged'])
        ->map(fn (object $e): string => "{$e->site_id}:{$e->status}:{$e->error_code}:{$e->units_charged}")->all();
}

function fctrHolds(): int
{
    return DB::connection('pgsql_admin')->table('ai_usage_holds')->count();
}

/** The opening tag of the first element that carries $attribute. */
function fctrTag(string $html, string $attribute): string
{
    return preg_match('/<button\s(?:[^>"]|"[^"]*")*'.preg_quote($attribute, '/').'(?=[\s=>])(?:[^>"]|"[^"]*")*>/', $html, $m) === 1 ? $m[0] : '';
}

it('fills only the blank labels of the channels switched on, and stores nothing before «Lưu»', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay cho tôi'], 'zalo' => ['vi' => 'Nhắn Zalo', 'en' => 'My own words'], 'c1' => []]);
    fctrAi();
    $before = fctrStored();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        fctrPress($c->call('setLang', 'en'), 'en');
        expect(fctrTips($c, 'phone'))->toBe(['vi' => 'Gọi ngay cho tôi', 'en' => 'T: Gọi ngay cho tôi'])
            ->and(fctrTips($c, 'zalo'))->toEqual(['vi' => 'Nhắn Zalo', 'en' => 'My own words'])
            // no label of its own in the default language: the channel's name there is sent
            ->and(fctrTips($c, 'c1'))->toBe(['en' => 'T: Báo giá'])
            // switched off
            ->and(fctrTips($c, 'sms'))->toBe([]);
        $c->assertSet('toast', 'Đã dịch 2 nhãn — dùng 6 từ AI, còn 994 từ.')->assertSet('toastTone', 'success')
            ->assertSee('AI vừa dịch 2 nhãn — nên đọc lại')
            ->assertSee('Bản English được dịch tự động từ Tiếng Việt');
    });
    expect($GLOBALS['fctr_asked'])->toBe([['Gọi ngay cho tôi', 'Báo giá']])
        ->and(fctrUsed())->toBe(6)->and(fctrHolds())->toBe(0)->and(fctrEvents())->toBe(['1:ok::6'])
        ->and(fctrStored())->toBe($before);
});

it('puts in the platform’s own word, free of AI words, where the default language shows it too', function (): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => [], 'zalo' => ['vi' => 'Nhắn Zalo'], 'email' => ['en' => 'Write to us']]);
    fctrAi();
    app()->setLocale('en');   // the admin reads English: each label is still in its own language
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        fctrPress($c);
        expect(fctrTips($c, 'phone'))->toEqual(['en' => __('storefront.fc_phone', [], 'en'), 'ja' => __('storefront.fc_phone', [], 'ja')])
            ->and(fctrTips($c, 'email'))->toEqual(['en' => 'Write to us', 'ja' => __('storefront.fc_email', [], 'ja')])
            // only the AI's own words are marked for reading again
            ->and($c->get('aiLabels'))->toEqual(['en' => ['zalo' => 'T: Nhắn Zalo'], 'ja' => ['zalo' => 'T: Nhắn Zalo']]);
    });
    expect($GLOBALS['fctr_asked'])->toBe([['Nhắn Zalo'], ['Nhắn Zalo']])->and(fctrUsed())->toBe(4);
});

it('puts in the platform’s own words with no AI word left, sending nothing', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => []]);
    fctrAi(0);
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        expect(fctrTag($c->html(), 'data-fc-translate'))->not->toContain('aria-disabled="true"');
        fctrPress($c, 'en');
        expect(fctrTips($c, 'phone'))->toBe(['en' => __('storefront.fc_phone', [], 'en')]);
        $c->assertSet('toastTone', 'success');
    });
    expect($GLOBALS['fctr_asked'])->toBe([])->and(fctrUsed())->toBe(0);
});

it('asks the AI for a channel’s name in a language the platform has no words in', function (): void {
    fctrLanguages('ko');
    fctrStore(['phone' => []]);
    fctrAi();
    fctrOpen(fctrAdmin(), fn (Testable $c) => fctrPress($c, 'ko'));
    expect($GLOBALS['fctr_asked'])->toBe([[__('storefront.fc_phone', [], 'vi')]]);
});

it('does not send a label again whose translation was too long, until its text changes', function (): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => ['vi' => 'Gọi ngay'], 'zalo' => ['vi' => 'Nhắn Zalo cho tôi']]);
    fctrAi(answer: fn (array $texts): array => ['translations' => array_map(fn (string $t): string => $t === 'Nhắn Zalo cho tôi' ? str_repeat('long ', 9) : 'T: '.$t, $texts)]);
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        fctrPress($c);
        foreach (range(1, 4) as $ignored) {
            fctrPress($c);
            expect($c->get('toast'))->toContain('2 nhãn AI dịch ra dài quá 40 ký tự');
        }
        expect($GLOBALS['fctr_asked'])->toHaveCount(2)
            ->and(app(AiGateway::class)->pausedFor(AiTask::Translate, 1))->toBe(0)
            ->and(fctrTag($c->html(), 'data-fc-translate'))->toContain('aria-disabled="true"')->toContain('dài quá 40 ký tự');
        Cache::store()->flushLocks();   // a language's slot is let go when its request commits: here the test is one transaction
        // another label is filled: the one left out is still told
        $c->set('channels.'.fctrIndex($c, 'phone').'.tips.en', '');
        fctrPress($c);
        expect($c->get('toast'))->toContain('Đã dịch 1 nhãn')->toContain('2 nhãn AI dịch ra dài quá 40 ký tự');
        Cache::store()->flushLocks();
        $c->set('channels.'.fctrIndex($c, 'zalo').'.tips.vi', 'Nhắn Zalo');
        fctrPress($c);
        expect(fctrTips($c, 'zalo'))->toEqual(['vi' => 'Nhắn Zalo', 'en' => 'T: Nhắn Zalo', 'ja' => 'T: Nhắn Zalo']);
    });
    expect($GLOBALS['fctr_asked'])->toHaveCount(5);
});

it('runs every language of one press by itself, each with its own call, charge and record', function (): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => ['vi' => 'Gọi ngay'], 'zalo' => ['vi' => 'Nhắn Zalo', 'ja' => 'Zalo です']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        $c->assertSee('Dịch sang 2 ngôn ngữ')->assertSee('Dịch 2 bản còn thiếu');
        fctrPress($c);
        expect(fctrTips($c, 'zalo'))->toEqual(['vi' => 'Nhắn Zalo', 'ja' => 'Zalo です', 'en' => 'T: Nhắn Zalo'])
            ->and(array_keys(fctrTips($c, 'phone')))->toEqualCanonicalizing(['vi', 'en', 'ja']);
        $c->assertSet('toast', 'Đã dịch 3 nhãn — dùng 6 từ AI, còn 994 từ.')->assertDontSee('bản còn thiếu');
    });
    expect($GLOBALS['fctr_asked'])->toHaveCount(2)->and(fctrUsed())->toBe(6)->and(fctrHolds())->toBe(0)
        ->and(fctrEvents())->toEqualCanonicalizing(['1:ok::4', '1:ok::2']);
});

it('sends nothing when fewer words are left than every language of the press needs together', function (): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => ['vi' => 'Gọi ngay cho tôi']]);
    fctrAi(7);   // one language takes 4, both take 8
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        expect(fctrTag($c->html(), 'data-fc-translate'))->toContain('aria-disabled="true"');
        fctrPress($c);
        $c->assertSet('aiRun', null)->assertSet('toast', 'Cần 8 từ AI nhưng tháng này chỉ còn 7 từ — chưa trừ từ nào.')->assertSet('toastTone', 'error');
        expect($GLOBALS['fctr_asked'])->toBe([])->and(fctrTips($c, 'phone'))->toBe(['vi' => 'Gọi ngay cho tôi']);
        // one language alone fits
        fctrPress($c, 'en');
        expect(fctrTips($c, 'phone'))->toHaveKey('en');
    });
    expect(fctrUsed())->toBe(4);
});

it('reads the words left again when a run starts, not as the page was opened', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay cho tôi']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        aiWordsPlan(3);
        fctrPress($c, 'en');
        $c->assertSet('toastTone', 'error');
    });
    expect($GLOBALS['fctr_asked'])->toBe([])->and(fctrUsed())->toBe(0);
});

it('keeps the languages already done when the next one fails, says which, and sends no further one', function (): void {
    fctrLanguages('en', 'ja', 'zh');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi(answer: fn (array $texts, int $call): array => ['translations' => $call === 1 ? ['Done'] : []]);
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        $first = $c->call('translateStart')->get('aiRun')['todo'][0];
        while ($c->get('aiRun') !== null) {
            $c->call('translateNext');
        }
        expect(fctrTips($c, 'phone'))->toEqual(['vi' => 'Gọi ngay', $first => 'Done']);
        $c->assertSet('toastTone', 'error');
        expect($c->get('toast'))->toContain('Đã dịch 1 nhãn của bản ')->toContain('dùng 2 từ AI, còn 998 từ')
            ->toContain('Chưa xong bản ')->toContain('Chưa dịch được lúc này');
    });
    expect(fctrUsed())->toBe(2)->and(fctrHolds())->toBe(0)->and(fctrEvents()[0])->toBe('1:ok::2')
        ->and(array_filter(fctrEvents(), fn (string $e): bool => str_contains($e, ':ok:')))->toHaveCount(1);
});

it('charges only the labels that came back, and leaves blank one longer than its field', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay'], 'zalo' => ['vi' => 'Nhắn Zalo cho tôi'], 'email' => ['vi' => 'Gửi thư']]);
    fctrAi(answer: fn (array $texts): array => ['translations' => ["  <b>Call</b>\n now ", str_repeat('long ', 9), '']]);
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        fctrPress($c, 'en');
        expect(fctrTips($c, 'phone')['en'])->toBe('Call now')->and(fctrTips($c, 'zalo'))->not->toHaveKey('en')->and(fctrTips($c, 'email'))->not->toHaveKey('en');
        expect($c->get('toast'))->toContain('Đã dịch 1 nhãn — dùng 2 từ AI')
            ->toContain('Còn 1 nhãn AI chưa dịch được')->toContain('1 nhãn AI dịch ra dài quá 40 ký tự');
    });
    expect(fctrUsed())->toBe(2)->and(fctrEvents())->toBe(['1:ok::2']);
});

it('charges nothing for a call that brings nothing back, and lets its hold go', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi(answer: fn (array $texts): array => ['translations' => []]);
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        fctrPress($c, 'en');
        $c->assertSet('toastTone', 'error');
        expect(fctrTips($c, 'phone'))->toBe(['vi' => 'Gọi ngay'])->and($c->get('aiLabels'))->toBe([]);
    });
    expect(fctrUsed())->toBe(0)->and(fctrHolds())->toBe(0)->and(fctrEvents())->toBe(['1:failed:no_answer:0']);
});

it('takes the charge back when the request that held it is rolled back', function (): void {
    fctrLanguages('en');
    fctrAi();
    $admin = fctrAdmin();
    try {
        app(Tenancy::class)->enter(1, function () use ($admin): void {
            test()->actingAs($admin);
            $result = app(ContactLabelsAiRun::class)->run(['phone' => 'Gọi ngay'], 'vi', 'en');
            expect($result['texts'])->toBe(['phone' => 'T: Gọi ngay'])->and($result['words'])->toBe(2);
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('rolled back');
    }
    expect(fctrUsed())->toBe(0);
});

it('refuses while the same language is being translated for the website, sending nothing', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        $running = app(AiGateway::class)->acquire(AiTask::Translate, 1, 'floating-contact:en');
        fctrPress($c, 'en');
        $running?->release();
        expect($c->get('toast'))->toContain('Hệ thống đang bận nên chưa dịch được');
    });
    expect($GLOBALS['fctr_asked'])->toBe([])->and(fctrUsed())->toBe(0)->and(fctrEvents())->toBe([]);
});

it('sends nothing a second time once every label is filled', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        fctrPress($c, 'en');
        fctrPress($c, 'en');
        $c->assertSet('toast', 'Mọi nhãn đã có bản dịch — không tốn từ AI nào')->assertSet('toastTone', 'info')
            ->call('translateNext');
    });
    expect($GLOBALS['fctr_asked'])->toHaveCount(1)->and(fctrUsed())->toBe(2);
});

it('never replaces a label typed while the run was under way', function (): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        $c->call('translateStart')->call('translateNext');
        $next = $c->get('aiRun')['todo'][0];
        $c->set('channels.'.fctrIndex($c, 'phone').'.tips.'.$next, 'Typed by hand')->call('translateNext');
        expect(fctrTips($c, 'phone')[$next])->toBe('Typed by hand');
    });
    expect($GLOBALS['fctr_asked'])->toHaveCount(1);
});

it('drops the «AI vừa dịch» mark of a label the member edits, and every mark on a save', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay'], 'zalo' => ['vi' => 'Nhắn Zalo']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        fctrPress($c->call('setLang', 'en'), 'en');
        $c->assertSee('AI vừa dịch 2 nhãn');
        $field = 'channels.'.fctrIndex($c, 'phone').'.tips.en';
        $c->set($field, 'Call us')->assertSee('AI vừa dịch 1 nhãn')
            // typed back the same: it is the member's now
            ->set($field, 'T: Gọi ngay')->assertSee('AI vừa dịch 1 nhãn')
            ->call('save')->assertHasNoErrors()->assertSet('aiLabels', [])->assertDontSee('AI vừa dịch');
    });
    expect(fctrStored()['channels'][0]['tips'])->toEqual(['vi' => 'Gọi ngay', 'en' => 'T: Gọi ngay']);
});

it('counts the labels as unsaved changes, and one return to the saved setting takes them back and ends a run', function (): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        $c->assertViewHas('changes', 0)->call('translateStart')->call('translateNext')->assertViewHas('changes', 1)
            ->call('resetChanges')->assertViewHas('changes', 0)->assertSet('aiLabels', [])->assertSet('aiRun', null)
            ->call('translateNext');
        expect(fctrTips($c, 'phone'))->toBe(['vi' => 'Gọi ngay']);
    });
    expect($GLOBALS['fctr_asked'])->toHaveCount(1);
});

it('refuses a language the website does not have, its default one, or anything but a language', function (mixed $to): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), fn (Testable $c) => $c->call('translateStart', $to)->assertSet('aiRun', null)
        ->assertSet('toast', 'Không dịch được sang ngôn ngữ này — tải lại trang rồi thử lại.'));
    expect($GLOBALS['fctr_asked'])->toBe([]);
})->with(['another language' => 'fr', 'the default' => 'vi', 'a list' => [['en']], 'a number' => 1]);

it('leaves out a language switched off since the run started, and does the others', function (): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        [$gone, $stays] = $c->call('translateStart')->get('aiRun')['todo'];
        SiteLocale::query()->where('locale', $gone)->update(['enabled' => false, 'is_public' => false]);
        app(SiteLanguages::class)->forget();
        $c->call('translateNext')->call('translateNext')->assertSet('aiRun', null);
        expect(fctrTips($c, 'phone'))->toEqual(['vi' => 'Gọi ngay', $stays => 'T: Gọi ngay'])
            ->and($c->get('toast'))->toContain('Chưa xong bản ');
    });
    expect($GLOBALS['fctr_asked'])->toHaveCount(1);
});

it('ends the run for a language that became the default one since it started', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        $c->call('translateStart', 'en');
        SiteLocale::query()->where('locale', 'vi')->update(['is_default' => false]);
        SiteLocale::query()->where('locale', 'en')->update(['is_default' => true]);
        app(SiteLanguages::class)->forget();
        $c->call('translateNext')->assertSet('aiRun', null);
        expect(fctrTips($c, 'phone'))->toBe(['vi' => 'Gọi ngay'])->and($c->get('toast'))->toContain('Chưa xong bản ');
    });
    expect($GLOBALS['fctr_asked'])->toBe([])->and(fctrUsed())->toBe(0);
});

it('keeps the languages done and sends nothing more once the AI is off or its words are gone', function (Closure $stop): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c) use ($stop): void {
        [$first] = $c->call('translateStart')->get('aiRun')['todo'];
        $c->call('translateNext');
        $stop();
        $c->call('translateNext')->assertSet('aiRun', null);
        expect(fctrTips($c, 'phone'))->toEqual(['vi' => 'Gọi ngay', $first => 'T: Gọi ngay'])
            ->and($c->get('toast'))->toContain('Đã dịch 1 nhãn')->toContain('Chưa xong bản ');
    });
    expect($GLOBALS['fctr_asked'])->toHaveCount(1)->and(fctrUsed())->toBe(2);
})->with([
    'off' => [fn () => config(['ai.providers.anthropic.key' => null])],
    'no words left' => [fn () => aiWordsPlan(2)],
]);

it('goes on after a language whose answers are all unusable, and counts every label left blank', function (): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => ['vi' => 'Gọi ngay'], 'zalo' => ['vi' => 'Nhắn Zalo']]);
    fctrAi(1000, fn (array $texts, int $call): array => ['translations' => $call === 1
        ? [str_repeat('dài ', FloatingContact::MAX_LABEL), '<b></b>']
        : array_map(fn (string $t): string => 'T: '.$t, $texts)]);
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        [, $second] = $c->call('translateStart')->get('aiRun')['todo'];
        $c->call('translateNext')->call('translateNext')->assertSet('aiRun', null);
        expect(fctrTips($c, 'phone'))->toEqual(['vi' => 'Gọi ngay', $second => 'T: Gọi ngay'])
            ->and($c->get('toast'))->toContain('1 nhãn AI dịch ra dài quá')->toContain('Còn 1 nhãn AI chưa dịch được');
    });
    expect($GLOBALS['fctr_asked'])->toHaveCount(2)->and(fctrUsed())->toBe(4);
});

it('reads the words again on a press, so words bought meanwhile count at once', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi(0);
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        expect(fctrTag($c->html(), 'data-fc-translate'))->toContain('aria-disabled="true"');
        aiWordsPlan(1000);
        fctrPress($c, 'en');
        expect(fctrTips($c, 'phone'))->toEqual(['vi' => 'Gọi ngay', 'en' => 'T: Gọi ngay']);
    });
});

it('sends nothing while a label of the default language is over its length', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay'], 'zalo' => ['vi' => 'Nhắn Zalo']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        $c->set('channels.'.fctrIndex($c, 'phone').'.tips.vi', str_repeat('gọi ', FloatingContact::MAX_LABEL));
        fctrPress($c, 'en');
        expect($c->get('toast'))->toContain('có nhãn quá dài');
    });
    expect($GLOBALS['fctr_asked'])->toBe([])->and(fctrUsed())->toBe(0);
});

it('takes rows of any shape sent by the browser without sending an unknown channel', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        $c->set('channels', [['key' => 'phone', 'on' => true, 'tips' => 'x'], 'a string', ['key' => 'nope', 'on' => true, 'tips' => []], ['key' => ['zalo'], 'on' => true]]);
        fctrPress($c, 'en');
        expect(data_get($c->get('channels'), '0.tips'))->toBe(['en' => __('storefront.fc_phone', [], 'en')]);
    });
    expect($GLOBALS['fctr_asked'])->toBe([]);
});

it('keeps what the run decides on out of the browser’s reach', function (string $property): void {
    fctrLanguages('en');
    fctrOpen(fctrAdmin(), fn (Testable $c) => $c->set($property, []));
})->with(['aiRun', 'aiWords', 'aiLabels', 'aiLong'])->throws(CannotUpdateLockedPropertyException::class);

it('has no public action besides the two of the run', function (string $method): void {
    fctrLanguages('en');
    fctrOpen(fctrAdmin(), fn (Testable $c) => $c->call($method));
})->with(['aiFill', 'aiTell', 'aiPlan', 'aiAsk'])->throws(MethodNotFoundException::class);

it('draws the buttons off with the reason while the AI is off, and a press sends nothing', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    config(['ai.providers.anthropic.key' => null]);
    TextTranslationAgent::fake()->preventStrayPrompts();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        expect(fctrTag($c->html(), 'data-fc-translate'))->toContain('aria-disabled="true"')->toContain('Dịch bằng AI chưa được bật');
        $c->assertDontSeeHtml('lb-ai-q')->assertSet('aiWords', null);
        fctrPress($c, 'en');
        $c->assertSet('toast', 'Dịch bằng AI chưa được bật cho hệ thống — liên hệ bộ phận hỗ trợ.');
    });
    expect(fctrUsed())->toBe(0);
});

it('says the words are used up, and whom to ask when the member may not buy more', function (array $extra, string $note, string $title): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi(0);
    fctrOpen(fctrAdmin(['settings.manage', ...$extra]), function (Testable $c) use ($note, $title): void {
        $c->assertSee($note);
        expect(fctrTag($c->html(), 'data-fc-translate'))->toContain('aria-disabled="true"')->toContain($title);
        fctrPress($c, 'en');
        $c->assertSet('toast', $title);
    });
    expect($GLOBALS['fctr_asked'])->toBe([])->and(fctrUsed())->toBe(0);
})->with([
    'may not buy' => [[], 'nhờ người quản lý thanh toán của website mua thêm từ AI', 'Đã dùng hết từ AI tháng này — nhờ người quản lý thanh toán của website mua thêm từ AI.'],
    'may buy' => [['billing.manage'], 'hoặc mua thêm từ AI để dịch tiếp', 'Đã hết từ AI tháng này — mua thêm từ AI hoặc nâng gói để dịch tiếp'],
]);

it('says why while the AI is paused after repeated failures', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    foreach (range(1, 5) as $ignored) {
        app(AiGateway::class)->failed(AiTask::Translate, 1);
    }
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        expect(fctrTag($c->html(), 'data-fc-translate'))->toContain('AI đang tạm dừng');
        fctrPress($c, 'en');
    });
    expect($GLOBALS['fctr_asked'])->toBe([]);
});

it('needs settings.manage at each step', function (string $method): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    $viewer = fctrAdmin(['entries.view']);
    fctrOpen(fctrAdmin(), function (Testable $c) use ($viewer, $method): void {
        $c->call('translateStart', 'en');
        test()->actingAs($viewer);
        $c->call($method)->assertForbidden();
    });
    expect($GLOBALS['fctr_asked'])->toBe([]);
})->with(['translateStart', 'translateNext']);

it('refuses a support session, sending nothing', function (string $method): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    $admin = fctrAdmin();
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
    fctrOpen($admin, fn (Testable $c) => $c->call($method)->assertForbidden());
    expect($GLOBALS['fctr_asked'])->toBe([])->and(fctrUsed())->toBe(0);
})->with(['translateStart', 'translateNext']);

it('leaves another website’s words and labels untouched', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    app(Tenancy::class)->enter(2, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'floating_contact', 'value' => ['channels' => [['key' => 'phone', 'on' => true, 'value' => '', 'tips' => ['vi' => 'Của trang hai']]]]]));
    fctrAi();
    fctrOpen(fctrAdmin(), fn (Testable $c) => fctrPress($c, 'en')->call('save')->assertHasNoErrors());
    $other = app(Tenancy::class)->enter(2, fn () => SiteSetting::query()->where('key', 'floating_contact')->first()?->value);
    expect($other['channels'][0]['tips'])->toBe(['vi' => 'Của trang hai'])
        ->and(fctrUsed(2))->toBe(0)->and(fctrUsed())->toBe(2)
        ->and(json_encode($GLOBALS['fctr_asked'], JSON_UNESCAPED_UNICODE))->not->toContain('Của trang hai');
});

it('draws no button on a website in one language', function (): void {
    fctrLanguages();
    fctrAi();
    fctrOpen(fctrAdmin(), function (Testable $c): void {
        $c->assertDontSeeHtml('data-fc-translate')->assertSet('aiWords', null)->call('translateStart')->assertSet('aiRun', null)->assertSet('toast', '');
    });
    expect($GLOBALS['fctr_asked'])->toBe([]);
});

it('reads the month’s words once, as the page opens, however often the page is drawn again', function (): void {
    fctrLanguages('en', 'ja');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        $reads += str_contains($query->sql, 'ai_usage') ? 1 : 0;
    });
    fctrOpen(fctrAdmin(), function (Testable $c) use (&$reads): void {
        $opening = $reads;
        expect($opening)->toBeGreaterThan(0);
        $c->call('setLang', 'en')->call('toggleChannel', 'zalo');
        expect($reads)->toBe($opening);
    });
});

it('locks the label fields while a run writes into the form', function (): void {
    fctrLanguages('en');
    fctrStore(['phone' => ['vi' => 'Gọi ngay']]);
    fctrAi();
    fctrOpen(fctrAdmin(), fn (Testable $c) => $c->assertSeeHtml('wire:loading.attr="readonly" wire:target="translateStart,translateNext"'));
});
