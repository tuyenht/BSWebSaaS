<?php

use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Forms\FormAiItem;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Js;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of the form editor (board 15): AI (laravel/ai, faked here, never
 * a real call) fills the texts another language misses — the form's name, its thank-you sentence, each
 * label and each choice — from the SAVED main language, stored at once the way a save in that language
 * stores them. A text that is there is never written over, a colleague's written while the AI worked
 * included; the month's AI words are charged for exactly the texts filled; the consent sentence is never
 * sent. Every endpoint sits behind the gate of a save. While the plan gives no AI words the editor draws
 * the board's lock.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

/** The provider's key set, and the AI answering each text with $answer (by default "EN: <text>"); null is an empty answer, which stores nothing for that text. */
function faiOn(?Closure $answer = null, ?Closure $meanwhile = null): void
{
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    $answer ??= fn (string $text): string => 'EN: '.$text;
    TextTranslationAgent::fake(function (string $prompt) use ($answer, $meanwhile): array {
        if ($meanwhile !== null) {
            $meanwhile();
        }

        return ['translations' => array_map(fn (string $text): string => $answer($text) ?? '', json_decode($prompt, true))];
    });
}

/** @param  list<string>  $permissions */
function faiMember(array $permissions = ['forms.view', 'forms.manage'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'fai-'.md5(implode(',', $permissions)), $permissions));

    return $user->fresh() ?? $user;
}

function faiLanguages(string ...$codes): void
{
    foreach ($codes as $code) {
        SiteLocale::query()->updateOrCreate(['locale' => $code], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    }
    app(SiteLanguages::class)->forget();
}

/** A form whose English version has its name, one label and one choice of three; the consent box in Vietnamese only. */
function faiForm(string $key = 'bao-gia'): Form
{
    $form = Form::query()->create(['key' => $key, 'name' => ['vi' => 'Yêu cầu báo giá', 'en' => 'Quote request'],
        'success_message' => ['vi' => "Cảm ơn bạn!\nChúng tôi gọi lại ngay."], 'status' => 'active', 'notify_emails' => ['kinhdoanh@congty.vn']]);
    $form->fields()->create(['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên', 'en' => 'Name'], 'is_required' => true, 'sort_order' => 1]);
    $form->fields()->create(['key' => 'material', 'type' => 'select', 'label' => ['vi' => 'Vật liệu'], 'is_required' => false, 'sort_order' => 2,
        'options' => ['choices' => [['value' => 'inox', 'label' => ['vi' => 'Thép không gỉ']], ['value' => 'nhom', 'label' => ['vi' => 'Nhôm', 'en' => 'Aluminium']], ['value' => 'dong', 'label' => ['vi' => 'Đồng đỏ']]]]]);
    $form->fields()->create(['key' => 'consent', 'type' => 'checkbox', 'label' => ['vi' => 'Tôi đồng ý xử lý dữ liệu'], 'is_required' => true, 'sort_order' => 3]);

    return $form;
}

/** @return list<string> what faiForm()'s English version misses */
function faiGaps(): array
{
    return ["Cảm ơn bạn!\nChúng tôi gọi lại ngay.", 'Vật liệu', 'Thép không gỉ', 'Đồng đỏ'];
}

/** @return list<string> every text of faiForm() a language with nothing misses */
function faiAll(): array
{
    return ['Yêu cầu báo giá', "Cảm ơn bạn!\nChúng tôi gọi lại ngay.", 'Họ tên', 'Vật liệu', 'Thép không gỉ', 'Nhôm', 'Đồng đỏ'];
}

function faiOpen(User $member, Form $form, string $locale = 'vi'): Testable
{
    return Livewire::actingAs($member)->test(FormEditor::class, ['ulid' => $form->ulid, 'locale' => $locale]);
}

function faiReturned(Testable $c): mixed
{
    return $c->effects['returns'][0] ?? null;
}

/** The status a JSON action that threw answers with (the browser reads it as a failure), or null. */
function faiThrew(Testable $c): ?int
{
    return faiReturned($c) === null ? ($c->effects['returnsMeta'][0]['status'] ?? null) : null;
}

/** @return array{name: string, success: string, labels: array<string, string>, choices: list<string>} the version of $locale as stored */
function faiVersion(Form $form, string $locale): array
{
    $form = Form::query()->with('fields')->findOrFail($form->id);
    $labels = [];
    $choices = [];
    foreach ($form->fields as $field) {
        $labels[$field->key] = FormDraft::own($field->label, $locale);
        foreach ($field->options['choices'] ?? [] as $choice) {
            $choices[] = FormDraft::own($choice['label'], $locale);
        }
    }

    return ['name' => FormDraft::own($form->name, $locale), 'success' => FormDraft::own($form->success_message, $locale), 'labels' => $labels, 'choices' => $choices];
}

/** The AI words of the current site's customer (tenant 1), read in the test's own transaction. */
function faiUsed(): int
{
    return (int) DB::table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used');
}

/** What the browser draws for a language of the bar. */
function faiKind(Testable $c, string $code): string
{
    return collect($c->get('langBar'))->firstWhere('code', $code)['kind'];
}

