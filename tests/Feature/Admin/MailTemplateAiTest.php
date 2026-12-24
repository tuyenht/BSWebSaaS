<?php

use App\Modules\Admin\Livewire\EmailTemplates;
use App\Modules\Admin\Models\MailTemplate;
use App\Modules\Admin\Support\Ai\MailTemplateAiRun;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Mail\MailTemplateDefaults;
use App\Modules\Admin\Support\Mail\MailTemplateStore;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The AI buttons of «Mẫu thư»: a mail the website worded in its default language only is translated into
 * the languages it has no copy in. Only missing copies are filled, the source words sent are charged
 * once per copy written, and a translation that lost a variable or a link is not kept nor charged.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate site_settings, site_modules, platform_mail_templates restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    foreach (['contacts', 'users'] as $module) {
        DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => $module, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    foreach (['en', 'ja'] as $locale) {
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
});

const MT_AI_SUBJECT = 'Cảm ơn {customer_name}';                                                        // 3 words

const MT_AI_BODY = '<p>Chào {customer_name}, xem <a href="https://example.com/a">trang này</a></p>';

/** @param list<string> $permissions */
function mtAiMember(array $permissions = ['settings.manage']): User
{
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'role-'.md5(implode(',', $permissions)), $permissions));

    return $member->fresh();
}

/** «EN: » before the words of a text, its markup kept. */
function mtAiAnswer(string $text): string
{
    return (string) preg_replace('/^(<p>)?/', '$1EN: ', $text, 1);
}

/**
 * Turns the AI on with $words for the month; every list of texts sent is kept in $GLOBALS['mt_ai_asked'].
 *
 * @param  (Closure(list<string>): list<string>)|null  $answer
 */
function mtAiOn(int $words = 1000, ?Closure $answer = null): void
{
    // no second call for an answer the lint blocks: one part is one call here
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.translate.repair' => false]);
    aiWordsPlan($words);
    $GLOBALS['mt_ai_asked'] = [];
    $answer ??= fn (array $texts): array => array_map(mtAiAnswer(...), $texts);
    TextTranslationAgent::fake(function (string $prompt) use ($answer): array {
        $texts = json_decode($prompt, true);
        $GLOBALS['mt_ai_asked'][] = $texts;

        return ['translations' => $answer($texts)];
    });
}

/** Runs $run in site 1, in one transaction as a request is, with the «Mẫu thư» tab open for a member who may edit it. */
function mtAiOpen(Closure $run, ?User $member = null): void
{
    $member ??= mtAiMember();
    app(Tenancy::class)->enter(1, fn () => $run(Livewire::actingAs($member)->test(EmailTemplates::class)));
}

function mtAiPut(string $key = 'contact', string $locale = 'vi', string $subject = MT_AI_SUBJECT, string $body = MT_AI_BODY): void
{
    app(MailTemplateStore::class)->put($key, $locale, $subject, $body);
}

function mtAiReturned(Testable $c): mixed
{
    return $c->effects['returns'][0] ?? null;
}

function mtAiCopy(string $key, string $locale): ?MailTemplate
{
    return MailTemplate::query()->where('template_key', $key)->where('locale', $locale)->first();
}

/** The ledger as the open transaction sees it. */
function mtAiBook(): Connection
{
    return DB::connection(DB::transactionLevel() > 0 ? null : 'pgsql_admin');
}

function mtAiUsed(): int
{
    return (int) mtAiBook()->table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used');
}

/** @return list<array<string, mixed>> */
function mtAiEvents(): array
{
    return mtAiBook()->table('ai_usage_events')->orderBy('id')->get(['status', 'error_code', 'units_charged'])
        ->map(fn (object $row): array => (array) $row)->all();
}

function mtAiSays(string $line, string $key = 'contact', string $lang = 'en'): string
{
    return __('admin.'.$line, ['name' => __('admin.mt_n_'.$key), 'lang' => Locales::label($lang)]);
}

