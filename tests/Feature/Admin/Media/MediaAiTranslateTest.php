<?php

use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of the media library's file drawer (board 12): the picture's
 * description and title translated by AI (faked here, never a real call) from the source language of the
 * FORM into boxes still empty, handed back to the form and stored only by «Lưu». Charged for the boxes
 * handed back; a refusal, a fault, a box filled or a file deleted meanwhile charges nothing.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    app()->setLocale('vi');
    Cache::flush();
    // a written part keeps its slot until the commit, and each of these tests is one transaction
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.translate.concurrent' => 3, 'bs-ai.translate.platform' => 3]);
});

afterEach(function (): void {
    app(UpgradeInvitation::class)->set(false);
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

const MAI_ALT = 'Máy phay CNC đứng trong xưởng';
const MAI_TITLE = 'Máy phay VMC';

/** @param  array<string, mixed>  $attrs */
function maiFile(array $attrs = [], int $site = 1): Media
{
    return app(Tenancy::class)->enter($site, fn () => Media::query()->create($attrs + [
        'collection' => 'library', 'slug' => 'may-phay', 'hash' => hash('sha256', $site.'may-phay'), 'storage_key' => "s{$site}/library/may-phay.png",
        'original_filename' => 'may-phay.png', 'mime' => 'image/png', 'size' => 1000, 'width' => 1600, 'height' => 1200,
        'alt' => ['vi' => MAI_ALT], 'title' => ['vi' => MAI_TITLE],
    ]));
}

/** @param  list<string>  $rights */
function maiUser(array $rights = ['media.view', 'media.upload'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'mai-editor', $rights));

    return $user->fresh() ?? $user;
}

/** The website also writes in these languages. Call inside the site. */
function maiLanguages(string ...$codes): void
{
    foreach ($codes as $code) {
        SiteLocale::query()->updateOrCreate(['locale' => $code], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    }
    app(SiteLanguages::class)->forget();
}

/** The AI answers "EN: <text>" for each text; $meanwhile runs while it works. */
function maiFake(?Closure $meanwhile = null): void
{
    TextTranslationAgent::fake(function (string $prompt) use ($meanwhile): array {
        $meanwhile?->__invoke();

        return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
    });
}

/** The AI is called and gives $answer (or throws it). */
function maiAnswers(mixed $answer): void
{
    TextTranslationAgent::fake(fn (): array => $answer instanceof Throwable ? throw $answer : ['translations' => $answer]);
}

function maiOpen(User $user, Media $file): Testable
{
    return Livewire::actingAs($user)->test(Library::class)->call('openDetail', $file->ulid);
}

/** @return array<string, mixed> what the browser gets back from aiFill() */
function maiFill(Testable $page, mixed $item, mixed $code, mixed $after = []): array
{
    return $page->call('aiFill', $item, $code, $after)->effects['returns'][0] ?? [];
}

/** What the ledger holds as used, read inside the test's own transaction. */
function maiCharged(): int
{
    return app(AiWordQuota::class)->state()['used'];
}

/** @return list<string> status:code of each recorded call */
function maiCalls(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->get(['status', 'error_code'])
        ->map(fn (object $row): string => $row->status.':'.$row->error_code)->all();
}

/** The start $start of the chip's sentence (or of another, $key), as the page hands it to the drawer's script. */
function maiTip(string $start, string $key = 'quotaTip'): string
{
    return substr((string) Js::from([$key => $start]), strlen("JSON.parse('{"), -strlen('\\u0022}\')'));
}

it('translates the empty description and title into the form, charges the words sent, and stores nothing before «Lưu»', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile();
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $page = maiOpen($user, $file);
        $got = maiFill($page, $file->ulid, 'en');
        $words = AiWordQuota::words([MAI_ALT, MAI_TITLE]);

        expect($got['ok'])->toBeTrue()
            ->and($got['texts'])->toBe(['alt' => 'EN: '.MAI_ALT, 'title' => 'EN: '.MAI_TITLE])
            ->and($got['words'])->toBe($words)
            ->and($got['lines'])->toBe([])
            ->and($got['left'])->toBe(app(AiWordQuota::class)->state()['left'])
            ->and(maiCharged())->toBe($words)
            ->and($file->fresh()->alt)->toBe(['vi' => MAI_ALT]);

        // the browser puts them in the boxes; the person saves
        $page->set('detailAlt.en', $got['texts']['alt'])->set('detailTitle.en', $got['texts']['title'])->call('saveDetail')->assertHasNoErrors();
        expect($file->fresh()->alt)->toEqual(['vi' => MAI_ALT, 'en' => 'EN: '.MAI_ALT])
            ->and($file->fresh()->title)->toEqual(['vi' => MAI_TITLE, 'en' => 'EN: '.MAI_TITLE]);
    });
    expect(maiCalls())->toBe(['ok:']);
});