it('fills only the texts a partly written language misses, stores them at once and charges exactly those', function (): void {
    faiOn();
    $member = faiMember();

    $form = app(Tenancy::class)->enter(1, function () use ($member): Form {
        faiLanguages('en');
        $form = faiForm();
        $words = AiWordQuota::words(faiGaps());

        $c = faiOpen($member, $form, 'en');
        expect($c->get('aiBar')['label'])->toBe('Dịch bản Tiếng Anh')
            ->and($c->get('aiBar')['why'])->toBeNull()
            ->and($c->get('aiBar')['replace'])->toBeFalse()
            ->and($c->get('aiBar')['tip'])->toStartWith('Dùng khoảng '.$words.' từ AI')
            ->and($c->get('aiBar')['tip'])->toEndWith('Chỉ điền ô còn trống.')
            ->and($c->html())->toContain('data-ai-translate');
        $c->call('aiTranslate', 'en');
        $result = faiReturned($c);
        expect($result['ok'] ? 'ok' : $result['message'])->toBe('ok')
            ->and($result['words'])->toBe($words)
            ->and($result['message'])->toStartWith('Đã dịch bản Tiếng Anh — dùng '.$words.' từ AI')
            ->and($result['lines'])->toBe(['Bản Tiếng Anh: dịch 4 đoạn chữ']);
        $c->assertRedirect(route('admin.form-builder.edit', ['ulid' => $form->ulid, 'locale' => 'en']));

        expect(faiVersion($form, 'en'))->toBe([
            'name' => 'Quote request',
            'success' => "EN: Cảm ơn bạn!\nChúng tôi gọi lại ngay.",
            'labels' => ['name' => 'Name', 'material' => 'EN: Vật liệu', 'consent' => ''],
            'choices' => ['EN: Thép không gỉ', 'Aluminium', 'EN: Đồng đỏ'],
        ])
            ->and(faiVersion($form, 'vi')['choices'])->toBe(['Thép không gỉ', 'Nhôm', 'Đồng đỏ'])
            ->and(Form::query()->findOrFail($form->id)->notify_emails)->toBe(['kinhdoanh@congty.vn'])
            ->and(faiUsed())->toBe($words);
        // one call with those texts alone: never the consent sentence, nor a text the version has
        TextTranslationAgent::assertPromptedTimes(1);
        TextTranslationAgent::assertPrompted(fn ($prompt): bool => array_values(json_decode($prompt->prompt, true)) === faiGaps());

        return $form;
    });

    // marked until a member saves that language; the main language's save leaves the mark
    app(Tenancy::class)->enter(1, function () use ($member, $form): void {
        $main = faiOpen($member, $form);
        expect(faiKind($main, 'en'))->toBe('ai')
            ->and($main->get('aiBar')['why'])->toBe(__('form_builder.ai.none'))
            ->and($main->html())->toContain(__('form_builder.ai.none'));
        $main->set('success', 'Cảm ơn!')->call('save')->assertHasNoErrors()->assertReturned(true);
        expect(faiKind(faiOpen($member, $form), 'en'))->toBe('ai');

        // nothing is missing: asked anyway, nothing is called or charged
        $used = faiUsed();
        expect(faiReturned(faiOpen($member, $form, 'en')->call('aiTranslatePlan', ['en']))['message'])->toBe(__('form_builder.ai.none'))
            ->and(faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'))['ok'])->toBeFalse()
            ->and(faiUsed())->toBe($used);
        TextTranslationAgent::assertPromptedTimes(1);

        $c = faiOpen($member, $form, 'en');
        expect($c->get('success'))->toBe("EN: Cảm ơn bạn!\nChúng tôi gọi lại ngay.")->and(array_keys($c->get('aiMarks')))->toBe(['en']);
        $c->set('success', 'Thank you!')->call('save')->assertHasNoErrors()->assertReturned(true);
        expect($c->get('aiMarks'))->toBe([])->and(faiKind($c, 'en'))->not->toBe('ai');
    });
});

it('lets «Lưu» confirm a version AI made with nothing changed: the mark goes and nothing else is written', function (): void {
    faiOn();
    $member = faiMember();

    $form = app(Tenancy::class)->enter(1, function () use ($member): Form {
        faiLanguages('en', 'ja');
        $form = faiForm();
        faiOpen($member, $form, 'en')->call('aiTranslate', 'en');

        return $form;
    });

    app(Tenancy::class)->enter(1, function () use ($member, $form): void {
        $stored = fn (): array => [
            Form::query()->findOrFail($form->id)->getAttributes(),
            $form->fields()->orderBy('id')->get()->map->getAttributes()->all(),
            DB::table('audit_logs')->count(),
        ];
        $before = $stored();

        // a version nobody translated by AI, and the main language: «Lưu» has nothing to do
        foreach (['vi', 'ja'] as $locale) {
            $c = faiOpen($member, $form, $locale);
            expect($c->html())->not->toContain('data-confirm')->toMatch('/data-sb-save[^<]* aria-disabled="true"/');
            $c->call('save');
            expect($c->get('toastMsg'))->toBe('')->and(faiKind($c, 'en'))->toBe('ai');
        }

        $c = faiOpen($member, $form, 'en');
        expect($c->html())->toMatch('/data-sb-state[^>]* data-confirm/')->toMatch('/data-sb-save[^<]* aria-disabled="false"/');
        $c->call('save')->assertHasNoErrors();
        expect($c->get('toastMsg'))->toBe(__('form_builder.toast_saved'))
            ->and($c->get('aiMarks'))->toBe([])
            ->and(faiKind($c, 'en'))->toBe('saved')
            ->and($c->html())->not->toContain('data-confirm')
            ->and($stored())->toEqual($before)
            ->and(faiKind(faiOpen($member, $form), 'en'))->toBe('saved');
        // pressed again: nothing left to confirm
        $seq = $c->get('toastSeq');
        expect($c->call('save')->get('toastSeq'))->toBe($seq);
    });
});

it('keeps the mark at «Lưu» when texts were added after the page opened, and says to read them', function (): void {
    faiOn(fn (string $text): ?string => $text === 'Đồng đỏ' ? null : 'EN: '.$text);
    $member = faiMember();
    $form = app(Tenancy::class)->enter(1, function () use ($member): Form {
        faiLanguages('en');
        $form = faiForm();
        faiOpen($member, $form, 'en')->call('aiTranslate', 'en');

        return $form;
    });

    app(Tenancy::class)->enter(1, function () use ($member, $form): void {
        $c = faiOpen($member, $form, 'en');
        faiOn();
        faiOpen($member, $form, 'en')->call('aiTranslate', 'en');

        $c->call('save')->assertHasNoErrors()->assertReturned(false);
        expect($c->get('toastMsg'))->toBe(__('form_builder.toast_read_new'))
            ->and($c->get('toastTone'))->toBe('info')
            ->and(array_keys($c->get('aiMarks')))->toBe(['en'])
            ->and(faiKind($c, 'en'))->toBe('ai')
            ->and($c->get('fields')[1]['choices'])->toContain('EN: Đồng đỏ');

        $c->call('save')->assertHasNoErrors()->assertReturned(true);
        expect($c->get('toastMsg'))->toBe(__('form_builder.toast_saved'))
            ->and($c->get('aiMarks'))->toBe([])
            ->and(faiKind($c, 'en'))->toBe('saved');
    });
});

it('keeps the AI texts and their mark when a tab opened before the AI ran saves an edit', function (): void {
    faiOn();
    $member = faiMember();
    [$form, $c] = app(Tenancy::class)->enter(1, function () use ($member): array {
        faiLanguages('en');
        $form = faiForm();
        $c = faiOpen($member, $form, 'en');
        faiOpen($member, $form)->call('aiTranslatePart', 'en');

        return [$form, $c];
    });

    app(Tenancy::class)->enter(1, function () use ($form, $c): void {
        // what the open page shows: the three texts the version had, its other boxes empty
        expect($c->get('success'))->toBe('')->and($c->get('aiMarks'))->toBe([])
            ->and(faiVersion($form, 'en')['success'])->toStartWith('EN:');
        $c->set('name', 'Ask for a quote')->set('fields.1.choices', "\nAluminum")->call('save')->assertHasNoErrors();

        expect(faiVersion($form, 'en'))->toBe([
            'name' => 'Ask for a quote',
            'success' => "EN: Cảm ơn bạn!\nChúng tôi gọi lại ngay.",
            'labels' => ['name' => 'Name', 'material' => 'EN: Vật liệu', 'consent' => ''],
            'choices' => ['EN: Thép không gỉ', 'Aluminum', 'EN: Đồng đỏ'],
        ])
            ->and($c->get('toastMsg'))->toBe(__('form_builder.toast_read_new'))
            ->and($c->get('toastTone'))->toBe('info')
            ->and(array_keys($c->get('aiMarks')))->toBe(['en'])
            ->and(faiKind($c, 'en'))->toBe('ai')
            // the page shows what is stored
            ->and($c->get('success'))->toBe("EN: Cảm ơn bạn!\nChúng tôi gọi lại ngay.")
            ->and($c->get('fields')[1]['label'])->toBe('EN: Vật liệu')
            ->and($c->get('fields')[1]['choices'])->toBe("EN: Thép không gỉ\nAluminum\nEN: Đồng đỏ")
            ->and($c->instance()->changeCount())->toBe(0);

        $c->call('save')->assertHasNoErrors();
        expect($c->get('toastMsg'))->toBe(__('form_builder.toast_saved'))
            ->and($c->get('aiMarks'))->toBe([])
            ->and(array_keys(FormAiItem::marks($form->ulid, ['en'])))->toBe([]);
    });
});

it('says both that a typed choice line was left out and that there are new texts to read', function (): void {
    faiOn();
    $member = faiMember();
    [$form, $c] = app(Tenancy::class)->enter(1, function () use ($member): array {
        faiLanguages('en');
        $form = faiForm();
        $c = faiOpen($member, $form, 'en')->set('fields.1.choices', "\nAluminium\nCopper");
        faiOpen($member, $form)->set('fields.1.choices', "Thép không gỉ\nNhôm")->call('save')->assertHasNoErrors();
        faiOpen($member, $form)->call('aiTranslatePart', 'en');

        return [$form, $c];
    });

    app(Tenancy::class)->enter(1, function () use ($form, $c): void {
        $c->call('save')->assertHasNoErrors();
        expect($c->get('toastMsg'))->toBe(trans_choice('form_builder.toast_saved_dropped', 1, ['n' => 1, 'lang' => 'Tiếng Việt']).' '.__('form_builder.toast_read_new'))
            ->and($c->get('toastTone'))->toBe('info')
            ->and(faiKind($c, 'en'))->toBe('ai')
            ->and(faiVersion($form, 'en')['choices'])->toBe(['EN: Thép không gỉ', 'Aluminium']);
    });
});

it('keeps saying what an earlier run shortened while nobody has read it, and no longer what a later run filled', function (): void {
    $long = str_repeat('long answer ', 60);
    $member = faiMember();
    $form = app(Tenancy::class)->enter(1, function () use ($member, $long): Form {
        faiLanguages('en');
        $form = faiForm();
        faiOn(fn (string $text): ?string => match ($text) {
            'Thép không gỉ', 'Đồng đỏ' => $long,
            'Vật liệu' => null,
            default => 'EN: '.$text,
        });
        faiOpen($member, $form, 'en')->call('aiTranslate', 'en');

        return $form;
    });
    $lines = fn (): array => FormAiItem::marks($form->ulid, ['en'])['en']['lines'] ?? [];

    app(Tenancy::class)->enter(1, function () use ($member, $form, $long, $lines): void {
        expect($lines())->toBe([
            'Bản Tiếng Anh: dịch 3 đoạn chữ',
            __('form_builder.ai.r_left', ['count' => 1, 'lang' => 'Tiếng Việt']),
            __('form_builder.ai.r_cut', ['count' => 2]),
        ]);
        // the main language gains a field: the second run fills it and the label the first one left empty
        $form->fields()->create(['key' => 'note', 'type' => 'text', 'label' => ['vi' => 'Ghi chú'], 'is_required' => false, 'sort_order' => 4]);
        faiOn(fn (string $text): string => $text === 'Ghi chú' ? $long : 'EN: '.$text);
        $result = faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'));
        // its own report counts its own texts
        expect($result['lines'])->toBe(['Bản Tiếng Anh: dịch 2 đoạn chữ', __('form_builder.ai.r_cut', ['count' => 1])]);
    });

    app(Tenancy::class)->enter(1, function () use ($member, $form, $lines): void {
        expect($lines())->toBe(['Bản Tiếng Anh: dịch 2 đoạn chữ', __('form_builder.ai.r_cut', ['count' => 3])]);

        // read and confirmed: a later run starts its report anew
        faiOpen($member, $form, 'en')->call('save')->assertHasNoErrors();
        expect($lines())->toBe([]);
        $form->fields()->create(['key' => 'size', 'type' => 'text', 'label' => ['vi' => 'Kích thước'], 'is_required' => false, 'sort_order' => 5]);
        faiOpen($member, $form, 'en')->call('aiTranslate', 'en');
    });
    app(Tenancy::class)->enter(1, fn () => expect($lines())->toBe(['Bản Tiếng Anh: dịch 1 đoạn chữ']));
});

it('does not ask to press «Lưu» again for a version a colleague has saved meanwhile', function (): void {
    faiOn();
    $member = faiMember();
    $form = app(Tenancy::class)->enter(1, function () use ($member): Form {
        faiLanguages('en');
        $form = faiForm();
        faiOpen($member, $form, 'en')->call('aiTranslate', 'en');

        return $form;
    });

    app(Tenancy::class)->enter(1, function () use ($member, $form): void {
        $c = faiOpen($member, $form, 'en');
        faiOpen($member, $form, 'en')->set('success', 'Typed by a colleague')->call('save')->assertHasNoErrors();

        $c->call('save')->assertHasNoErrors();
        expect($c->get('toastMsg'))->toBe(__('form_builder.toast_saved'))
            ->and($c->get('aiMarks'))->toBe([])
            ->and($c->get('success'))->toBe('Typed by a colleague')
            ->and(faiKind($c, 'en'))->toBe('saved');
    });
});

it('keeps the mark when who confirms may no longer change the form', function (): void {
    faiOn();
    $member = faiMember();
    $form = app(Tenancy::class)->enter(1, function () use ($member): Form {
        faiLanguages('en');
        $form = faiForm();
        faiOpen($member, $form, 'en')->call('aiTranslate', 'en');

        return $form;
    });

    app(Tenancy::class)->enter(1, function () use ($member, $form): void {
        $c = faiOpen($member, $form, 'en');
        expect(array_keys($c->get('aiMarks')))->toBe(['en']);
        $member->roles()->firstOrFail()->revokePermissionTo('forms.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        auth()->setUser($member->fresh() ?? $member);
        $c->call('save')->assertSet('toastMsg', __('form_builder.toast_cannot'))->assertReturned(false);
        expect(array_keys(FormAiItem::marks($form->ulid, ['en'])))->toBe(['en']);
    });
});

it('plans every language that misses a text, each with its own words, and runs them as parts', function (): void {
    faiOn();
    // a part's slot is let go when its request commits: two parts in one test transaction need two
    config(['bs-ai.translate.platform' => 3]);
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en', 'ja');
        $form = faiForm();
        [$en, $ja] = [AiWordQuota::words(faiGaps()), AiWordQuota::words(faiAll())];

        $c = faiOpen($member, $form);
        expect($c->get('aiBar')['label'])->toBe('Dịch sang 2 ngôn ngữ')
            ->and($c->get('aiBar')['many'])->toBeTrue()
            ->and($c->get('aiBar')['tip'])->toStartWith('Dùng khoảng '.($en + $ja).' từ AI');
        $plan = faiReturned($c->call('aiTranslatePlan', ['en', 'ja']));
        expect($plan['ok'])->toBeTrue()
            ->and($plan['codes'])->toBe(['en', 'ja'])
            ->and($plan['words'])->toBe(max($en, $ja))
            ->and($plan['total'])->toBe($en + $ja)
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();

        foreach (['en' => $en, 'ja' => $ja] as $code => $words) {
            $part = faiReturned(faiOpen($member, $form)->call('aiTranslatePart', $code));
            expect($part['ok'] ? 'ok' : $part['message'])->toBe('ok')->and($part['words'])->toBe($words);
        }
        expect(faiUsed())->toBe($en + $ja)
            ->and(faiVersion($form, 'en')['name'])->toBe('Quote request')
            ->and(faiVersion($form, 'ja')['name'])->toBe('EN: Yêu cầu báo giá')
            ->and(faiVersion($form, 'ja')['choices'])->toBe(['EN: Thép không gỉ', 'EN: Nhôm', 'EN: Đồng đỏ'])
            ->and(faiVersion($form, 'ja')['labels']['consent'])->toBe('');

        // the main language gains a label: the open page's button asks for every language, the plan keeps those missing it
        $form->fields()->where('key', 'name')->firstOrFail()->update(['label' => ['vi' => 'Họ và tên', 'en' => 'Full name']]);
        $c = faiOpen($member, $form);
        expect($c->get('aiBar')['targets'])->toBe(['en', 'ja'])
            ->and($c->get('aiBar')['label'])->toBe('Dịch sang 1 ngôn ngữ')
            ->and(faiReturned($c->call('aiTranslatePlan', ['en', 'ja']))['codes'])->toBe(['ja']);
    });
});