it('translates the copies a worded mail lacks, charging the words of each one once', function (): void {
    mtAiOn();
    $member = mtAiMember();
    $plan = [];
    mtAiOpen(function (Testable $c) use (&$plan): void {
        mtAiPut();
        $c->call('$refresh')->assertSee('Dịch 1 mẫu còn thiếu');
        $plan = mtAiReturned($c->call('aiPlan'));
    }, $member);
    expect($plan['ok'])->toBeTrue()
        ->and($plan['jobs'])->toBe([['key' => 'contact', 'lang' => 'en'], ['key' => 'contact', 'lang' => 'ja']])
        ->and($plan['words'])->toBeGreaterThan(0)->and($GLOBALS['mt_ai_asked'])->toBe([])->and(mtAiUsed())->toBe(0);

    // each part is a request of its own: the next one runs once this one committed
    $charged = 0;
    foreach ($plan['jobs'] as $job) {
        mtAiOpen(function (Testable $c) use ($job, &$charged): void {
            $part = mtAiReturned($c->call('aiPart', $job['key'], $job['lang']));
            expect($part)->toMatchArray(['ok' => true, 'message' => ''])->and($part['words'])->toBeGreaterThan(0);
            $charged += $part['words'];
            expect(mtAiUsed())->toBe($charged)->and($part['left'])->toBe(1000 - $charged);
        }, $member);
    }
    expect($charged)->toBe($plan['words'])
        ->and($GLOBALS['mt_ai_asked'])->toHaveCount(2)
        ->and(array_column(mtAiEvents(), 'status'))->toBe(['ok', 'ok']);

    mtAiOpen(function (Testable $c) use ($charged): void {
        expect(mtAiCopy('contact', 'en')->subject)->toBe('EN: '.MT_AI_SUBJECT)
            ->and(mtAiCopy('contact', 'en')->body)->toContain('EN: ')->toContain('{customer_name}')->toContain('href="https://example.com/a"')
            ->and(mtAiCopy('contact', 'ja'))->not->toBeNull()
            ->and(mtAiCopy('contact', 'vi')->subject)->toBe(MT_AI_SUBJECT);
        // the same part again: the copy exists, so nothing is sent nor charged
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'words' => 0])
            ->and($GLOBALS['mt_ai_asked'])->toHaveCount(2)->and(mtAiUsed())->toBe($charged);
        $c->call('aiShow')->assertSee('Mọi mẫu đã có bản dịch');
    }, $member);
});

it('counts no mail nobody edited, which ships in each language, and sends only the field that was edited', function (): void {
    mtAiOn();
    mtAiOpen(function (Testable $c): void {
        $c->assertSee('Mọi mẫu đã có bản dịch');
        expect(mtAiReturned($c->call('aiPlan')))->toMatchArray(['ok' => false, 'jobs' => [], 'words' => 0]);

        $vi = app(MailTemplateDefaults::class)->for('contact', 'vi');
        $en = app(MailTemplateDefaults::class)->for('contact', 'en');
        mtAiPut(body: $vi['body']);
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['ok'])->toBeTrue()
            ->and($GLOBALS['mt_ai_asked'])->toBe([[MT_AI_SUBJECT]])
            ->and(mtAiCopy('contact', 'en')->subject)->toBe('EN: '.MT_AI_SUBJECT)
            ->and(strip_tags(mtAiCopy('contact', 'en')->body))->toBe(strip_tags($en['body']));

        // saved without a change: the shipped wording is kept as the copy, without the AI
        $used = mtAiUsed();
        $invite = app(MailTemplateDefaults::class)->for('team_invite', 'vi');
        mtAiPut('team_invite', 'vi', $invite['subject'], $invite['body']);
        expect(mtAiReturned($c->call('aiPart', 'team_invite', 'en')))->toMatchArray(['ok' => true, 'words' => 0])
            ->and(mtAiCopy('team_invite', 'en')->subject)->toBe(app(MailTemplateDefaults::class)->for('team_invite', 'en')['subject'])
            ->and($GLOBALS['mt_ai_asked'])->toHaveCount(1)->and(mtAiUsed())->toBe($used);
    });
});

