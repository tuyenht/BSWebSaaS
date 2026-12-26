<?php

use App\Modules\Admin\Livewire\EmailTemplates;
use App\Modules\Admin\Models\MailTemplate;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\MailTemplateAiRun;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Mail\MailTemplateDefaults;
use App\Modules\Admin\Support\Mail\MailTemplates;
use App\Modules\Admin\Support\Mail\MailTemplateStore;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Js;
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

/** A mail long enough to tell in which language its translation is. */
const MT_AI_LETTER = '<p>Chào {customer_name}, cảm ơn bạn đã liên hệ. Chúng tôi đã nhận được lời nhắn và sẽ trả lời sớm, mời bạn xem <a href="https://example.com/a">trang này</a></p>';

/** @param list<string> $permissions */
function mtAiMember(array $permissions = ['settings.manage']): User
{
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'role-'.md5(implode(',', $permissions)), $permissions));

    return $member->fresh();
}

/** MT_AI_SUBJECT, or MT_AI_BODY for a formatted text, in English or Japanese. */
function mtAiAnswer(string $text, string $to = 'en'): string
{
    return match (true) {
        ! str_starts_with($text, '<') => $to === 'ja' ? '{customer_name}様、ありがとうございます' : 'Thank you {customer_name}',
        $to === 'ja' => '<p>{customer_name}様、<a href="https://example.com/a">このページ</a>をご覧ください</p>',
        default => '<p>Hello {customer_name}, see <a href="https://example.com/a">this page</a></p>',
    };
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
    // the first part is the English one, the second the Japanese one
    mtAiOn(answer: fn (array $texts): array => array_map(fn (string $text): string => mtAiAnswer($text, count($GLOBALS['mt_ai_asked']) === 1 ? 'en' : 'ja'), $texts));
    $member = mtAiMember();
    $plan = [];
    mtAiOpen(function (Testable $c) use (&$plan): void {
        mtAiPut();
        // a filled copy is mailed at once, so the button says so before the press
        $c->call('$refresh')->assertSee('Dịch 1 mẫu còn thiếu')->assertSee('không đè nội dung bạn đã sửa. Thư gửi đi dùng bản dịch ngay, nên hãy đọc lại.');
        expect(__('admin.mt_ai_done'))->toContain('Thư gửi đi dùng bản dịch ngay, nên hãy đọc lại.');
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
        expect(mtAiCopy('contact', 'en')->subject)->toBe('Thank you {customer_name}')
            ->and(mtAiCopy('contact', 'en')->body)->toContain('Hello {customer_name}')->toContain('href="https://example.com/a"')
            ->and(mtAiCopy('contact', 'ja')->subject)->toBe('{customer_name}様、ありがとうございます')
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
            ->and(mtAiCopy('contact', 'en')->subject)->toBe('Thank you {customer_name}')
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
            ->and(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'stop' => false, 'message' => mtAiSays('mt_ai_changed'), 'words' => 0, 'changed' => true])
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
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'stop' => false, 'message' => mtAiSays('mt_ai_lost'), 'words' => 0, 'changed' => false])
            ->and(mtAiCopy('contact', 'en'))->toBeNull()
            ->and(mtAiUsed())->toBe(0)
            ->and(mtAiEvents())->toBe([['status' => 'skipped', 'error_code' => 'markup', 'units_charged' => 0]])
            ->and(mtAiBook()->table('ai_usage_holds')->count())->toBe(0);
    });
})->with([
    'variable of the subject' => [fn (array $t): array => ['Thank you', mtAiAnswer($t[1])]],
    'variable renamed in the body' => [fn (array $t): array => [mtAiAnswer($t[0]), str_replace('{customer_name}', '{ten_khach}', $t[1])]],
    'variable in two pairs of braces, in the subject' => [fn (array $t): array => ['Thank you {{customer_name}}', mtAiAnswer($t[1])]],
    'variable in two pairs of braces, in the body' => [fn (array $t): array => [mtAiAnswer($t[0]), str_replace('{customer_name}', '{{customer_name}}', mtAiAnswer($t[1]))]],
    'link dropped' => [fn (array $t): array => [mtAiAnswer($t[0]), '<p>Hello {customer_name}, see this page</p>']],
    'subject over its length' => [fn (array $t): array => [mtAiAnswer($t[0]).str_repeat(' long', 60), mtAiAnswer($t[1])]],
]);

/** Makes $locale the website's default language; Vietnamese stays one of its languages. */
function mtAiDefault(string $locale): void
{
    $locales = DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1);
    (clone $locales)->update(['is_default' => false]);
    (clone $locales)->updateOrInsert(['site_id' => 1, 'locale' => $locale], ['is_default' => true, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    Cache::flush();
}

it('keeps and charges nothing when the answer is still in the source language, and names the template', function (string $from, string $subject, string $body, Closure $answer): void {
    if ($from !== 'vi') {
        mtAiDefault($from);
    }
    mtAiOn(answer: $answer);
    mtAiOpen(function (Testable $c) use ($from, $subject, $body): void {
        mtAiPut('contact', $from, $subject, $body);
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'stop' => false, 'message' => mtAiSays('mt_ai_same'), 'words' => 0])
            ->and(mtAiCopy('contact', 'en'))->toBeNull()
            ->and(mtAiUsed())->toBe(0)
            ->and(mtAiEvents())->toBe([['status' => 'skipped', 'error_code' => 'untranslated', 'units_charged' => 0]])
            ->and(mtAiBook()->table('ai_usage_holds')->count())->toBe(0)
            // the paid call wrote nothing: one toward the pause, as every such call (AiGateway)
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(1);
    });
})->with([
    'the whole mail as it was' => ['vi', MT_AI_SUBJECT, MT_AI_LETTER, fn (array $t): array => $t],
    'the body as it was' => ['vi', MT_AI_SUBJECT, MT_AI_LETTER, fn (array $t): array => [mtAiAnswer($t[0]), $t[1]]],
    'most of the body\'s words' => ['vi', MT_AI_SUBJECT, MT_AI_LETTER, fn (array $t): array => [mtAiAnswer($t[0]), str_replace('Chào', 'Dear', $t[1])]],
    'a capitalized sentence' => ['vi', 'CẢM ƠN QUÝ KHÁCH ĐÃ LIÊN HỆ VỚI CHÚNG TÔI', MT_AI_LETTER, fn (array $t): array => $t],
    'a Chinese mail as it was' => ['zh', '感谢您的留言', '<p>{customer_name}，您好！我们已收到您的留言，将尽快回复您。感谢您的支持。</p>', fn (array $t): array => $t],
    'a Japanese mail, one character changed' => ['ja', 'お問い合わせ', '<p>{customer_name}様、お問い合わせありがとうございます。二日以内に返信いたします。</p>', fn (array $t): array => [$t[0], str_replace('二', '三', $t[1])]],
    'a subject of variables only' => ['vi', MT_AI_SUBJECT, MT_AI_LETTER, fn (array $t): array => ['{customer_name}', '<p>Hello {customer_name}, we will reply soon, see <a href="https://example.com/a">this page</a></p>']],
]);