it('refuses two languages that fit one by one and not together, calling nothing', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en', 'ja');
        [$en, $ja] = [AiWordQuota::words(faiGaps()), AiWordQuota::words(faiAll())];
        aiWordsPlan(max($en, $ja));
        $form = faiForm();

        $c = faiOpen($member, $form);
        expect($c->get('aiBar')['why'])->toBe(__('form_builder.ai.short', ['words' => $en + $ja, 'left' => max($en, $ja)]));
        $plan = faiReturned($c->call('aiTranslatePlan', ['en', 'ja']));
        expect($plan['ok'])->toBeFalse()
            ->and($plan['message'])->toBe(__('entries.ai.err_quota_month', ['words' => $en + $ja, 'left' => max($en, $ja)]))
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['en']))['ok'])->toBeTrue()
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['ja']))['ok'])->toBeTrue()
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('names the bought words in what is left when they are too few for every language', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en', 'ja');
        [$en, $ja] = [AiWordQuota::words(faiGaps()), AiWordQuota::words(faiAll())];
        aiWordsPlan(0);
        aiWordsBought(max($en, $ja));
        $plan = faiReturned(faiOpen($member, faiForm())->call('aiTranslatePlan', ['en', 'ja']));
        expect($plan['ok'])->toBeFalse()
            ->and($plan['message'])->toBe(__('entries.ai.err_quota', ['words' => $en + $ja, 'left' => max($en, $ja)]))
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
})->after(fn () => DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade'));

it('names the language whose empty boxes are too much for one translation', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en', 'ja');
        $form = faiForm();
        [$en, $ja] = [AiWordQuota::words(faiGaps()), AiWordQuota::words(faiAll())];
        config(['bs-ai.translate.max_words' => $en]);
        $plan = faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['en', 'ja']));
        expect($plan['message'])->toBe(__('form_builder.ai.err_long', ['lang' => 'Tiếng Nhật', 'words' => $ja, 'max' => $en]))
            ->toStartWith('Bản Tiếng Nhật: ')
            ->and(faiReturned(faiOpen($member, $form, 'ja')->call('aiTranslate', 'ja'))['message'])->toBe($plan['message'])
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['en']))['ok'])->toBeTrue();

        // few words, too many characters: letters without spaces
        $form->update(['success_message' => ['vi' => str_repeat('a', 400), 'en' => 'Thank you!']]);
        $words = AiWordQuota::words(['Yêu cầu báo giá', str_repeat('a', 400), 'Họ tên', 'Vật liệu', 'Thép không gỉ', 'Nhôm', 'Đồng đỏ']);
        $max = intdiv(400, 12);
        expect($words)->toBeLessThanOrEqual($max);
        config(['bs-ai.translate.max_words' => $max]);
        expect(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['en', 'ja']))['message'])
            ->toBe(__('form_builder.ai.err_size', ['lang' => 'Tiếng Nhật', 'max' => $max * 12]))
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a version that holds a text over its limit before the AI is called, naming the box and the language', function (Closure $hold, string $box, int $max): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member, $hold, $box, $max): void {
        faiLanguages('en', 'ja');
        $form = faiForm();
        $hold($form);
        $before = faiVersion($form, 'en');
        $message = __('form_builder.ai.err_held', ['lang' => 'Tiếng Anh', 'box' => $box, 'max' => $max]);

        expect($message)->toContain('Tiếng Anh')->toContain($box)
            ->and(faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'))['message'])->toBe($message)
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePart', 'en'))['message'])->toBe($message)
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['en', 'ja']))['message'])->toBe($message)
            // another language is not held back by it
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['ja']))['ok'])->toBeTrue()
            ->and(faiVersion($form, 'en'))->toBe($before)
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
})->with([
    'the name' => [fn (Form $form) => $form->update(['name' => ['vi' => 'Yêu cầu báo giá', 'en' => str_repeat('n', FormDraft::MAX_NAME + 1)]]), 'Tên biểu mẫu', FormDraft::MAX_NAME],
    'the thank-you sentence' => [fn (Form $form) => $form->update(['success_message' => ['vi' => 'Cảm ơn!', 'en' => str_repeat('t', FormDraft::MAX_SUCCESS + 1)]]), 'Lời cảm ơn khách thấy', FormDraft::MAX_SUCCESS],
    'a label' => [fn (Form $form) => $form->fields()->where('key', 'name')->firstOrFail()->update(['label' => ['vi' => 'Họ tên', 'en' => str_repeat('l', FormDraft::MAX_NAME + 1)]]), 'Họ tên', FormDraft::MAX_NAME],
    'a choice' => [fn (Form $form) => $form->fields()->where('key', 'material')->firstOrFail()->update(['options' => ['choices' => [['value' => 'nhom', 'label' => ['vi' => 'Nhôm', 'en' => str_repeat('c', FormDraft::MAX_NAME + 1)]]]]]), 'Vật liệu', FormDraft::MAX_NAME],
]);