it('never replaces a copy someone wrote, before the run or while the AI works', function (): void {
    mtAiOn(answer: function (array $texts): array {
        mtAiPut('contact', 'en', 'Written by hand', '<p>By hand</p>');

        return array_map(mtAiAnswer(...), $texts);
    });
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        mtAiPut('contact', 'ja', '手書き', '<p>手書き</p>');
        expect(mtAiReturned($c->call('aiPlan'))['jobs'])->toBe([['key' => 'contact', 'lang' => 'en']])
            ->and(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'stop' => false, 'message' => mtAiSays('mt_ai_changed'), 'words' => 0])
            ->and(mtAiCopy('contact', 'en')->subject)->toBe('Written by hand')
            ->and(mtAiCopy('contact', 'ja')->subject)->toBe('手書き')
            ->and(mtAiUsed())->toBe(0)
            ->and(mtAiEvents())->toBe([['status' => 'skipped', 'error_code' => 'refused', 'units_charged' => 0]])
            ->and(mtAiBook()->table('ai_usage_holds')->count())->toBe(0);
    });
});

it('keeps no translation of a source edited or put back while the AI worked', function (Closure $meanwhile): void {
    mtAiOn(answer: function (array $texts) use ($meanwhile): array {
        $meanwhile();

        return array_map(mtAiAnswer(...), $texts);
    });
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'message' => mtAiSays('mt_ai_changed'), 'words' => 0])
            ->and(mtAiCopy('contact', 'en'))->toBeNull()->and(mtAiUsed())->toBe(0);
    });
})->with([
    'edited' => [fn () => mtAiPut(subject: 'Lời khác')],
    'put back' => [fn () => app(MailTemplateStore::class)->forget('contact')],
]);

it('keeps and charges nothing when the translation lost a variable, a link or its words, and names the template', function (Closure $answer): void {
    mtAiOn(answer: $answer);
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'stop' => false, 'message' => mtAiSays('mt_ai_lost'), 'words' => 0])
            ->and(mtAiCopy('contact', 'en'))->toBeNull()
            ->and(mtAiUsed())->toBe(0)
            ->and(mtAiEvents())->toBe([['status' => 'skipped', 'error_code' => 'markup', 'units_charged' => 0]])
            ->and(mtAiBook()->table('ai_usage_holds')->count())->toBe(0);
    });
})->with([
    'variable of the subject' => [fn (array $t): array => ['Thank you', mtAiAnswer($t[1])]],
    'variable renamed in the body' => [fn (array $t): array => [mtAiAnswer($t[0]), str_replace('{customer_name}', '{ten_khach}', $t[1])]],
    'link dropped' => [fn (array $t): array => [mtAiAnswer($t[0]), '<p>Hello {customer_name}, see this page</p>']],
    'subject over its length' => [fn (array $t): array => [$t[0].str_repeat(' long', 60), mtAiAnswer($t[1])]],
]);

it('charges nothing when the AI brings nothing back, lets the words go and counts toward the pause', function (): void {
    mtAiOn(answer: fn (array $texts): array => []);
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'stop' => true, 'message' => __('entries.ai.err_failed'), 'words' => 0])
            ->and(mtAiCopy('contact', 'en'))->toBeNull()
            ->and(mtAiUsed())->toBe(0)
            ->and(mtAiBook()->table('ai_usage_holds')->count())->toBe(0)
            ->and(mtAiEvents())->toBe([['status' => 'failed', 'error_code' => 'no_answer', 'units_charged' => 0]]);
        $asked = count($GLOBALS['mt_ai_asked']);
        $ai = app(AiGateway::class);
        foreach (range(1, 4) as $ignored) {
            expect($ai->pausedFor(AiTask::Translate, 1))->toBe(0);
            $ai->failed(AiTask::Translate, 1);
        }
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['stop'])->toBeTrue()->and($GLOBALS['mt_ai_asked'])->toHaveCount($asked);
    });
});