it('tells the AI that the texts are a picture\'s, and which one is its title', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile();
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        maiFill(maiOpen($user, $file), $file->ulid, 'en');
    });
    TextTranslationAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains((string) $prompt->agent->instructions(), 'one picture of a website')
        && str_contains((string) $prompt->agent->instructions(), '- 2: the picture title;'));
});

it('sends the source as it stands in the form, not yet saved', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile(['alt' => [], 'title' => []]);
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $page = maiOpen($user, $file)->set('detailAlt.vi', '  Máy tiện  ');
        expect(maiFill($page, $file->ulid, 'en')['texts'])->toBe(['alt' => 'EN: Máy tiện']);
        expect(maiCharged())->toBe(2);
    });
});

it('fills only the empty boxes and charges only their words', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile(['title' => ['vi' => MAI_TITLE, 'en' => 'My own title']]);
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en', 'ja');
        $page = maiOpen($user, $file);
        expect(maiFill($page, $file->ulid, 'en')['texts'])->toBe(['alt' => 'EN: '.MAI_ALT])
            ->and(maiCharged())->toBe(AiWordQuota::words([MAI_ALT]));

        // typed in the form, not saved: as filled as a stored one
        $page->set('detailAlt.ja', 'フライス盤')->set('detailTitle.ja', 'VMC');
        $before = maiCharged();
        $got = maiFill($page, $file->ulid, 'ja');
        expect($got['ok'])->toBeFalse()->and($got['message'])->toBe(__('entries.ai.err_filled', ['lang' => 'Tiếng Nhật']))
            ->and($got['texts'])->toBe([])->and(maiCharged())->toBe($before);
    });
    // the words of a filled box never leave for the AI
    TextTranslationAgent::assertNotPrompted(fn (AgentPrompt $prompt): bool => in_array(MAI_TITLE, (array) json_decode($prompt->prompt, true), true));
});

it('fills again a box the person has just emptied', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile(['alt' => ['vi' => MAI_ALT, 'en' => 'Old words'], 'title' => []]);
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        expect(maiFill(maiOpen($user, $file)->set('detailAlt.en', ' '), $file->ulid, 'en')['texts'])->toBe(['alt' => 'EN: '.MAI_ALT]);
    });
});

it('leaves out a box somebody filled while the AI was working, and does not charge it', function (): void {
    $user = maiUser();
    $file = maiFile();
    maiFake(fn () => Media::query()->whereKey($file->id)->first()->update(['title' => ['vi' => MAI_TITLE, 'en' => 'Typed by Lan']]));
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $got = maiFill(maiOpen($user, $file), $file->ulid, 'en');
        expect($got['texts'])->toBe(['alt' => 'EN: '.MAI_ALT])
            ->and($got['words'])->toBe(AiWordQuota::words([MAI_ALT]))
            ->and($got['lines'])->toBe([__('admin.ai_form.filled', ['lang' => 'Tiếng Anh', 'count' => 1])])
            ->and(maiCharged())->toBe(AiWordQuota::words([MAI_ALT]));
    });
});

it('counts toward the pause what the AI left out, not a box somebody filled while it worked', function (bool $leftOut): void {
    $user = maiUser();
    $file = maiFile();
    $ai = app(AiGateway::class);
    foreach (range(1, 4) as $ignored) { // one more pauses the website
        $ai->failed(AiTask::Translate, 1);
    }
    // the short title alone is handed back either way: under half of the words sent
    $leftOut
        ? maiAnswers(['', 'EN title'])
        : maiFake(fn () => Media::query()->whereKey($file->id)->first()->update(['alt' => ['vi' => MAI_ALT, 'en' => 'Typed by Lan']]));
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $got = maiFill(maiOpen($user, $file), $file->ulid, 'en');
        expect(array_keys($got['texts']))->toBe(['title'])->and($got['words'])->toBe(AiWordQuota::words([MAI_TITLE]));
    });

    expect($ai->pausedFor(AiTask::Translate, 1) > 0)->toBe($leftOut);
})->with(['the AI left it out' => [true], 'somebody filled it' => [false]]);