it('sends only what is still missing when another part finished just before this one took the lock', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        $form = faiForm();
        // the pause is asked after the first read of the texts and before the job's lock
        $otherTab = function () use ($form): void {
            $form->update(['success_message' => ['vi' => faiGaps()[0], 'en' => 'Thank you!']]);
            $form->fields()->where('key', 'material')->firstOrFail()->update(['label' => ['vi' => 'Vật liệu', 'en' => 'Material'], 'options' => ['choices' => [
                ['value' => 'inox', 'label' => ['vi' => 'Thép không gỉ', 'en' => 'Stainless steel']], ['value' => 'nhom', 'label' => ['vi' => 'Nhôm', 'en' => 'Aluminium']], ['value' => 'dong', 'label' => ['vi' => 'Đồng đỏ']]]]]);
        };
        RateLimiter::swap(new class(Cache::store(), $otherTab) extends Limiter
        {
            public function __construct(Repository $cache, private ?Closure $once)
            {
                parent::__construct($cache);
            }

            public function tooManyAttempts($key, $maxAttempts)
            {
                if ($this->once !== null && $key === 'ai-translate-fail:1') {
                    ($this->once)();
                    $this->once = null;
                }

                return parent::tooManyAttempts($key, $maxAttempts);
            }
        });

        $c = faiOpen($member, $form, 'en');
        expect($c->get('success'))->toBe(''); // the other tab writes only once this one has been pressed
        $result = faiReturned($c->call('aiTranslate', 'en'));
        expect($result['ok'] ? 'ok' : $result['message'])->toBe('ok')
            ->and($result['words'])->toBe(AiWordQuota::words(['Đồng đỏ']))
            ->and(faiUsed())->toBe($result['words'])
            ->and(faiVersion($form, 'en')['choices'])->toBe(['Stainless steel', 'Aluminium', 'EN: Đồng đỏ'])
            ->and(faiVersion($form, 'en')['success'])->toBe('Thank you!');
        TextTranslationAgent::assertPromptedTimes(1);
        TextTranslationAgent::assertPrompted(fn ($prompt): bool => array_values(json_decode($prompt->prompt, true)) === ['Đồng đỏ']);
    });
});