it('keeps a subject that is rightly the same in both languages', function (string $subject): void {
    mtAiOn(answer: fn (array $t): array => [$t[0], mtAiAnswer($t[1])]);
    mtAiOpen(function (Testable $c) use ($subject): void {
        SiteProfile::query()->create(['brand_name' => 'Xưởng cơ khí Bảo Sơn', 'legal_name' => 'Công ty cổ phần đầu tư và phát triển Bảo Sơn']);
        mtAiPut(subject: $subject);
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => true, 'message' => ''])
            ->and(mtAiCopy('contact', 'en')->subject)->toBe($subject)
            ->and(mtAiUsed())->toBeGreaterThan(0);
    });
})->with([
    'variables alone' => ['{site_name} – {customer_name}'],
    'the website\'s name' => ['Xưởng cơ khí Bảo Sơn'],
    'the website\'s name beside a variable' => ['{customer_name} – Xưởng cơ khí Bảo Sơn'],
    'the company\'s legal name' => ['Công ty cổ phần đầu tư và phát triển Bảo Sơn'],
    'a name' => ['Nguyễn Văn An'],
    'an address' => ['Hotline {hotline} – hotro.baoson.example.com'],
    'a word both languages use' => ['Newsletter'],
]);

it('keeps and charges the whole of a subject that holds a sign smaller than', function (): void {
    $to = 'Orders <5 million of {customer_name}';
    mtAiOn(answer: fn (array $t): array => [$to, mtAiAnswer($t[1])]);
    mtAiOpen(function (Testable $c) use ($to): void {
        mtAiPut(subject: 'Đơn hàng <5 triệu của {customer_name}');
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => true, 'message' => ''])
            ->and(mtAiCopy('contact', 'en')->subject)->toBe($to)
            ->and(mtAiUsed())->toBe(AiWordQuota::words(['Đơn hàng <5 triệu của {customer_name}', MT_AI_BODY]))
            ->and(AiWordQuota::words(['Đơn hàng <5 triệu của {customer_name}']))->toBe(6);
    });
});

it('keeps each link\'s own address when the translation orders the sentence differently', function (): void {
    mtAiOn(answer: fn (array $t): array => [mtAiAnswer($t[0]), '<p>Visit <a href="https://example.com/b">the website</a> or <a href="https://example.com/a">your account</a></p>']);
    mtAiOpen(function (Testable $c): void {
        mtAiPut(body: '<p>Vào <a href="https://example.com/a">tài khoản</a> hoặc <a href="https://example.com/b">trang web</a></p>');
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['ok'])->toBeTrue()
            ->and(mtAiCopy('contact', 'en')->body)->toBe('<p>Visit <a href="https://example.com/b">the website</a> or <a href="https://example.com/a">your account</a></p>');
    });
});

it('keeps the company\'s legal name and address in a translated mail as they are', function (): void {
    $signature = 'Công ty cổ phần đầu tư và phát triển Bảo Sơn, số 12 đường Lê Lợi';
    mtAiOn(answer: fn (array $t): array => [mtAiAnswer($t[0]), "<p>We received your message, thank you. We will reply soon. Regards, {$signature}</p>"]);
    mtAiOpen(function (Testable $c) use ($signature): void {
        SiteProfile::query()->create(['brand_name' => 'Bảo Sơn', 'legal_name' => 'Công ty cổ phần đầu tư và phát triển Bảo Sơn']);
        mtAiPut(body: "<p>Chúng tôi đã nhận lời nhắn. Trân trọng, {$signature}</p>");
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => true, 'message' => ''])
            ->and(mtAiCopy('contact', 'en')->body)->toContain($signature);
    });
});

it('keeps the website\'s own address in a translated mail as it is', function (string $kept): void {
    mtAiOn(answer: fn (array $t): array => [mtAiAnswer($t[0]), "<p>Visit us: {$kept}</p>"]);
    mtAiOpen(function (Testable $c) use ($kept): void {
        SiteProfile::query()->create(['brand_name' => 'Bảo Sơn', 'address_line' => 'lô số năm, đường dẫn vào khu công nghiệp phía bắc', 'ward' => 'phường Bến Nghé', 'province' => 'thành phố Hồ Chí Minh']);
        mtAiPut(body: "<p>Mời ghé xưởng: {$kept}</p>");
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => true, 'message' => ''])
            ->and(mtAiCopy('contact', 'en')->body)->toContain($kept);
    });
})->with([
    'whole' => ['lô số năm, đường dẫn vào khu công nghiệp phía bắc, phường Bến Nghé, thành phố Hồ Chí Minh'],
    'in part, otherwise put' => ['Phường Bến Nghé – đường dẫn vào khu công nghiệp phía bắc'],
]);