it('charges nothing when every box was filled, or the file deleted, while the AI was working', function (string $case, string $call): void {
    $user = maiUser();
    $file = maiFile();
    maiFake(function () use ($file, $case): void {
        $row = Media::query()->whereKey($file->id)->first();
        $case === 'gone' ? $row->delete() : $row->update(['alt' => ['vi' => MAI_ALT, 'en' => 'Lan'], 'title' => ['vi' => MAI_TITLE, 'en' => 'Lan']]);
    });
    app(Tenancy::class)->enter(1, function () use ($user, $file, $case): void {
        maiLanguages('en');
        $got = maiFill(maiOpen($user, $file), $file->ulid, 'en');
        expect($got['ok'])->toBeFalse()->and($got['texts'])->toBe([])->and($got['words'])->toBe(0)
            ->and($got['tone'])->toBe($case === 'gone' ? 'error' : 'warn')
            ->and($got['message'])->toBe($case === 'gone' ? __('admin.ai_form.gone') : __('entries.ai.err_filled', ['lang' => 'Tiếng Anh']))
            ->and(maiCharged())->toBe(0);
    });
    expect(maiCalls())->toBe([$call]);
})->with([['gone', 'skipped:gone'], ['filled', 'skipped:filled']]);

it('charges only the texts that came back, and says the rest stay empty', function (): void {
    maiAnswers(['CNC milling machine', ' ']);
    $user = maiUser();
    $file = maiFile();
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $got = maiFill(maiOpen($user, $file), $file->ulid, 'en');
        expect($got['texts'])->toBe(['alt' => 'CNC milling machine'])
            ->and($got['lines'])->toBe([__('admin.ai_form.not_back', ['lang' => 'Tiếng Anh', 'count' => 1])])
            ->and(maiCharged())->toBe(AiWordQuota::words([MAI_ALT]));
    });
});

it('charges nothing for a fault or an empty answer', function (mixed $answer): void {
    maiAnswers($answer);
    $user = maiUser();
    $file = maiFile();
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $got = maiFill(maiOpen($user, $file), $file->ulid, 'en');
        expect($got['ok'])->toBeFalse()->and($got['message'])->toBe(__('entries.ai.err_failed'))->and($got['texts'])->toBe([])->and(maiCharged())->toBe(0);
    });
    expect(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
})->with([
    'a fault' => fn () => new RuntimeException('provider down'),
    'nothing' => fn () => ['', ' '],
]);

it('keeps a translation to what its box holds, on one line', function (): void {
    maiAnswers(["One\nline ".str_repeat('word ', 60), str_repeat('title ', 40)]);
    $user = maiUser();
    $file = maiFile();
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $got = maiFill(maiOpen($user, $file), $file->ulid, 'en');
        expect($got['texts']['alt'])->toStartWith('One line word')->not->toContain("\n")
            ->and(mb_strlen($got['texts']['alt']))->toBeLessThanOrEqual(Media::ALT_MAX_LENGTH)
            ->and(mb_strlen($got['texts']['title']))->toBeLessThanOrEqual(Media::TITLE_MAX_LENGTH)
            ->and($got['lines'])->toBe([__('admin.ai_form.cut', ['lang' => 'Tiếng Anh', 'count' => 2])]);
    });
});

it('refuses the whole run before any word is spent when its languages need more than is left', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile();
    $one = AiWordQuota::words([MAI_ALT, MAI_TITLE]);
    aiWordsPlan($one * 2 - 1);
    app(Tenancy::class)->enter(1, function () use ($user, $file, $one): void {
        maiLanguages('en', 'ja');
        $page = maiOpen($user, $file);
        $got = maiFill($page, $file->ulid, 'en', ['ja']);
        expect($got['message'])->toBe(__('entries.ai.err_quota_month', ['words' => $one * 2, 'left' => $one * 2 - 1]))->and(maiCharged())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();

        expect(maiFill($page, $file->ulid, 'en')['ok'])->toBeTrue()
            // one language took its words; the other no longer fits
            ->and(maiFill($page, $file->ulid, 'ja')['message'])->toBe(__('entries.ai.err_quota_month', ['words' => $one, 'left' => $one - 1]))
            ->and(maiCharged())->toBe($one);
    });
});