it('says on the main language to press Dịch while AI can be used, and that a translation is on the website at once', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en', 'ja');
        $form = faiForm();
        $line = 'Đây là bản nguồn — nhập đủ và chuẩn các ô có nhãn “Việt”, rồi bấm Dịch để đổ sang 2 ngôn ngữ còn lại. Hiện còn 2 bản chưa đủ nội dung.';
        $shared = __('admin.lb.n_source', ['lang' => 'Việt']);

        $main = faiOpen($member, $form)->html();
        expect($main)->toContain(e($line))->not->toContain(e($shared))
            ->toContain('Bản dịch có thể sai và áp dụng ngay trên website — đọc lại ngay sau khi dịch.')
            ->not->toContain(e(__('entries.ai.privacy')))
            ->and(substr_count($main, 'id="lb-note"'))->toBe(1)
            ->and(faiOpen($member, $form, 'en')->html())->not->toContain(e($line));
    });
});

it('keeps the shared line on the main language while AI cannot be used', function (Closure $off): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member, $off): void {
        faiLanguages('en', 'ja');
        $off();
        expect(faiOpen($member, faiForm())->html())->toContain(e(__('admin.lb.n_source', ['lang' => 'Việt'])))
            ->not->toContain(e(trans_choice('form_builder.ai.n_source', 2, ['lang' => 'Việt', 'count' => 2])));
    });
})->with([
    'the plan gives no AI words' => [fn () => aiWordsPlan(0)],
    'AI is not set up' => [fn () => config(['ai.providers.anthropic.key' => null])],
]);