it('keeps the website\'s own slogan in a translated mail as it is', function (): void {
    $slogan = 'Chúng tôi không bán hàng, chúng tôi bán niềm tin';
    mtAiOn(answer: fn (array $t): array => [mtAiAnswer($t[0]), "<p>We received your message. Regards, {$slogan}.</p>"]);
    mtAiOpen(function (Testable $c) use ($slogan): void {
        $profile = SiteProfile::query()->create(['brand_name' => 'Bảo Sơn']);
        $profile->translations()->create(['site_id' => $profile->site_id, 'locale' => 'vi', 'tagline' => $slogan]);
        mtAiPut(body: "<p>Chúng tôi đã nhận lời nhắn. Trân trọng, {$slogan}.</p>");
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => true, 'message' => ''])
            ->and(mtAiCopy('contact', 'en')->body)->toContain($slogan);
    });
});

it('gives a link its own address back when the translation points two at one', function (): void {
    mtAiOn(answer: fn (array $t): array => [mtAiAnswer($t[0]), '<p>Visit <a href="https://example.com/a">your account</a> or <a href="https://example.com/a">the website</a></p>']);
    mtAiOpen(function (Testable $c): void {
        mtAiPut(body: '<p>Vào <a href="https://example.com/a">tài khoản</a> hoặc <a href="https://example.com/b">trang web</a></p>');
        $part = mtAiReturned($c->call('aiPart', 'contact', 'en'));
        expect($part)->toMatchArray(['ok' => true, 'message' => ''])
            ->and(mtAiCopy('contact', 'en')->body)->toBe('<p>Visit <a href="https://example.com/a">your account</a> or <a href="https://example.com/b">the website</a></p>')
            ->and(mtAiUsed())->toBe($part['words']);
    });
});

it('takes the copy back when its words can no longer be charged', function (): void {
    mtAiOn(answer: function (array $texts): array {
        // a stalled worker: the words it held stopped counting while the AI worked
        DB::connection('pgsql_admin')->table('ai_usage_holds')->where('site_id', 1)->update(['expires_at' => now()->addSeconds(30)]);

        return array_map(mtAiAnswer(...), $texts);
    });
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'message' => __('entries.ai.err_failed'), 'words' => 0])
            ->and(mtAiCopy('contact', 'en'))->toBeNull()
            ->and(mtAiCopy('contact', 'vi')->subject)->toBe(MT_AI_SUBJECT)
            ->and(mtAiUsed())->toBe(0)
            ->and(mtAiEvents())->toBe([['status' => 'skipped', 'error_code' => 'refused', 'units_charged' => 0]])
            ->and(mtAiBook()->table('ai_usage_holds')->count())->toBe(0)
            ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(1);
    });
});

it('takes the copy and its charge back together when the request rolls back, and lets the words go', function (): void {
    mtAiOn();
    $member = mtAiMember();
    mtAiOpen(fn () => mtAiPut(), $member);
    try {
        mtAiOpen(function (Testable $c): void {
            expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['ok'])->toBeTrue()
                ->and(mtAiCopy('contact', 'en'))->not->toBeNull()->and(mtAiUsed())->toBeGreaterThan(0);

            throw new RuntimeException('the request failed after the part');
        }, $member);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('the request failed after the part');
    }

    expect(DB::connection('pgsql_admin')->table('mail_templates')->where('site_id', 1)->pluck('locale')->all())->toBe(['vi'])
        ->and(mtAiUsed())->toBe(0)
        ->and(mtAiEvents())->toBe([])
        ->and(mtAiBook()->table('ai_usage_holds')->count())->toBe(0)
        ->and(RateLimiter::attempts('ai-translate-fail:1'))->toBe(1);

    // nothing is left locked: the same part runs again and is charged once
    mtAiOpen(function (Testable $c): void {
        $part = mtAiReturned($c->call('aiPart', 'contact', 'en'));
        expect($part['ok'])->toBeTrue()->and(mtAiUsed())->toBe($part['words']);
    }, $member);
});