it('refuses without a source description, with a source too long, and in plain words', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile(['alt' => []]);
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $page = maiOpen($user, $file);
        expect(maiFill($page, $file->ulid, 'en')['message'])->toBe(__('media.drw.ai_need_source', ['name' => 'Tiếng Việt']));
        $page->set('detailAlt.vi', str_repeat('a ', 200));
        expect(maiFill($page, $file->ulid, 'en')['message'])->toBe(__('media.drw.alt_long', ['max' => Media::ALT_MAX_LENGTH]));
        $page->set('detailAlt.vi', ['forged']);
        expect(maiFill($page, $file->ulid, 'en')['ok'])->toBeFalse();
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('takes only another language of the website, and only the file that is open', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile();
    $other = maiFile(['slug' => 'khac', 'hash' => hash('sha256', 'khac'), 'storage_key' => 's1/library/khac.png']);
    $foreign = maiFile([], 2);
    app(Tenancy::class)->enter(1, function () use ($user, $file, $other, $foreign): void {
        maiLanguages('en');
        $page = maiOpen($user, $file);
        foreach (['vi', 'fr', '', null, 5, ['en']] as $code) {
            expect(maiFill($page, $file->ulid, $code)['message'])->toBe(__('entries.ai.err_language'));
        }
        expect(maiFill($page, $file->ulid, 'en', ['fr'])['message'])->toBe(__('entries.ai.err_language'))
            ->and(maiFill($page, $file->ulid, 'en', ['en'])['message'])->toBe(__('entries.ai.err_language'));
        foreach ([$other->ulid, $foreign->ulid, '', null, ['x']] as $item) {
            expect(maiFill($page, $item, 'en')['message'])->toBe(__('admin.ai_form.gone'));
        }
        // another website's file never opens, so its ulid is never the open one
        expect(maiFill(maiOpen($user, $foreign), $foreign->ulid, 'en')['message'])->toBe(__('admin.ai_form.gone'));
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a file in the Trash and one that is no picture', function (): void {
    maiFake();
    $user = maiUser(['media.view', 'media.upload', 'media.delete.any']);
    $file = maiFile();
    $pdf = maiFile(['slug' => 'pdf', 'hash' => hash('sha256', 'pdf'), 'storage_key' => 's1/library/a.pdf', 'mime' => 'application/pdf']);
    app(Tenancy::class)->enter(1, function () use ($user, $file, $pdf): void {
        maiLanguages('en');
        $file->delete();
        foreach ([$file, $pdf] as $one) {
            $page = maiOpen($user, $one)->assertSet('pickerDetailUlid', $one->ulid)->assertDontSeeHtml('data-ai-translate');
            expect(maiFill($page, $one->ulid, 'en')['message'])->toBe(__('admin.ai_form.gone'));
        }
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('offers and does nothing for a member who may only look', function (): void {
    maiFake();
    $user = maiUser(['media.view']);
    $file = maiFile();
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        maiOpen($user, $file)->assertDontSeeHtml('data-ai-translate')->assertDontSeeHtml('data-ai-locked')->call('aiFill', $file->ulid, 'en')->assertForbidden();
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('works in a support session, as the other editors do', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile();
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($user);
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        app(SupportSession::class)->start($user, $user, 1, 'Kiểm tra', now()->addMinutes(30));
        $page = maiOpen($user, $file)->assertSeeHtml('data-ai-translate');
        expect(app(SupportSession::class)->active())->toBeTrue()->and(maiFill($page, $file->ulid, 'en')['ok'])->toBeTrue();
    });
});

it('draws the month\'s words and the button on a website in several languages', function (): void {
    $user = maiUser();
    $file = maiFile();
    aiWordsPlan(12345);
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        // one language: nothing to translate into
        maiOpen($user, $file)->assertDontSeeHtml('data-ai-translate')->assertDontSeeHtml('data-ai-quota');
        maiLanguages('en', 'ja');
        maiOpen($user, $file)->assertSeeHtml('data-ai-translate')->assertSeeHtml('data-ai-quota')->assertSee('Dịch sang 2 ngôn ngữ')->assertSee('Còn 12.345 từ AI')
            ->assertSee('Đây là bản nguồn — viết mô tả chuẩn rồi bấm Dịch để điền sẵn 2 ngôn ngữ còn lại.')
            ->assertSee(maiTip('Gói AI words 12345 · còn :left từ AI trong tháng'), false)
            ->assertDontSeeHtml('data-ai-locked');
    });
});

it('draws the lock with the way to a higher plan, or nothing while the invitation is off, and refuses either way', function (): void {
    maiFake();
    $user = maiUser(['media.view', 'media.upload', 'billing.manage', 'settings.manage']);
    $file = maiFile();
    aiWordsPlan(0);
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        app(UpgradeInvitation::class)->set(false);
        maiOpen($user, $file)->assertDontSeeHtml('data-ai-translate')->assertDontSeeHtml('data-ai-locked')
            ->assertSee('Đây là bản nguồn — viết mô tả ở đây, các bản khác tự nhập.');

        app(UpgradeInvitation::class)->set(true);
        $page = maiOpen($user, $file)->assertDontSeeHtml('data-ai-translate')->assertDontSeeHtml('data-ai-quota')->assertSeeHtml('data-ai-locked')
            ->assertSeeHtml('aria-describedby="mdrw-ai-lock"')
            ->assertSee('Dịch tự động điền sẵn các bản ngôn ngữ còn lại. Gói hiện tại chưa có tính năng Dịch.')->assertSee('Xem gói nâng cấp')->assertSeeHtml('/admin/settings/plan-usage#pu-plans"')->assertDontSeeHtml('data-plan-lock-ask');
        // the lock's mark of the message, as the page hands it to the script
        preg_match('/ d="([^"]+)"/', Blade::render('<x-bs-admin::icon name="ri-lock" />'), $lock);
        expect($page->html())->toMatch('/lockMark.{0,400}'.preg_quote($lock[1], '/').'/s');
        expect(maiFill($page, $file->ulid, 'en')['message'])->toBe(__('catalog.ai.locked'));
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('names in the lock\'s message the button drawn beside it, and none where no button is drawn', function (): void {
    maiFake();
    $owner = maiUser(['media.view', 'media.upload', 'billing.manage', 'settings.manage']);
    $file = maiFile();
    aiWordsPlan(0);
    app(Tenancy::class)->enter(1, function () use ($owner, $file): void {
        maiLanguages('en');
        app(UpgradeInvitation::class)->set(true);
        maiOpen($owner, $file)->assertSeeHtml('data-plan-lock-cta')
            ->assertSee(maiTip('Gói hiện tại chưa có tính năng Dịch — bấm "Xem gói nâng cấp" ở ngay cạnh.', 'locked'), false);

        // no way to reach the support desk: nothing leads there
        config(['support.mailbox' => '', 'mail.from.address' => '']);
        maiOpen($owner, $file)->assertSeeHtml('data-ai-locked')->assertDontSeeHtml('data-plan-lock-cta')->assertDontSeeHtml('data-plan-lock-ask')
            ->assertSee(maiTip('Gói hiện tại chưa có tính năng Dịch.', 'locked'), false);
    });
});

it('tells a member who does not handle the payments whom to ask, and offers no plan', function (): void {
    maiFake();
    $user = maiUser(['media.view', 'media.upload', 'settings.manage']);
    $file = maiFile();
    aiWordsPlan(0);
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        app(UpgradeInvitation::class)->set(true);
        maiOpen($user, $file)->assertSeeHtml('data-ai-locked')->assertSeeHtml('data-plan-lock-ask')->assertSee(__('admin.pu.ask_billing'))
            ->assertDontSeeHtml('data-plan-lock-cta')->assertDontSee('Xem gói nâng cấp')
            ->assertSeeHtml(trim((string) Js::from(__('form_builder.ai.lock_toast_ask')), "'"));
    });
});

it('opens to words bought once on a plan without AI words', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile();
    aiWordsPlan(0);
    aiWordsBought(100);
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        app(UpgradeInvitation::class)->set(true);
        // words bought on top carry over: the chip's sentence tells them apart and no longer says «trong tháng»
        $page = maiOpen($user, $file)->assertSeeHtml('data-ai-translate')->assertSee('Còn 100 từ AI')
            ->assertSee(maiTip('Gói AI words 0 · còn :left từ AI, trong đó từ mua thêm còn :lots'), false);
        expect(maiFill($page, $file->ulid, 'en')['left'])->toBe(100 - AiWordQuota::words([MAI_ALT, MAI_TITLE]));
    });
});