it('never writes over a text a colleague filled while the AI worked, and never charges for it', function (): void {
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        $form = faiForm();
        faiOn(meanwhile: function () use ($form): void {
            // a colleague writes the label and removes the last choice, and the main language's first choice changes
            $form->fields()->where('key', 'material')->firstOrFail()->update(['label' => ['vi' => 'Vật liệu', 'en' => 'Material'],
                'options' => ['choices' => [['value' => 'inox', 'label' => ['vi' => 'Inox 316']], ['value' => 'nhom', 'label' => ['vi' => 'Nhôm', 'en' => 'Aluminium']]]]]);
        });

        $result = faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'));
        $words = AiWordQuota::words([faiGaps()[0]]);
        expect($result['ok'] ? 'ok' : $result['message'])->toBe('ok')
            ->and($result['words'])->toBe($words)
            ->and(faiUsed())->toBe($words)
            ->and(faiVersion($form, 'en'))->toBe([
                'name' => 'Quote request',
                'success' => "EN: Cảm ơn bạn!\nChúng tôi gọi lại ngay.",
                'labels' => ['name' => 'Name', 'material' => 'Material', 'consent' => ''],
                'choices' => ['', 'Aluminium'],
            ]);
    });
});

it('counts toward the pause what the AI left out, not a text somebody filled while it worked', function (bool $leftOut): void {
    $member = faiMember();
    $ai = app(AiGateway::class);
    foreach (range(1, 4) as $ignored) { // one more pauses the website
        $ai->failed(AiTask::Translate, 1);
    }

    app(Tenancy::class)->enter(1, function () use ($member, $leftOut): void {
        faiLanguages('en');
        $form = faiForm();
        [$long] = faiGaps();
        // the long sentence is not written either way: under half of the words sent
        $leftOut
            ? faiOn(fn (string $text): string => $text === $long ? '' : 'EN: '.$text)
            : faiOn(meanwhile: fn () => $form->update(['success_message' => ['vi' => $long, 'en' => 'Thank you!']]));

        $result = faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'));
        $words = AiWordQuota::words(array_slice(faiGaps(), 1));
        expect($result['ok'] ? 'ok' : $result['message'])->toBe('ok')
            ->and($result['words'])->toBe($words)
            ->and($words * 2)->toBeLessThan(AiWordQuota::words(faiGaps()));
    });

    expect($ai->pausedFor(AiTask::Translate, 1) > 0)->toBe($leftOut);
})->with(['the AI left it out' => [true], 'somebody filled it' => [false]]);

it('writes nothing and charges nothing when no text sent is still missing, or the form went away', function (Closure $meanwhile, string $message): void {
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member, $meanwhile, $message): void {
        faiLanguages('en');
        $form = Form::query()->create(['key' => 'goi-lai', 'name' => ['vi' => 'Gọi lại cho tôi'], 'status' => 'active']);
        faiOn(meanwhile: fn () => $meanwhile($form));

        $result = faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'));
        expect($result['ok'])->toBeFalse()
            ->and($result['message'])->toBe(__($message, ['lang' => 'Tiếng Anh']))
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertPromptedTimes(1);
        expect(FormDraft::own(Form::query()->find($form->id)?->name, 'en'))->not->toStartWith('EN:');
    });
})->with([
    'a colleague translated it' => [fn (Form $form) => $form->update(['name' => ['vi' => 'Gọi lại cho tôi', 'en' => 'Call me back']]), 'entries.ai.err_filled'],
    'the main language changed' => [fn (Form $form) => $form->update(['name' => ['vi' => 'Gọi cho tôi']]), 'entries.ai.err_changed'],
    'the form was deleted' => [fn (Form $form) => Form::query()->whereKey($form->id)->delete(), 'admin.ai_form.gone'],
    'the form is being deleted, its leads first' => [fn (Form $form) => Form::query()->whereKey($form->id)->update(['status' => Form::DELETING]), 'admin.ai_form.gone'],
]);

it('charges nothing when the AI fails, and only for what came back when some texts did not', function (): void {
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        $form = faiForm();
        $before = faiVersion($form, 'en');

        config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
        TextTranslationAgent::fake(fn () => throw new RuntimeException('The provider is down.'));
        $result = faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'));
        expect($result['ok'])->toBeFalse()
            ->and($result['message'])->toBe(__('entries.ai.err_failed'))
            ->and(faiVersion($form, 'en'))->toBe($before)
            ->and(faiUsed())->toBe(0);

        // a choice answered with nothing to read did not come back: its box stays empty, in its place
        faiOn(fn (string $text): string => $text === 'Thép không gỉ' ? "\u{200B}" : 'EN: '.$text);
        $result = faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'));
        $words = AiWordQuota::words(array_values(array_diff(faiGaps(), ['Thép không gỉ'])));
        expect($result['ok'] ? 'ok' : $result['message'])->toBe('ok')
            ->and($result['tone'])->toBe('warn')
            ->and($result['lines'])->toContain('1 ô chưa dịch được — còn trống, khách xem chữ bản Tiếng Việt ở đó.')
            ->and(faiVersion($form, 'en')['choices'])->toBe(['', 'Aluminium', 'EN: Đồng đỏ'])
            ->and(faiUsed())->toBe($words);
    });
});