it('sends nothing when the month\'s words are used up or too few', function (int $words, string $tip): void {
    mtAiOn($words);
    mtAiOpen(function (Testable $c) use ($tip): void {
        mtAiPut();
        $c->call('$refresh')->assertSee('Dịch 1 mẫu còn thiếu')->assertSee($tip);
        $plan = mtAiReturned($c->call('aiPlan'));
        expect($plan['ok'])->toBeFalse()->and($plan['message'])->toContain($tip)
            ->and(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'stop' => true, 'words' => 0])
            ->and($GLOBALS['mt_ai_asked'])->toBe([])->and(mtAiUsed())->toBe(0)->and(mtAiCopy('contact', 'en'))->toBeNull();
    });
})->with([
    'none' => [0, 'Hết từ AI tháng này — mua thêm từ AI hoặc nâng gói để tiếp tục.'],
    'too few' => [2, 'nhưng chỉ còn 2 — mở từng mẫu để dịch dần, hoặc mua thêm từ AI.'],
]);

it('draws the button off, with the reason and no count, while AI is off', function (): void {
    config(['ai.providers.anthropic.key' => null]);
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        $c->call('$refresh')->assertSee('Dịch 1 mẫu còn thiếu')->assertSee(__('entries.ai.off'))->assertDontSee('Gói tháng:');
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'message' => __('entries.ai.off')]);
    });
});

it('refuses every AI action to a member who may not edit the templates', function (string $method, array $arguments): void {
    mtAiOn();
    $reader = mtAiMember(['entries.view']);
    mtAiOpen(function (Testable $c) use ($reader, $method, $arguments): void {
        mtAiPut();
        test()->actingAs($reader);
        $c->call($method, ...$arguments)->assertForbidden();
        expect($GLOBALS['mt_ai_asked'])->toBe([])->and(mtAiCopy('contact', 'en'))->toBeNull();
    });
})->with([
    'plan' => ['aiPlan', []],
    'part' => ['aiPart', ['contact', 'en']],
    'show' => ['aiShow', ['en']],
]);

it('refuses the mails the website does not word, the default language, and a language that is not on', function (mixed $key, mixed $lang): void {
    mtAiOn();
    DB::connection('pgsql_admin')->table('platform_mail_templates')->insert([
        ['template_key' => 'reset', 'locale' => 'vi', 'subject' => 'Nền tảng', 'body' => '<p><a href="{reset_url}">Đặt lại</a></p>'],
        ['template_key' => 'ntf_contact', 'locale' => 'vi', 'subject' => 'Nền tảng', 'body' => '<p>{message}</p>'],
    ]);
    mtAiOpen(function (Testable $c) use ($key, $lang): void {
        $c->assertSee('Mọi mẫu đã có bản dịch');   // the platform's mails are not counted
        expect(mtAiReturned($c->call('aiPlan'))['jobs'])->toBe([])
            ->and(mtAiReturned($c->call('aiPart', $key, $lang)))->toMatchArray(['ok' => false, 'words' => 0])
            ->and($GLOBALS['mt_ai_asked'])->toBe([])->and(MailTemplate::query()->count())->toBe(0);
    });
})->with([
    'the password mail' => ['reset', 'en'],
    'the notice to the team' => ['ntf_contact', 'en'],
    'no such template' => ['nope', 'en'],
    'the default language' => ['contact', 'vi'],
    'a language not on' => ['contact', 'zh'],
    'not a text' => [['contact'], ['en']],
]);