it('takes away with «Về mẫu gốc» a copy committed while the reset waited for the template', function (Closure $reset): void {
    app(Tenancy::class)->enter(1, function () use ($reset): void {
        mtAiPut();
        $added = false;
        // the reset has the rows it waited for: what the other request committed meanwhile is there now
        DB::listen(function (QueryExecuted $query) use (&$added): void {
            if ($added || ! str_contains($query->sql, 'mail_templates') || ! str_contains($query->sql, 'for update')) {
                return;
            }
            $added = true;
            DB::connection('pgsql_admin')->table('mail_templates')->insert([
                'site_id' => 1, 'template_key' => 'contact', 'locale' => 'en', 'subject' => 'Thank you', 'body' => '<p>Hello</p>', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        expect($reset(app(MailTemplateStore::class)))->toBe(2)
            ->and($added)->toBeTrue()
            ->and(MailTemplate::query()->count())->toBe(0);
    });
})->with([
    'one template' => [fn (MailTemplateStore $store): int => $store->forget('contact')],
    'the ones the website sees' => [fn (MailTemplateStore $store): int => $store->forgetAll(['contact', 'team_invite'])],
    'all of them' => [fn (MailTemplateStore $store): int => $store->forgetAll()],
]);

it('leaves a template nothing sends yet out of the count and the run, and still translates it from its editor', function (string $key): void {
    mtAiOn();
    mtAiOpen(function (Testable $c) use ($key): void {
        mtAiPut($key);
        $c->call('$refresh')->assertSee('Mọi mẫu đã có bản dịch');
        expect(mtAiReturned($c->call('aiPlan'))['jobs'])->toBe([]);

        $c->call('open', $key)->assertSee('Dịch sang 2 ngôn ngữ');
        expect(mtAiReturned($c->call('aiPlan', $key))['jobs'])->toBe([['key' => $key, 'lang' => 'en'], ['key' => $key, 'lang' => 'ja']])
            ->and(mtAiReturned($c->call('aiPart', $key, 'en'))['ok'])->toBeTrue()
            ->and(mtAiCopy($key, 'en')->subject)->toBe('Thank you {customer_name}');
    });
})->with(['welcome', 'pwchanged']);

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

it('sends nothing when the month\'s words are used up or too few, and offers more only to a member who handles the billing', function (int $words, array $permissions, string $tip): void {
    mtAiOn($words);
    mtAiOpen(function (Testable $c) use ($tip): void {
        mtAiPut();
        $c->call('$refresh')->assertSee('Dịch 1 mẫu còn thiếu')->assertSee($tip);
        $plan = mtAiReturned($c->call('aiPlan'));
        expect($plan['ok'])->toBeFalse()->and($plan['message'])->toContain($tip)
            ->and(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => false, 'stop' => true, 'words' => 0])
            ->and($GLOBALS['mt_ai_asked'])->toBe([])->and(mtAiUsed())->toBe(0)->and(mtAiCopy('contact', 'en'))->toBeNull();
    }, mtAiMember($permissions));
})->with([
    'none' => [0, ['settings.manage', 'billing.manage'], 'Hết từ AI tháng này — mua thêm từ AI hoặc nâng gói để tiếp tục.'],
    'none, no billing' => [0, ['settings.manage'], 'Đã dùng hết từ AI tháng này — nhờ người quản lý thanh toán của website mua thêm từ AI.'],
    'too few' => [2, ['settings.manage', 'billing.manage'], 'nhưng chỉ còn 2 — mở từng mẫu để dịch dần, hoặc mua thêm từ AI.'],
    'too few, no billing' => [2, ['settings.manage'], 'từ AI nhưng tháng này chỉ còn 2 từ — chưa trừ từ nào.'],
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

it('asks for the permission on each AI action itself, not only when the component wakes up', function (string $method, array $arguments): void {
    mtAiOn();
    $reader = mtAiMember(['entries.view']);
    mtAiOpen(function (Testable $c) use ($reader, $method, $arguments): void {
        mtAiPut();
        // a member without the permission, let through the component's own check only: a callback that
        // refuses is never asked for one who has it (the permission package answers first)
        test()->actingAs($reader);
        $asked = 0;
        Gate::before(function (User $user, string $ability) use (&$asked): ?bool {
            return $ability === 'settings.manage' && ++$asked === 1 ? true : null;
        });
        $c->call($method, ...$arguments)->assertForbidden();
        expect($asked)->toBe(2)->and($GLOBALS['mt_ai_asked'])->toBe([])->and(mtAiCopy('contact', 'en'))->toBeNull();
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
        $c->call('aiShow')->assertSet('lang', 'en')->assertSee('Thank you {customer_name}')->assertSee('Mẫu này đã có đủ bản dịch — không tốn từ AI nào');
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
            ->assertSee(Locales::label('ja').' — Chưa dịch mẫu nào');
    });
});

it('draws the tab with at most three queries more for the AI, and three more to say who may buy words once none is left', function (): void {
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
        // no word left: whether the member handles the billing is asked once. Three queries: super_admin
        // (remembered afterwards), then the permission through a role and the permission given directly.
        // Asked twice it is five
        mtAiOn(0);
        expect($draw())->toBeLessThanOrEqual($one + 3);
    });
});

/** The marks as stored for the website: template => languages an AI wrote that nobody saved since. */
function mtAiMarks(): array
{
    return app(SettingsRepository::class)->get('email', 'templates')['ai'] ?? [];
}

const MT_AI_MARK = 'data-mt-ai-mark';

it('marks a version the AI wrote, on its row and in the editor on that language, until someone saves it', function (): void {
    mtAiOn();
    $member = mtAiMember();
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        $c->call('$refresh')->assertDontSeeHtml(MT_AI_MARK)->assertSee(__('admin.mt_b_edited'));
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['ok'])->toBeTrue();
    }, $member);

    // another request: the mark is stored with the templates' own setting, and stands before «Đã sửa»
    mtAiOpen(function (Testable $c): void {
        expect(mtAiMarks())->toBe(['contact' => ['en']]);
        $c->assertSeeHtml(MT_AI_MARK)->assertSee(__('admin.lb.k_ai'))->assertDontSee(__('admin.mt_b_edited'));
        $c->call('open', 'contact')->assertDontSeeHtml(MT_AI_MARK)
            ->call('pickLang', 'ja')->assertDontSeeHtml(MT_AI_MARK)
            ->call('pickLang', 'en')->assertSeeHtml(MT_AI_MARK)
            ->assertSee(__('admin.mt_ai_mark_tip', ['lang' => Locales::label('en')]));
        // refused: nothing was saved, so nobody has checked it
        $c->call('save', '', '')->assertHasErrors('tplSubject')->assertSeeHtml(MT_AI_MARK);
        // another language of the template saved: this one is still the AI's
        $c->call('pickLang', 'vi')->call('save', 'Lời khác {customer_name}', MT_AI_BODY)->assertHasNoErrors();
        expect(mtAiMarks())->toBe(['contact' => ['en']]);
        $c->call('pickLang', 'en')->call('save', 'Thank you {customer_name}', '<p>Hello {customer_name}</p>')->assertHasNoErrors()->assertDontSeeHtml(MT_AI_MARK);
        expect(mtAiMarks())->toBe([]);
        $c->call('close')->assertDontSeeHtml(MT_AI_MARK)->assertSee(__('admin.mt_b_edited'));
    }, $member);
});

it('marks a mail that is always sent on its row too', function (): void {
    mtAiOn();
    mtAiOpen(function (Testable $c): void {
        $c->call('$refresh')->assertDontSeeHtml(MT_AI_MARK);
        app(MailTemplateStore::class)->add('pwchanged', 'en', 'Password changed', '<p>Hello</p>', true);
        $c->call('$refresh')->assertSeeHtml(MT_AI_MARK)->assertSeeHtml('title="'.e(__('admin.mt_ai_mark_row_tip')).'"');
    });
});