it('keeps an answer on one line and within a box\'s length, and says what it shortened', function (): void {
    faiOn(fn (string $text): string => $text === 'Vật liệu' ? "Material\nof the part" : str_repeat('long answer ', 60));
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        $form = faiForm();
        $result = faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'));
        $en = faiVersion($form, 'en');
        expect($result['ok'] ? 'ok' : $result['message'])->toBe('ok')
            ->and($result['lines'])->toContain(__('form_builder.ai.r_cut', ['count' => 3]))
            ->and($en['labels']['material'])->toBe('Material of the part')
            ->and(mb_strlen($en['success']))->toBeLessThanOrEqual(FormDraft::MAX_SUCCESS)->toBeGreaterThan(100)
            ->and(mb_strlen($en['choices'][0]))->toBeLessThanOrEqual(FormDraft::MAX_NAME)->toBeGreaterThan(50)
            ->and($en['choices'][1])->toBe('Aluminium');
    });
});

it('turns the button off with the words needed when the month has too few, and refuses, charging nothing', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        aiWordsPlan(3);
        $form = faiForm();
        $before = faiVersion($form, 'en');

        $c = faiOpen($member, $form, 'en');
        expect($c->get('aiBar')['why'])->toBe(__('form_builder.ai.short', ['words' => AiWordQuota::words(faiGaps()), 'left' => 3]))
            ->and($c->html())->toContain('Còn 3 từ AI');
        expect(faiReturned($c->call('aiTranslate', 'en'))['message'])->toContain('chỉ còn 3 từ')
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['en']))['message'])->toContain('chỉ còn 3 từ')
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePart', 'en'))['message'])->toContain('chỉ còn 3 từ')
            ->and(faiVersion($form, 'en'))->toBe($before)
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('draws the board\'s lock while the plan gives no AI words, and refuses, calling and charging nothing', function (): void {
    faiOn();
    $member = faiMember();
    $owner = faiMember(['forms.view', 'forms.manage', 'billing.manage']);
    $admin = faiMember(['forms.view', 'forms.manage', 'settings.manage']);

    app(Tenancy::class)->enter(1, function () use ($member, $owner, $admin): void {
        faiLanguages('en');
        aiWordsPlan(0);
        $form = faiForm();

        $c = faiOpen($member, $form);
        expect($c->get('aiBar')['locked'])->toBeTrue()->and($c->get('aiBar')['quota'])->toBeNull();
        expect($c->html())->toContain('data-ai-locked')
            ->toContain('aria-describedby="lb-ai-lock"')
            ->toContain('id="lb-ai-lock"')
            ->toContain(e(__('form_builder.ai.lock_band')))
            ->not->toContain('id="spe-ai-lock"')
            ->not->toContain('data-ai-translate')
            // «Xem gói nâng cấp» only for who handles the payments; anyone else reads whom to ask
            ->not->toContain('data-ai-lock-plan')
            ->toContain('data-plan-lock-ask', e(__('admin.pu.ask_billing')));
        expect(faiOpen($admin, $form)->html())->toContain('data-plan-lock-ask', e(__('admin.pu.ask_billing')))
            ->not->toContain('data-ai-lock-plan')->not->toContain('Xem gói nâng cấp')
            ->toContain(trim((string) Js::from(__('form_builder.ai.lock_toast_ask')), "'"));
        // pressed, the locked «Dịch» shows its message: the button's script is whole, the mark inside it
        expect(faiOpen($member, $form)->html())->toContain('icon: '.Js::from(Blade::render('<x-bs-admin::icon name="ri-lock" class="size-4" />')))
            ->not->toContain('Blade::render');
        // the payments without the settings: the support desk, in the button and in the message alike
        expect(faiOpen($owner, $form)->html())->toContain('data-ai-lock-plan', 'Liên hệ hỗ trợ', (string) Js::from('Gói hiện tại chưa có tính năng Dịch — bấm "Liên hệ hỗ trợ" ở ngay cạnh.'))
            ->not->toContain('data-plan-lock-ask')->not->toContain('Xem gói nâng cấp');
        // no way to reach the support desk: no button is drawn, and the message points at none
        config(['support.mailbox' => '', 'mail.from.address' => '']);
        expect(faiOpen($owner, $form)->html())->toContain('data-ai-locked', (string) Js::from(__('form_builder.ai.lock_note')))
            ->not->toContain('data-ai-lock-plan')->not->toContain('data-plan-lock-ask')->not->toContain(trim((string) Js::from('ở ngay cạnh'), "'"));

        expect(faiReturned($c->call('aiTranslate', 'en'))['message'])->toBe(__('catalog.ai.locked'))
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['en']))['message'])->toBe(__('catalog.ai.locked'))
            ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePart', 'en'))['message'])->toBe(__('catalog.ai.locked'))
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('says why while AI is not set up, and refuses', function (): void {
    config(['ai.providers.anthropic.key' => null]);
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        $form = faiForm();
        $c = faiOpen($member, $form);
        expect($c->get('aiBar')['why'])->toBe(__('entries.ai.off'))
            ->and(faiReturned($c->call('aiTranslate', 'en'))['message'])->toBe(__('entries.ai.off'));
    });
});