it('leaves another website\'s templates alone', function (): void {
    mtAiOn();
    app(Tenancy::class)->enter(2, fn () => mtAiPut(subject: 'Mẫu của B'));
    mtAiOpen(function (Testable $c): void {
        expect(mtAiReturned($c->call('aiPlan'))['jobs'])->toBe([]);
        mtAiPut();
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['ok'])->toBeTrue()
            ->and($GLOBALS['mt_ai_asked'][0][0])->toBe(MT_AI_SUBJECT);
    });
    expect(DB::connection('pgsql_admin')->table('mail_templates')->where('site_id', 2)->pluck('subject', 'locale')->all())->toBe(['vi' => 'Mẫu của B'])
        ->and(DB::connection('pgsql_admin')->table('mail_templates')->where('site_id', 1)->orderBy('locale')->pluck('locale')->all())->toBe(['en', 'vi']);
});

it('runs one part of a website at a time', function (): void {
    mtAiOn();
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        $slot = app(AiGateway::class)->acquire(AiTask::Translate, 1, MailTemplateAiRun::JOB);
        expect($slot)->not->toBeNull()
            ->and(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'stop' => true, 'message' => __('entries.ai.err_busy')])
            ->and($GLOBALS['mt_ai_asked'])->toBe([]);
        $slot->release();
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['ok'])->toBeTrue();
    });
});

it('counts the mails turned on in the list, and offers the open one in its editor whether on or off', function (): void {
    mtAiOn();
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        app(MailTemplateStore::class)->setOff('contact', true);
        $c->call('$refresh')->assertSee('Mọi mẫu đã có bản dịch')
            ->call('open', 'contact')->assertSee('Dịch sang 2 ngôn ngữ')
            ->call('pickLang', 'en')->assertSee('Dịch bản '.Locales::label('en'));
        expect(mtAiReturned($c->call('aiPlan', 'contact', 'en'))['jobs'])->toBe([['key' => 'contact', 'lang' => 'en']]);
        $c->call('aiPart', 'contact', 'en');
        $c->call('aiShow')->assertSet('lang', 'en')->assertSee('EN: Cảm ơn')->assertSee('Mẫu này đã có đủ bản dịch — không tốn từ AI nào');
        $c->call('pickLang', 'vi')->call('aiShow', 'en')->assertSet('lang', 'en');
        $c->call('aiShow', 'zh')->assertSet('lang', 'en');
    });
});

it('says how far each language is on the editor\'s language buttons', function (): void {
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        mtAiPut('team_invite', 'vi', 'Mời bạn', '<p><a href="{accept_url}">Nhận</a></p>');
        mtAiPut('contact', 'en', 'Thanks', '<p>Thanks</p>');
        $c->call('open', 'contact')
            ->assertSee('Bản nguồn — nội dung gốc')
            ->assertSee(Locales::label('en').' — Còn 1 mẫu chưa dịch')
            ->assertSee(Locales::label('ja').' — Còn 2 mẫu chưa dịch');
    });
});

it('draws the tab with at most three queries more for the AI, whatever is missing, and without the AI', function (): void {
    $member = mtAiMember();
    app(Tenancy::class)->enter(1, function () use ($member): void {
        $draw = fn (): int => countQueries(fn () => Livewire::actingAs($member)->test(EmailTemplates::class));
        mtAiPut();
        $draw();
        $off = $draw();
        mtAiOn();
        $one = $draw();
        mtAiPut('team_invite', 'vi', 'Mời bạn', '<p><a href="{accept_url}">Nhận</a></p>');
        mtAiPut('welcome', 'vi', 'Chào', '<p>Chào</p>');
        mtAiPut('pwchanged', 'vi', 'Đã đổi', '<p>Đã đổi</p>');
        expect($one)->toBeLessThanOrEqual($off + 3)
            ->and($draw())->toBe($one)
            ->and($GLOBALS['mt_ai_asked'])->toBe([]);
    });
});