it('tells the page which version was saved and which template was put back, and nothing when the save was refused', function (): void {
    mtAiOn();
    mtAiOpen(function (Testable $c): void {
        mtAiPut();
        $c->call('open', 'contact')->call('pickLang', 'en')->call('save', '', '')->assertHasErrors('tplSubject')->assertNotDispatched('email-tpl-stored');
        $c->call('save', 'Thank you {customer_name}', '<p>Hello {customer_name}</p>')->assertHasNoErrors()->assertDispatched('email-tpl-stored', key: 'contact', lang: 'en');
        $c->call('askReset', 'contact')->call('doReset')->assertDispatched('email-tpl-stored', key: 'contact', lang: null);
        $c->call('close')->call('askReset', '*')->call('doReset')->assertDispatched('email-tpl-stored', key: '*', lang: null);
    });
});

it('words a stop, the editor and the note as the owner drew them', function (): void {
    expect(__('admin.mt_ai_stopped_more', ['done' => 3, 'name' => 'Xác nhận đơn hàng', 'langs' => 'English', 'rest' => '日本語', 'words' => '420'], 'vi'))
        ->toBe('Đã dừng — giữ 3 mẫu đã dịch xong. Mẫu «Xác nhận đơn hàng» mới có bản English, chưa có bản 日本語. Chỉ trừ 420 từ AI cho phần đã dịch.')
        ->and(__('admin.mt_ai_stopped_again', [], 'vi'))->toBe('Bấm nút Dịch lần nữa để dịch nốt.')
        ->and(__('admin.mt_ai_read', [], 'vi'))->toBe('Thư gửi đi dùng bản dịch ngay, nên hãy đọc lại.')
        ->and(__('admin.mt_ai_stopping', ['done' => 3, 'total' => 8], 'vi'))->toBe('Đang dừng… chờ phần đang dịch về (đã xong 3 trên 8 mẫu)')
        ->and(__('admin.mt_ai_stopping_said', [], 'vi'))->toBe('Đang dừng — chờ phần đang dịch về.')
        ->and(__('admin.mt_ai_ed_run', ['done' => 1, 'total' => 2], 'vi'))->toBe('Đang dịch mẫu này… đã xong 1 trên 2 ngôn ngữ. Bấm Dừng để giữ bản đã xong.');
});

it('does not mark a version worded by the code alone, nor one the AI did not get to write', function (): void {
    mtAiOn(answer: fn (array $t): array => ['Thank you', mtAiAnswer($t[1])]);
    mtAiOpen(function (Testable $c): void {
        $invite = app(MailTemplateDefaults::class)->for('team_invite', 'vi');
        mtAiPut('team_invite', 'vi', $invite['subject'], $invite['body']);
        expect(mtAiReturned($c->call('aiPart', 'team_invite', 'en')))->toMatchArray(['ok' => true, 'words' => 0])->and(mtAiMarks())->toBe([]);
        mtAiPut();
        expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['ok'])->toBeFalse()->and(mtAiMarks())->toBe([]);
    });
});

it('leaves no mark on words that are gone: put back, or no copy behind the mark', function (Closure $reset, array $left): void {
    mtAiOn();
    mtAiOpen(function (Testable $c) use ($reset, $left): void {
        mtAiPut();
        app(MailTemplateStore::class)->add('contact', 'en', 'Thank you', '<p>Hello</p>', true);
        app(MailTemplateStore::class)->add('welcome', 'en', 'Welcome', '<p>Hello</p>', true);
        expect(mtAiMarks())->toBe(['contact' => ['en'], 'welcome' => ['en']]);
        $reset($c);
        expect(mtAiMarks())->toBe($left);
        // worded again by someone: not the AI's
        mtAiPut('contact', 'en', 'By hand', '<p>By hand</p>');
        $c->call('open', 'contact')->call('pickLang', 'en')->assertDontSeeHtml(MT_AI_MARK);
    });
})->with([
    'one template' => [fn (Testable $c) => $c->call('askReset', 'contact')->call('doReset'), ['welcome' => ['en']]],
    'all of them' => [fn (Testable $c) => $c->call('askReset', '*')->call('doReset'), []],
]);

it('shows no mark whose copy is gone or whose language is not one of the website\'s, and reads a setting without marks', function (): void {
    mtAiOpen(function (Testable $c): void {
        mtAiPut('welcome', 'zh', '欢迎', '<p>欢迎</p>');
        app(SettingsRepository::class)->put('email', 'templates', ['off' => [], 'ai' => ['contact' => ['en'], 'nope' => 'x', 'welcome' => ['zh', 7]]]);
        app(MailTemplates::class)->forgetFlags();
        $c->call('$refresh')->assertDontSeeHtml(MT_AI_MARK);

        app(SettingsRepository::class)->put('email', 'templates', ['off' => ['contact']]);
        app(MailTemplates::class)->forgetFlags();
        $c->call('$refresh')->assertDontSeeHtml(MT_AI_MARK);
        expect(app(MailTemplates::class)->unchecked())->toBe([])->and(app(MailTemplates::class)->isOff('contact'))->toBeTrue();
    });
});

it('keeps the marks when a mail is switched, and the switches when a version is marked or saved', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $store = app(MailTemplateStore::class);
        $store->setOff('contact', true);
        $store->add('contact', 'en', 'Thank you', '<p>Hello</p>', true);
        $store->add('contact', 'ja', 'ありがとう', '<p>こんにちは</p>', true);
        expect(app(MailTemplates::class)->isOff('contact'))->toBeTrue()->and(mtAiMarks())->toBe(['contact' => ['en', 'ja']]);
        $store->setOff('contact', false);
        expect(app(MailTemplates::class)->isOff('contact'))->toBeFalse()->and(mtAiMarks())->toBe(['contact' => ['en', 'ja']]);
        $store->setOff('contact', true);
        $store->put('contact', 'en', 'Thanks', '<p>Hello</p>');
        expect(app(MailTemplates::class)->isOff('contact'))->toBeTrue()->and(mtAiMarks())->toBe(['contact' => ['ja']]);
    });
});