it('names the bought words in what is left when they are too few for the whole run', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile();
    $one = AiWordQuota::words([MAI_ALT, MAI_TITLE]);
    aiWordsPlan(0);
    aiWordsBought($one + 1);
    app(Tenancy::class)->enter(1, function () use ($user, $file, $one): void {
        maiLanguages('en', 'ja');
        expect(maiFill(maiOpen($user, $file), $file->ulid, 'en', ['ja'])['message'])
            ->toBe(__('entries.ai.err_quota', ['words' => $one * 2, 'left' => $one + 1]))
            ->and(maiCharged())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('draws the button without the chip and refuses while the platform has no AI', function (): void {
    config(['ai.providers.anthropic.key' => '']);
    $user = maiUser();
    $file = maiFile();
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $page = maiOpen($user, $file)->assertSeeHtml('data-ai-translate')->assertDontSeeHtml('data-ai-quota')
            ->assertSee('Đây là bản nguồn — viết mô tả ở đây, các bản khác tự nhập.');
        expect(maiFill($page, $file->ulid, 'en')['message'])->toBe(__('entries.ai.off'));
    });
});

it('never lets an untouched AI text take the place of words somebody saved meanwhile', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile();
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en');
        $lan = ['alt' => ['vi' => MAI_ALT, 'en' => 'Typed by Lan'], 'title' => ['vi' => MAI_TITLE, 'en' => 'Lan\'s title']];
        $page = maiOpen($user, $file);
        $texts = maiFill($page, $file->ulid, 'en')['texts'];
        $file->fresh()->update($lan);

        // the description as the AI gave it, the title changed by the person: their own save, as before
        $page->set('detailAlt.en', $texts['alt'])->set('detailTitle.en', 'My title')->call('saveDetail')
            ->assertSet('toast', __('media.drw.ai_theirs', ['names' => 'Tiếng Anh']))->assertSet('detailAlt.en', 'Typed by Lan')->assertSet('detailAi', []);
        expect($file->fresh()->alt['en'])->toBe('Typed by Lan')->and($file->fresh()->title['en'])->toBe('My title');
    });
});