it('refuses while the form holds unsaved changes, and any language or replacement the button never asks for', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        $form = faiForm();
        $before = faiVersion($form, 'en');

        $c = faiOpen($member, $form)->set('name', 'Chưa lưu');
        expect(faiReturned($c->call('aiTranslatePlan', ['en']))['message'])->toBe(__('entries.ai.err_unsaved'));
        $c->call('aiTranslate', 'en')
            ->assertDispatched('bs-toast', text: __('entries.ai.err_unsaved'), icon: 'error', stay: true, close: __('admin.close'));

        foreach (['vi', 'fr', '', null, 7, ['en']] as $code) {
            expect(faiReturned(faiOpen($member, $form)->call('aiTranslate', $code))['message'])->toBe(__('entries.ai.err_language'))
                ->and(faiReturned(faiOpen($member, $form)->call('aiTranslatePart', $code))['message'])->toBe(__('entries.ai.err_language'));
        }
        foreach (['en', null, [], [['en']], ['en', 'fr']] as $codes) {
            expect(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', $codes))['message'])->toBe(__('entries.ai.err_language'));
        }
        // a form has no «Dịch lại»: asked with a made-up fingerprint, a text it has is never replaced
        expect(faiReturned(faiOpen($member, $form)->call('aiTranslatePlan', ['en'], true))['ok'])->toBeFalse()
            ->and(faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en', true, 'made-up'))['ok'])->toBeFalse()
            ->and(faiVersion($form, 'en'))->toBe($before)
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses a member who may only read forms, and draws no button for them', function (): void {
    faiOn();
    $reader = faiMember(['forms.view']);

    app(Tenancy::class)->enter(1, function () use ($reader): void {
        faiLanguages('en');
        $form = faiForm();
        $before = faiVersion($form, 'en');
        $c = faiOpen($reader, $form);
        expect($c->get('aiBar'))->toBe([])->and($c->html())->not->toContain('data-ai-translate');
        $c->call('aiTranslate', 'en')->assertForbidden();
        expect(faiThrew(faiOpen($reader, $form)->call('aiTranslatePart', 'en')))->toBe(500)
            ->and(faiThrew(faiOpen($reader, $form)->call('aiTranslatePlan', ['en'])))->toBe(500)
            ->and(faiVersion($form, 'en'))->toBe($before)
            ->and(faiUsed())->toBe(0);
        faiOpen($reader, $form)->call('aiTranslateShow', 'en')->assertForbidden();
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('refuses once the website no longer has the forms', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        $form = faiForm();
        [$a, $b, $c] = [faiOpen($member, $form), faiOpen($member, $form), faiOpen($member, $form)];
        DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->update(['enabled' => false]);
        app()->forgetInstance(Entitlement::class);

        $a->call('aiTranslate', 'en')->assertForbidden();
        expect(faiThrew($b->call('aiTranslatePart', 'en')))->toBe(403)
            ->and(faiThrew($c->call('aiTranslatePlan', ['en'])))->toBe(403)
            ->and(faiUsed())->toBe(0);
        TextTranslationAgent::assertNeverPrompted();
    });
});

it('never reaches another website\'s form', function (): void {
    faiOn();
    $member = faiMember();
    app(Tenancy::class)->enter(2, fn () => grantRole($member, 'fai-b', ['forms.view', 'forms.manage']));
    $member = $member->fresh() ?? $member;

    [$form, $c, $d, $e] = app(Tenancy::class)->enter(1, function () use ($member): array {
        faiLanguages('en');
        $form = faiForm();

        return [$form, faiOpen($member, $form), faiOpen($member, $form), faiOpen($member, $form)];
    });

    // the same page sent while the member works in the other website: its form is not there
    app(Tenancy::class)->enter(2, function () use ($c, $d, $e): void {
        faiLanguages('en');
        app(TeamContext::class)->forget();
        $c->call('aiTranslate', 'en')->assertNotFound();
        expect(faiThrew($d->call('aiTranslatePart', 'en')))->toBe(500)
            ->and(faiThrew($e->call('aiTranslatePlan', ['en'])))->toBe(500);
    });

    app(Tenancy::class)->enter(1, function () use ($form): void {
        expect(faiVersion($form, 'en')['labels']['material'])->toBe('')->and(faiUsed())->toBe(0);
    });
    TextTranslationAgent::assertNeverPrompted();
});

it('translates one form into one language once at a time', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        $form = faiForm();
        $running = Cache::lock('ai-translate:job:1:form:'.$form->id.':en', 60);
        expect($running->get())->toBeTrue();
        try {
            expect(faiReturned(faiOpen($member, $form)->call('aiTranslate', 'en'))['message'])->toBe(__('entries.ai.err_busy'))
                ->and(faiUsed())->toBe(0);
            TextTranslationAgent::assertNeverPrompted();
        } finally {
            $running->release();
        }

        // the same button pressed twice: the second finds nothing missing and pays nothing
        $c = faiOpen($member, $form);
        expect(faiReturned($c->call('aiTranslate', 'en'))['ok'])->toBeTrue()
            ->and($c->get('aiBar')['why'])->toBe(__('form_builder.ai.none'))
            ->and(faiReturned($c->call('aiTranslate', 'en'))['ok'])->toBeFalse()
            ->and(faiUsed())->toBe(AiWordQuota::words(faiGaps()));
        TextTranslationAgent::assertPromptedTimes(1);
    });
});

it('fills the system contact form by the right of saving it, and logs it as that save', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        faiLanguages('en');
        $form = faiForm('contact');
        expect(faiReturned(faiOpen($member, $form, 'en')->call('aiTranslate', 'en'))['ok'])->toBeTrue()
            ->and(faiVersion($form, 'en')['labels']['material'])->toBe('EN: Vật liệu');
        $log = DB::table('audit_logs')->where('action', 'forms.form.saved')->orderByDesc('id')->first();
        expect($log)->not->toBeNull()->and(json_decode((string) $log->meta, true)['locale'])->toBe('en');
    });
});

it('asks nothing of the AI ledger on a website in one language, and the same number of queries whatever the languages', function (): void {
    faiOn();
    $member = faiMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $form = faiForm();
        $count = function () use ($member, $form): array {
            faiOpen($member, $form); // the shared caches are warm
            DB::flushQueryLog();
            DB::enableQueryLog();
            faiOpen($member, $form);
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return [count($log), count(array_filter($log, fn (string $sql): bool => str_contains($sql, 'ai_usage')))];
        };

        $one = faiOpen($member, $form);
        expect($one->get('langBar'))->toBe([])->and($one->get('aiBar'))->toBe([])->and($one->get('aiMarks'))->toBe([])
            ->and($count()[1])->toBe(0);
        faiLanguages('en');
        $two = $count();
        faiLanguages('ja', 'zh');
        expect($count())->toBe($two)->and($two[1])->toBeGreaterThan(0);
    });
});