it('mails the same words with the mark or without it, and never another website\'s mark', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        app(MailTemplateStore::class)->add('contact', 'en', 'Thank you', '<p>Hello</p>', true);
        $marked = app(MailTemplates::class)->stored('contact', 'en');
        app(MailTemplateStore::class)->put('contact', 'en', 'Thank you', '<p>Hello</p>');
        expect(app(MailTemplates::class)->stored('contact', 'en'))->toBe($marked)->and($marked['subject'] ?? null)->toBe('Thank you');
        app(MailTemplateStore::class)->forget('contact');
        app(MailTemplateStore::class)->add('contact', 'en', 'Thank you', '<p>Hello</p>', true);
    });
    app(Tenancy::class)->enter(2, fn () => expect(app(MailTemplates::class)->unchecked())->toBe([]));
});

it('takes the mark back with the copy when the request rolls back', function (): void {
    mtAiOn();
    $member = mtAiMember();
    mtAiOpen(fn () => mtAiPut(), $member);
    try {
        mtAiOpen(function (Testable $c): void {
            expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['ok'])->toBeTrue()->and(mtAiMarks())->toBe(['contact' => ['en']]);

            throw new RuntimeException('the request failed after the part');
        }, $member);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('the request failed after the part');
    }
    app(Tenancy::class)->enter(1, fn () => expect(mtAiMarks())->toBe([]));
});

it('puts the reason under a button that is off, which stays pressable and sends nothing', function (?int $words, array $permissions, string $line, ?string $note): void {
    $words === null ? config(['ai.providers.anthropic.key' => null]) : mtAiOn($words);
    mtAiOpen(function (Testable $c) use ($line, $note): void {
        mtAiPut();
        $c->call('$refresh');
        $button = function (string $html): string {
            expect(preg_match('/<button\b(?:[^>"]|"[^"]*")*data-mt-ai(?=[\s=])(?:[^>"]|"[^"]*")*>/', $html, $found))->toBe(1);

            return $found[0];
        };
        $shown = '/<span id="mt-ai-tip" x-show="[^"]*" class="(?![^"]*sr-only)[^"]*">'.preg_quote(e($line), '/').'/';
        expect($button($c->html()))->toContain('aria-disabled="true"')->toContain('aria-describedby="mt-ai-tip mt-ai-pv"')
            ->and(preg_match('/ title="([^"]*)"/', $button($c->html()), $tip))->toBe(1)
            // the whole call: the reason, told as an error
            ->and(html_entity_decode($button($c->html()), ENT_QUOTES))->toContain('x-on:click="aiToast('.Js::from(html_entity_decode($tip[1], ENT_QUOTES)).', true)"')
            ->and($button($c->html()))->not->toContain('aiRun(')->not->toMatch('/\sdisabled(?=[\s=>])/')
            ->and($c->html())->toMatch($shown);

        // in the editor the note under the languages says that the words are used up: not told twice
        $c->call('open', 'contact');
        expect($button($c->html()))->toContain('aria-disabled="true"')->not->toContain('aiRun(')
            ->and(preg_match('/<span id="mt-ai-tip" x-show/', $c->html()))->toBe($note === null ? 1 : 0);
        $note === null ? $c->assertDontSee('Đã hết từ AI trong tháng này') : $c->assertSee($note);
    }, mtAiMember($permissions));
})->with([
    'AI is off' => [null, ['settings.manage'], 'Dịch bằng AI chưa được bật cho hệ thống — liên hệ bộ phận hỗ trợ.', null],
    'no words left' => [0, ['settings.manage', 'billing.manage'], 'Hết từ AI tháng này — mua thêm từ AI hoặc nâng gói để tiếp tục.',
        'Đã hết từ AI trong tháng này — bạn vẫn nhập tay bình thường, hoặc mua thêm từ AI để dịch tiếp.'],
    'no words left, no billing' => [0, ['settings.manage'], 'Đã dùng hết từ AI tháng này — nhờ người quản lý thanh toán của website mua thêm từ AI.',
        'Cần dịch tiếp bằng AI thì nhờ người quản lý thanh toán của website mua thêm từ AI.'],
    'too few words' => [2, ['settings.manage', 'billing.manage'], 'Cần khoảng', null],
]);

it('shows no reason under a button with nothing left to fill, and runs from one that may', function (): void {
    mtAiOn();
    mtAiOpen(function (Testable $c): void {
        $c->assertSee('Mọi mẫu đã có bản dịch')->assertSeeHtml('<span id="mt-ai-tip" class="sr-only">');
        mtAiPut();
        $c->call('$refresh')->assertSeeHtml('x-on:click="aiRun(null, null)"')->assertSeeHtml('<span id="mt-ai-tip" class="sr-only">');
        $plan = mtAiReturned($c->call('aiPlan'));
        expect($plan['names'])->toBe(['contact' => __('admin.mt_n_contact')])
            ->and($plan['langs'])->toBe(['en' => Locales::label('en'), 'ja' => Locales::label('ja')])
            ->and(mtAiReturned($c->call('aiPlan', 'nope')))->toMatchArray(['ok' => false, 'names' => [], 'langs' => []]);
    });
});

