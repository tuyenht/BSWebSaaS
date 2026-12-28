<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Support\CvKeepingPeriod;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Thời hạn giữ CV» in the «Biểu mẫu» editor: asked on a field that takes CVs while the platform takes them,
 * never chosen for the member, required to save, locked in another language. A new period says it is for CVs
 * received from then on, and the preview's consent box says what the website will.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    config(['forms.file_kinds' => ['cad', 'cv', 'img']]);
    enableFormAttachments(1);
    $this->manager = ckeManager();
});

/** Made outside any site: Tenancy::enter clears the site around it when it returns. */
function ckeManager(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'admin', ['forms.view', 'forms.manage']));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** An application form with a CV field per entry of $cv (key => months, null: saved before periods existed). @param array<string, int|null> $cv */
function ckeForm(array $cv = ['cv' => 6]): Form
{
    $form = Form::query()->create(['key' => 'ung-tuyen', 'name' => ['vi' => 'Ứng tuyển', 'en' => 'Apply'], 'status' => 'active']);
    $form->fields()->create(['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên', 'en' => 'Name'], 'is_required' => true, 'sort_order' => 1]);
    foreach ($cv as $key => $months) {
        $form->fields()->create(['key' => $key, 'type' => 'file', 'label' => ['vi' => 'CV của bạn', 'en' => 'Your CV'], 'is_required' => false, 'sort_order' => 2,
            'options' => ['accept' => 'cv'], 'validation' => ['max_files' => 1, ...($months === null ? [] : ['keep_months' => $months])]]);
    }
    $form->fields()->create(['key' => 'consent', 'type' => 'checkbox', 'label' => ['vi' => 'Tôi đồng ý.', 'en' => 'I agree.'], 'is_required' => true, 'sort_order' => 9]);

    return $form;
}

/** @param array<string, mixed> $params */
function ckeOpen(array $params): Testable
{
    return Livewire::actingAs(test()->manager)->test(FormEditor::class, $params);
}

function ckeSelect(Testable $page, string $key = 'cv'): ?Element
{
    return HTMLDocument::createFromString('<!doctype html><meta charset="utf-8">'.$page->html(), LIBXML_NOERROR)->querySelector('#bm-k-'.$key);
}

it('asks a CV field, and only that, how long a CV is kept, with no period chosen', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = ckeOpen(['purpose' => 'consult'])->call('addField', 'file');
        $key = $page->get('openKey');
        $i = count($page->get('fields')) - 1;
        expect(ckeSelect($page, $key))->toBeNull();

        $page->set("fields.{$i}.accept", 'cv');
        $select = ckeSelect($page, $key);
        $options = iterator_to_array($select?->querySelectorAll('option') ?? []);
        expect(array_map(fn ($o): array => [$o->getAttribute('value'), trim($o->textContent)], $options))->toBe([
            ['', '— Chọn thời hạn —'], ['1', '1 tháng kể từ ngày nhận'], ['3', '3 tháng kể từ ngày nhận'], ['6', '6 tháng kể từ ngày nhận'], ['12', '12 tháng kể từ ngày nhận'],
        ])
            ->and($page->get("fields.{$i}.keep_months"))->toBeNull()
            ->and($select?->hasAttribute('disabled'))->toBeFalse()
            ->and($select?->getAttribute('aria-required'))->toBe('true')
            ->and($select?->hasAttribute('aria-invalid'))->toBeFalse()
            ->and($select?->getAttribute('aria-describedby'))->toBe('bm-kh2-'.$key);
        $page->assertSee(__('form_builder.cv_keep_hint'))->assertDontSee(__('form_builder.cv_keep_error'));

        expect(ckeSelect($page->set("fields.{$i}.accept", 'img'), $key))->toBeNull();
    });
});

it('does not ask while the platform takes no CV, even on a field that has a period', function (): void {
    config(['forms.file_kinds' => ['cad', 'img']]);
    app(Tenancy::class)->enter(1, function (): void {
        $page = ckeOpen(['ulid' => ckeForm()->ulid])->call('toggleField', 'cv');

        expect(ckeSelect($page))->toBeNull();
        $page->assertDontSee(CvKeepingPeriod::sentence(6))->assertDontSee(__('form_builder.cv_kept_none'));
    });
});

it('says a period is missing once the select is left or a save is refused, and puts the cursor on it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $form = ckeForm(['cv' => null]);
        $page = ckeOpen(['ulid' => $form->ulid])->call('toggleField', 'cv')->assertDontSee(__('form_builder.cv_keep_error'));

        // the field's name left with a text in it says nothing of the period, which the member has not reached
        $page->set('fields.1.label', 'Hồ sơ')->assertDontSee(__('form_builder.cv_keep_error'));

        $page->call('touchPeriod', 'cv')->assertSee(__('form_builder.cv_keep_error'));
        expect(ckeSelect($page)?->getAttribute('aria-invalid'))->toBe('true')
            ->and(ckeSelect($page)?->getAttribute('aria-describedby'))->toBe('bm-kh-cv bm-kh2-cv');
        $page->assertSeeHtml('id="bm-kh-cv"');

        $page = ckeOpen(['ulid' => $form->ulid])->set('fields.1.label', 'Hồ sơ')
            ->call('save')->assertDispatched('bm-focus', id: 'bm-k-cv')->assertSet('openKey', 'cv')->assertSee(__('form_builder.cv_keep_error'));
        expect(FormField::query()->where('key', 'cv')->firstOrFail()->label['vi'])->toBe('CV của bạn');

        $page->set('fields.1.keep_months', '3')->assertDontSee(__('form_builder.cv_keep_error'))
            ->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'));
        expect(FormField::query()->where('key', 'cv')->firstOrFail()->validation['keep_months'])->toBe(3);
    });
});