it('still knows an AI text of an earlier run after another box of that language was filled again', function (): void {
    maiFake();
    $user = maiUser();
    $file = maiFile();
    $tenancy = app(Tenancy::class);
    // each request commits on its own: the lock of the first run goes with its commit
    [$page, $first] = $tenancy->enter(1, function () use ($user, $file): array {
        maiLanguages('en');
        $page = maiOpen($user, $file);

        return [$page, maiFill($page, $file->ulid, 'en')['texts']];
    });
    $again = $tenancy->enter(1, function () use ($page, $first, $file): array {
        $page->set('detailAlt.en', '')->set('detailTitle.en', $first['title']);

        return maiFill($page, $file->ulid, 'en')['texts'];
    });
    expect(array_keys($again))->toBe(['alt']);

    $tenancy->enter(1, function () use ($page, $again, $file): void {
        $file->fresh()->update(['title' => ['vi' => MAI_TITLE, 'en' => 'Lan\'s title']]);
        $page->set('detailAlt.en', $again['alt'])->call('saveDetail');
        expect($file->fresh()->title['en'])->toBe('Lan\'s title')->and($file->fresh()->alt['en'])->toBe($again['alt']);
    });
});

it('opens the drawer with at most three more queries for the month\'s words', function (): void {
    $user = maiUser();
    $file = maiFile();
    app(Tenancy::class)->enter(1, function () use ($user, $file): void {
        maiLanguages('en', 'ja');
        $page = Livewire::actingAs($user)->test(Library::class);
        $count = function (bool $on) use ($page, $file): int {
            config(['ai.providers.anthropic.key' => $on ? 'test-placeholder-not-a-key' : '']);
            $page->call('closeDetail');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page->call('openDetail', $file->ulid);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count(false); // what the first opening reads once is read
        $off = $count(false);
        expect($count(true) - $off)->toBeGreaterThan(0)->toBeLessThanOrEqual(3);
    });
});