it('draws the note under the editor\'s languages: how far the open one is, else the month\'s words', function (): void {
    mtAiOn(100000);
    $member = mtAiMember();
    mtAiOpen(function (Testable $c): void {
        [$en, $ja] = [Locales::label('en'), Locales::label('ja')];
        mtAiPut();
        mtAiPut('team_invite', 'vi', 'Mời bạn', '<p><a href="{accept_url}">Nhận</a></p>');
        mtAiPut('contact', 'en', 'Thanks', '<p>Thanks</p>');
        $c->call('open', 'contact')->assertSee(__('admin.mt_ln_src', ['lang' => 'Việt', 'count' => 2]).__('admin.mt_ln_src_miss', ['count' => 2]))
            // the open mail has its English version: its button has nothing to do, so no line says to press it
            ->call('pickLang', 'en')->assertSee('Mẫu này đã có đủ bản dịch')
            ->assertSee(__('admin.mt_ln_has', ['lang' => $en]).__('admin.mt_ln_others', ['count' => 1]))
            // the note speaks of the open mail: what its button translates, and how many other mails lack the language
            ->call('pickLang', 'ja')->assertSee(__('admin.mt_ln_one', ['lang' => $ja, 'button' => __('entries.ai.to_one', ['lang' => $ja])]).__('admin.mt_ln_others', ['count' => 1]));
        $c->call('open', 'team_invite')->call('pickLang', 'en')->assertSee(__('admin.mt_ln_one', ['lang' => $en, 'button' => __('entries.ai.to_one', ['lang' => $en])]))
            ->assertDontSee(trim((string) __('admin.mt_ln_others', ['count' => 1])));
        mtAiPut('team_invite', 'en', 'Join', '<p><a href="{accept_url}">Accept</a></p>');
        $c->call('open', 'contact')->call('pickLang', 'en')->assertSee(__('admin.mt_ln_ok', ['lang' => $en]));

        // a mail only the website's own people get has one language: no note
        $c->call('open', 'ntf_contact')->assertDontSeeHtml('data-mt-lang-note');
    }, $member);
    config(['ai.providers.anthropic.key' => null]);
    mtAiOpen(function (Testable $c): void {
        // while AI is off no line says to press the button
        $c->call('open', 'contact')->assertDontSeeHtml('data-mt-lang-note')
            ->call('pickLang', 'ja')->assertSee(__('admin.mt_ln_one_off', ['lang' => Locales::label('ja')]))->assertDontSee(trim((string) __('admin.mt_ln_others', ['count' => 1])))
            ->call('pickLang', 'en')->assertSee(__('admin.mt_ln_ok', ['lang' => Locales::label('en')]));
    }, $member);
});

it('never calls a language complete in a mail that lacks it, though every mail counted has it', function (): void {
    mtAiOn(100000);
    $member = mtAiMember();
    mtAiOpen(function (Testable $c): void {
        $en = Locales::label('en');
        mtAiPut();
        mtAiPut('contact', 'en', 'Thanks', '<p>Thanks</p>');
        mtAiPut('welcome', 'vi', 'Chào', '<p>Chào</p>');   // a mail nothing sends yet is not among those counted
        $c->call('open', 'welcome')->call('pickLang', 'en')->assertDontSee(__('admin.mt_ln_ok', ['lang' => $en]))
            ->assertSee(__('admin.mt_ln_one', ['lang' => $en, 'button' => __('entries.ai.to_one', ['lang' => $en])]))->assertSeeHtml('x-on:click="aiRun(');
        mtAiPut('team_invite', 'vi', 'Mời bạn', '<p><a href="{accept_url}">Nhận</a></p>');
        $c->call('$refresh')->assertSee(__('admin.mt_ln_others', ['count' => 1]));
        // the open mail has it, another does not: said, with no word of pressing its button
        $c->call('open', 'contact')->call('pickLang', 'en')->assertSee(__('admin.mt_ln_has', ['lang' => $en]).__('admin.mt_ln_others', ['count' => 1]));
    }, $member);
    config(['ai.providers.anthropic.key' => null]);
    mtAiOpen(fn (Testable $c) => $c->call('open', 'welcome')->call('pickLang', 'en')->assertSee(__('admin.mt_ln_one_off', ['lang' => Locales::label('en')])), $member);
});

it('draws the run, its stop button and its outcome once: on the list in its card, else above whatever mail is open', function (?string $key, bool $button): void {
    mtAiOn();
    mtAiOpen(function (Testable $c) use ($key, $button): void {
        mtAiPut();
        $html = $key === null ? $c->call('$refresh')->html() : $c->call('open', $key)->html();
        // on the list the run stands by the button and its outcome under the toolbar; above an open mail otherwise
        foreach (['data-mt-ai-run', 'data-mt-ai-stop', 'data-mt-ai-result="warn"', 'data-mt-ai-result="err"'] as $part) {
            expect(preg_match_all('/<(?:div|button)\b(?:[^>"]|"[^"]*")*\s'.preg_quote($part, '/').'(?=[\s=>])/', $html, $found, PREG_OFFSET_CAPTURE))->toBe(1, $part);
            $body = strpos($html, $key === null ? '<section' : 'data-bs-lazy="bsEmailTpl"');
            expect($body)->toBeInt();
            $key === null ? expect($found[0][0][1])->toBeGreaterThan($body) : expect($found[0][0][1])->toBeLessThan($body);
        }
        // in an editor with the translate button, «Dừng» takes its place and the note says the run
        expect(preg_match_all('/\sdata-mt-ai-ed-stop(?=[\s=>])/', $html))->toBe($key !== null && $button ? 1 : 0)
            ->and(preg_match_all('/\sdata-mt-ai-note(?=[\s=>])/', $html))->toBe($key !== null && $button ? 1 : 0);
        expect(preg_match('/\sdata-mt-ai(?=[\s=])/', $html))->toBe($button ? 1 : 0)
            ->and(preg_match('/<button\b(?:[^>"]|"[^"]*")*\sdata-mt-back(?=[\s=])/', $html))->toBe($key === null ? 0 : 1);
    });
})->with([
    'the list' => [null, true],
    'a mail in several languages' => ['contact', true],
    'a mail the platform words' => ['reset', false],
    'a mail in one language' => ['ntf_contact', false],
]);