it('says a missing name and a missing period of the same field each on its own', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = ckeOpen(['ulid' => ckeForm(['cv' => null])->ulid])->call('toggleField', 'cv')->set('fields.1.label', '')
            ->call('save')->assertDispatched('bm-focus', id: 'bm-l-cv');

        $page->assertSee(__('form_builder.field_label_error'))->assertSee(__('form_builder.cv_keep_error'));
    });
});

it('takes no period but the four, and none for a field the form does not have', function (mixed $value): void {
    app(Tenancy::class)->enter(1, function () use ($value): void {
        ckeOpen(['ulid' => ckeForm()->ulid])->set('fields.1.keep_months', $value)->assertForbidden();
        ckeOpen(['ulid' => Form::query()->firstOrFail()->ulid])->call('touchPeriod', 'khac')->assertSet('touched', []);
    });
})->with(['empty' => '', 'not offered' => 2, 'text' => 'mãi mãi', 'a list' => [[3]]]);

it('brings a removed CV field back with its period, and counts no change', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = ckeOpen(['ulid' => ckeForm()->ulid]);
        $before = $page->get('fields');

        $page->call('removeField', 'cv')->assertDontSee(CvKeepingPeriod::sentence(6))
            ->call('undoLast')->assertSet('fields', $before)->assertSet('fields.1.keep_months', 6)
            ->assertSee(CvKeepingPeriod::sentence(6))->assertViewHas('changes', 0);
    });
});

it('says a changed period is for CVs received from the save on, until it is set back or saved', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $note = __('form_builder.cv_keep_changed');
        $page = ckeOpen(['ulid' => ckeForm()->ulid])->call('toggleField', 'cv')->assertDontSee($note);

        $page->set('fields.1.keep_months', '12')->assertSee($note)
            ->set('fields.1.keep_months', '6')->assertDontSee($note)
            ->set('fields.1.keep_months', '1')->assertSee($note)
            ->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'))->assertDontSee($note);

        // a first period changes nothing for anyone: no CV was taken without one
        FormField::query()->where('key', 'cv')->update(['validation' => json_encode(['max_files' => 1])]);
        ckeOpen(['ulid' => Form::query()->firstOrFail()->ulid])->call('toggleField', 'cv')->set('fields.1.keep_months', '3')->assertDontSee($note);
    });
});

it('ends the consent box with what the website says about CVs: the shortest period of its CV fields', function (array $cv, ?string $kept): void {
    app(Tenancy::class)->enter(1, function () use ($cv, $kept): void {
        $page = ckeOpen(['ulid' => ckeForm($cv)->ulid]);

        // in the fields list and in the preview
        expect(substr_count($page->html(), 'Tôi đồng ý.'.($kept === null ? ' <' : ' '.$kept.' <')))->toBe(2);
    });
})->with([
    'no CV field' => [[], null],
    'one, not chosen yet' => [['cv' => null], 'Hồ sơ (CV) được giữ [chọn thời hạn ở ô CV] kể từ ngày gửi để xét tuyển, hết hạn tự xoá.'],
    'one' => [['cv' => 6], 'Hồ sơ (CV) được giữ 6 tháng kể từ ngày gửi để xét tuyển, hết hạn tự xoá.'],
    'two' => [['cv' => 12, 'cv_2' => 3], 'Hồ sơ (CV) được giữ 3 tháng kể từ ngày gửi để xét tuyển, hết hạn tự xoá.'],
    'two, one not chosen yet' => [['cv' => 12, 'cv_2' => null], 'Hồ sơ (CV) được giữ 12 tháng kể từ ngày gửi để xét tuyển, hết hạn tự xoá.'],
]);

it('follows the select at once', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ckeOpen(['ulid' => ckeForm()->ulid])->set('fields.1.keep_months', '1')->assertSee(CvKeepingPeriod::sentence(1))->assertDontSee(CvKeepingPeriod::sentence(6));
    });
});

it('shows the period locked in another language, and says it in that language', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
        $form = ckeForm(['cv' => 1]);
        $page = ckeOpen(['ulid' => $form->ulid, 'locale' => 'en'])->call('toggleField', 'cv');

        expect(ckeSelect($page)?->hasAttribute('disabled'))->toBeTrue();
        $page->assertSee('I agree. Your CV is kept for 1 month from the day you send it, for recruitment, then deleted automatically.')
            ->assertSee(__('form_builder.cv_keep_hint'))
            ->call('touchPeriod', 'cv')->assertSet('touched', [])
            ->set('fields.1.keep_months', '6')->assertForbidden();
    });
});