it('purges no page at the edge when a mail is switched, translated, saved or put back', function (): void {
    mtAiOn();
    $member = mtAiMember();
    $edge = edgeCacheRecorder();
    mtAiOpen(fn (Testable $c) => $c->call('toggle', 'contact'), $member);
    mtAiOpen(fn () => mtAiPut(), $member);
    mtAiOpen(fn (Testable $c) => expect(mtAiReturned($c->call('aiPart', 'contact', 'en'))['ok'])->toBeTrue()->and(mtAiMarks())->toBe(['contact' => ['en']]), $member);
    mtAiOpen(fn () => mtAiPut('contact', 'en', 'Thanks', '<p>Thanks</p>'), $member);
    mtAiOpen(function (): void {
        expect(mtAiMarks())->toBe([])->and(app(MailTemplates::class)->isOff('contact'))->toBeTrue();
        app(MailTemplateStore::class)->add('contact', 'ja', 'ありがとう', '<p>こんにちは</p>', true);
    }, $member);
    mtAiOpen(fn () => app(MailTemplateStore::class)->forget('contact'), $member);
    expect($edge->calls)->toBe([]);

    // the recorder does see a setting a visitor's page reads
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('seo', 'config', ['template' => '%tieu-de%']));
    expect($edge->calls)->toHaveCount(1);
});

/** Another request stores the website's first email.$key setting right after this one looked for it and found none. @param array<string, mixed> $value */
function mtAiFirstRow(string $key, array $value): void
{
    $stored = false;
    DB::listen(function (QueryExecuted $query) use (&$stored, $key, $value): void {
        if ($stored || ! str_contains($query->sql, 'site_settings') || ! str_contains($query->sql, 'for update') || ! in_array($key, $query->bindings, true)) {
            return;
        }
        $stored = true;
        DB::connection('pgsql_admin')->table('site_settings')->insert([
            'site_id' => 1, 'group_name' => 'email', 'key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now(),
        ]);
    });
}

it('keeps a paid translation when a colleague\'s first switch is stored at the same moment, and the switch too', function (): void {
    mtAiOn();
    $member = mtAiMember();
    mtAiOpen(fn () => mtAiPut(), $member);
    mtAiFirstRow('templates', ['off' => ['contact']]);
    mtAiOpen(function (Testable $c): void {
        $part = mtAiReturned($c->call('aiPart', 'contact', 'en'));
        expect($part)->toMatchArray(['ok' => true, 'message' => ''])->and($part['words'])->toBeGreaterThan(0)->and(mtAiUsed())->toBe($part['words']);
    }, $member);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        expect(mtAiCopy('contact', 'en')?->subject)->toBe('Thank you {customer_name}')
            ->and(app(SettingsRepository::class)->get('email', 'templates'))->toEqual(['off' => ['contact'], 'ai' => ['contact' => ['en']]])
            ->and(SiteSetting::query()->where('key', 'templates')->sole()->updated_by)->toBe($member->id);
    });
});

it('asks a change again with the row another request stored first, and leaves that row when there is nothing to write', function (): void {
    mtAiFirstRow('templates', ['ai' => ['contact' => ['en']]]);
    app(Tenancy::class)->enter(1, function (): void {
        app(MailTemplateStore::class)->setOff('contact', true);
        expect(app(SettingsRepository::class)->get('email', 'templates'))->toEqual(['off' => ['contact'], 'ai' => ['contact' => ['en']]]);
    });

    mtAiFirstRow('dns', ['token' => 'theirs']);
    app(Tenancy::class)->enter(1, function (): void {
        $settings = app(SettingsRepository::class);
        expect($settings->change('email', 'dns', fn (?array $value): ?array => $value === null ? ['token' => 'mine'] : null))->toBeNull()
            ->and($settings->get('email', 'dns'))->toBe(['token' => 'theirs']);
        // nobody else: the first row is this one, asked for once, and none is left when nothing is written
        $asked = 0;
        $change = function (?array $value) use (&$asked): array {
            $asked++;

            return [];
        };
        expect($settings->change('email', 'other', $change))->toBe([])->and($asked)->toBe(1)
            ->and($settings->get('email', 'other'))->toBe([])
            ->and($settings->change('email', 'none', fn (): ?array => null))->toBeNull()
            ->and(SiteSetting::query()->where('group_name', 'email')->pluck('key')->sort()->values()->all())->toBe(['dns', 'other', 'templates']);
    });
});

it('says that few words are left before how far the open language is', function (): void {
    mtAiOn();
    $member = mtAiMember();
    $words = 0;
    mtAiOpen(function (Testable $c) use (&$words): void {
        mtAiPut();
        $words = mtAiReturned($c->call('aiPlan', 'contact', 'en'))['words'];
    }, $member);
    aiWordsPlan($words + 1);
    mtAiOpen(fn (Testable $c) => expect(mtAiReturned($c->call('aiPart', 'contact', 'en')))->toMatchArray(['ok' => true, 'left' => 1]), $member);
    mtAiOpen(fn (Testable $c) => $c->call('open', 'contact')->assertSee(__('admin.mt_ln_low', ['left' => 1]))->assertDontSee(__('admin.mt_ln_src', ['lang' => 'Việt', 'count' => 2])), $member);
});

it('reads the marks with the switches: no query more for them', function (): void {
    $member = mtAiMember();
    app(Tenancy::class)->enter(1, function () use ($member): void {
        // as a new page load: the setting is read again
        $draw = function () use ($member): int {
            app(MailTemplates::class)->forgetFlags();

            return countQueries(fn () => Livewire::actingAs($member)->test(EmailTemplates::class));
        };
        mtAiPut();
        mtAiPut('contact', 'en', 'Thanks', '<p>Thanks</p>');
        $draw();
        $plain = $draw();
        foreach (['welcome', 'pwchanged', 'team_invite'] as $key) {
            app(MailTemplateStore::class)->add($key, 'en', 'Thanks', '<p>Thanks</p>', true);
        }
        expect($draw())->toBe($plain);
    });
});
