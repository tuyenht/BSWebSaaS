<?php

use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Admin\Livewire\Forms\FormList;
use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Forms\Actions\EnsureContactForm;
use App\Modules\Forms\Actions\SaveForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/*
 * «Biểu mẫu»: the site's forms — the list with its switch, and the editor (fields, thanks, emails).
 * Gated by the plan (contacts module), then forms.manage through FormPolicy, on every request and
 * write; forms are RLS-isolated per site.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    // both websites may add drawings and pictures (a new such field asks the plan whatever the switch says)
    enableFormAttachments(1);
    enableFormAttachments(2);
});

/**
 * A form of $site with a name and an email field, then the consent box.
 */
function seedBuilderForm(int $site, string $key, string $name, string $status = 'active', array $emails = []): Form
{
    return app(Tenancy::class)->enter($site, function () use ($key, $name, $status, $emails): Form {
        $form = Form::query()->create(['key' => $key, 'name' => ['vi' => $name, 'en' => $name.' EN'], 'status' => $status, 'notify_emails' => $emails]);
        $form->fields()->create(['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên', 'en' => 'Name'], 'is_required' => true, 'sort_order' => 1]);
        $form->fields()->create(['key' => 'email', 'type' => 'email', 'label' => ['vi' => 'Email'], 'is_required' => false, 'sort_order' => 2]);
        $form->fields()->create(['key' => 'consent', 'type' => 'checkbox', 'label' => ['vi' => 'Tôi đồng ý'], 'is_required' => true, 'sort_order' => 3]);

        return $form;
    });
}

function builderManager(int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'admin', ['forms.view', 'forms.manage']));

    return $user->fresh();
}

/** @return list<string> */
function fieldKeys(Form $form): array
{
    return FormField::query()->where('form_id', $form->id)->orderBy('sort_order')->pluck('key')->all();
}

it('lists the site forms with their lead counts, recipients and the system mark for a manager', function (): void {
    $manager = builderManager();
    $contact = seedBuilderForm(1, 'contact', 'Liên hệ', emails: ['a@congty.vn', 'b@congty.vn']);
    seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá', 'disabled');
    app(Tenancy::class)->enter(1, function () use ($contact): void {
        foreach (['new', 'read', 'spam'] as $status) {
            FormSubmission::query()->create(['form_id' => $contact->id, 'data' => [], 'status' => $status, 'is_spam' => $status === 'spam']);
        }
    });

    $this->actingAs($manager)->get('http://a.test/admin/form-builder')
        ->assertOk()
        ->assertSee(__('form_builder.title'))
        ->assertSee('Liên hệ')
        ->assertSee('Yêu cầu báo giá')
        ->assertSee(trans_choice('form_builder.leads_n', 2, ['n' => 2]))
        ->assertSee(__('form_builder.mail_more', ['first' => 'a@congty.vn', 'n' => 1]))
        ->assertSee(__('form_builder.mail_none'))
        ->assertSee(__('form_builder.system'));
});

it('shows a member who can only read leads the no-permission card, with the way to the leads, and no form', function (): void {
    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'editor', ['forms.view']));
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    foreach (['http://a.test/admin/form-builder', 'http://a.test/admin/form-builder/'.$form->ulid.'/edit', 'http://a.test/admin/form-builder/create/quote'] as $url) {
        $this->actingAs($viewer)->get($url)
            ->assertOk()
            ->assertSee('data-state="noperm"', false)
            ->assertSee(__('form_builder.open_contacts'))
            ->assertDontSee('Yêu cầu báo giá');
    }
});

it('shows the plan card when the site plan has no contacts module', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->delete();
    $manager = builderManager();
    seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    $this->actingAs($manager)->get('http://a.test/admin/form-builder')
        ->assertOk()
        ->assertSee('data-state="plan"', false)
        ->assertDontSee('Yêu cầu báo giá');
});

it('never lists, opens or switches a form of another site', function (): void {
    $manager = builderManager(1);
    seedBuilderForm(1, 'bao-gia', 'Alpha báo giá');
    $other = seedBuilderForm(2, 'tu-van', 'Bravo tư vấn');

    $this->actingAs($manager)->get('http://a.test/admin/form-builder')->assertOk()
        ->assertSee('Alpha báo giá')->assertDontSee('Bravo tư vấn');
    $this->actingAs($manager)->get('http://a.test/admin/form-builder/'.$other->ulid.'/edit')->assertNotFound();

    app(Tenancy::class)->enter(1, function () use ($manager, $other): void {
        Livewire::actingAs($manager)->test(FormList::class)
            ->call('setActive', $other->ulid, false)
            ->assertSet('toastTone', 'error');
    });
    app(Tenancy::class)->enter(2, fn () => expect(Form::query()->find($other->id)?->status)->toBe('active'));
});

it('switches a form off and back on with undo for a manager', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormList::class)
            ->call('setActive', $form->ulid, false)
            ->assertSet('toastMsg', __('form_builder.toast_off', ['name' => 'Yêu cầu báo giá']));
        expect(Form::query()->find($form->id)?->status)->toBe('disabled');

        $page->call('undoLast');
        expect(Form::query()->find($form->id)?->status)->toBe('active');
    });
});

it('refuses the switch to a member without forms.manage', function (): void {
    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'editor', ['forms.view']));
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($viewer, $form): void {
        Livewire::actingAs($viewer->fresh())->test(FormList::class)
            ->call('setActive', $form->ulid, false)
            ->assertSet('toastTone', 'error');
        expect(Form::query()->find($form->id)?->status)->toBe('active');
    });
});

it('filters by group, by a search that ignores Vietnamese marks, and by leads received', function (): void {
    $manager = builderManager();
    $quote = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');
    seedBuilderForm(1, 'tu-van', 'Đăng ký tư vấn', 'disabled');
    $advice = seedBuilderForm(1, 'hoi-dap', 'Hỏi đáp kỹ thuật');
    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->create(['form_id' => $quote->id, 'data' => [], 'status' => 'new']));
    // a form whose only lead is in the Trash has received none, as «Khách liên hệ» shows it
    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->create(['form_id' => $advice->id, 'data' => [], 'status' => 'read'])
        ->forceFill(['deleted_at' => now()])->save());

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(FormList::class)
            ->set('has', ['no'])->assertSee('Hỏi đáp kỹ thuật')
            ->set('has', ['yes'])->assertDontSee('Hỏi đáp kỹ thuật')
            ->set('has', [])
            ->set('search', 'bao gia')->assertSee('Yêu cầu báo giá')->assertDontSee('Đăng ký tư vấn')
            ->set('search', 'dang ky')->assertSee('Đăng ký tư vấn')->assertDontSee('Yêu cầu báo giá')
            ->set('search', '')->set('tab', 'off')->assertSee('Đăng ký tư vấn')->assertDontSee('Yêu cầu báo giá')
            ->set('tab', 'all')->set('has', ['yes'])->assertSee('Yêu cầu báo giá')->assertDontSee('Đăng ký tư vấn')
            ->set('has', ['no'])->assertSee('Đăng ký tư vấn')->assertDontSee('Yêu cầu báo giá');
    });
});

it('lists forms on a flat query budget (lead counts in one statement)', function (bool $byPlan, int $budget): void {
    $manager = builderManager();
    foreach (range(1, 8) as $i) {
        $form = seedBuilderForm(1, 'form-'.$i, 'Biểu mẫu '.$i, $i % 2 === 0 ? 'active' : 'disabled', ['x'.$i.'@congty.vn']);
        app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->create(['form_id' => $form->id, 'data' => [], 'status' => 'new']));
    }
    config(['forms.attachments_by_plan' => $byPlan]);
    // the dearest way to answer whether drawings and pictures may be added (the starting points ask with
    // the switch either way): no value of the website's own, its customer's plan grants the key
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->table('site_features')->where('site_id', 1)->where('feature_key', 'forms.attachments')->delete();
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'fb-files', 'name' => 'Gói tệp', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'forms.attachments', 'value' => 'true']);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);

    warmPlatformBrand(); // in production a request of the last minute has filled the shared copy of the platform's name
    warmIdleMinutes();
    $count = countQueries(fn () => $this->actingAs($manager)->get('http://a.test/admin/form-builder')->assertOk()->assertSee('Biểu mẫu 8')
        ->assertSee(__('form_builder.purpose_desc.quote_file')));

    $admin->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    deleteAllPlans();
    expect($count)->toBeLessThanOrEqual($budget);
})->with([
    // 22 either way: the starting points ask once per request whether a drawing may be added, the
    // website's own value and its plan's in one statement (measured on the dearest way above);
    // +1: the day's first visit to the website's admin is noted (one UPDATE, then nothing for a day)
    // +1: the account menu's security reminder (one passkey lookup on this address)
    // +1: the payment band under the top bar looks for the website's newest order of a plan
    'the switch off' => [false, 24],
    'the plans decide drawings and pictures' => [true, 24],
]);

it('creates a form from a starting point, with the consent box last and a key from its name', function (): void {
    $manager = builderManager();

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(FormEditor::class, ['purpose' => 'quote'])
            ->assertSet('name', __('form_builder.purpose.quote', [], 'vi'))
            ->assertSet('isNew', true)
            ->set('name', 'Báo giá inox')
            ->call('save')
            ->assertSet('toastMsg', __('form_builder.toast_saved'));

        $form = Form::query()->where('key', 'bao-gia-inox')->firstOrFail();
        expect($form->name['vi'])->toBe('Báo giá inox')
            ->and($form->status)->toBe('active')
            ->and($form->settings['edited'] ?? null)->toBeTrue()
            ->and(fieldKeys($form))->toBe(['name', 'phone', 'email', 'company', 'message', 'drawing', 'consent']);
        $drawing = FormField::query()->where('form_id', $form->id)->where('key', 'drawing')->firstOrFail();
        expect($drawing->type)->toBe('file')
            ->and($drawing->options['accept'] ?? null)->toBe('cad')
            ->and($drawing->validation['max_files'] ?? null)->toBe(3);
    });
});

it('holds CVs back unless the platform turns them on', function (): void {
    expect(config('forms.file_kinds'))->toBe(['cad', 'img']);
});

it('starts an application form with a one-file CV field when CVs are on, and leaves it out while they are held back', function (): void {
    $manager = builderManager();
    config(['forms.file_kinds' => ['cad', 'cv', 'img']]);

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['purpose' => 'application']);
        $i = array_search('cv', array_column($page->get('fields'), 'key'), true);

        // no period is chosen for the member: the form is not saved until they choose one
        $page->call('save')->assertDispatched('bm-focus', id: 'bm-k-cv');
        expect(Form::query()->count())->toBe(0);
        $page->set("fields.{$i}.keep_months", 2)->assertForbidden();
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['purpose' => 'application'])
            ->set("fields.{$i}.keep_months", '6')->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'));
        expect($page->instance()->changeCount())->toBe(0);
        $form = Form::query()->latest('id')->firstOrFail();
        $cv = FormField::query()->where('form_id', $form->id)->where('key', 'cv')->firstOrFail();
        expect([$cv->type, $cv->options['accept'] ?? null, $cv->validation])->toBe(['file', 'cv', ['max_files' => 1, 'keep_months' => 6]]);

        config(['forms.file_kinds' => ['cad', 'img']]);
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['purpose' => 'application']);
        expect(array_column($page->get('fields'), 'key'))->not->toContain('cv');
    });
});

it('refuses an unknown starting point', function (): void {
    $manager = builderManager();

    $this->actingAs($manager)->get('http://a.test/admin/form-builder/create/nope')->assertNotFound();
});

it('saves renamed, reordered, removed and new fields in place and keeps the consent box last', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');
    $nameId = app(Tenancy::class)->enter(1, fn () => FormField::query()->where('form_id', $form->id)->where('key', 'name')->value('id'));

    app(Tenancy::class)->enter(1, function () use ($manager, $form, $nameId): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSet('saved.name', 'Yêu cầu báo giá');
        expect($page->instance()->changeCount())->toBe(0);
        // up/down are meant to be pressed again and again: the shared double-click guard leaves them alone
        expect(substr_count($page->html(), 'wire:click="move('))->toBeGreaterThan(0)
            ->toBe(preg_match_all('/wire:click="move\([^"]*\)" data-repeat/', $page->html()));

        $page->set('fields.0.label', 'Tên của bạn')
            ->call('move', 'email', -1)
            ->call('addField', 'select');
        $key = $page->get('openKey');
        $i = count($page->get('fields')) - 1;
        $page->set("fields.{$i}.label", 'Vật liệu')
            ->set("fields.{$i}.choices", "Inox 304\nNhôm\n\nInox 304")
            ->call('removeField', 'email');
        // name, new field, removed field, order = 3 (the order change is between the kept fields only)
        expect($page->instance()->changeCount())->toBe(3);
        $page->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'));

        $fields = FormField::query()->where('form_id', $form->id)->orderBy('sort_order')->get()->keyBy('key');
        expect(fieldKeys($form))->toBe(['name', $key, 'consent'])
            ->and($fields['name']->id)->toBe($nameId)
            ->and($fields['name']->label)->toEqual(['vi' => 'Tên của bạn', 'en' => 'Name'])
            ->and(array_column($fields[$key]->options['choices'], 'value'))->toBe(['inox-304', 'nhom'])
            ->and($fields['consent']->is_required)->toBeTrue();
        expect($page->instance()->changeCount())->toBe(0);
    });
});

it('adds a number, a day, one choice and several choices, and keeps each with its choices', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSeeHtml("addField('number')")->assertSeeHtml("addField('date')")
            ->assertSeeHtml("addField('radio')")->assertSeeHtml("addField('checkboxes')")
            ->assertSee(__('form_builder.fields_hint_rest', ['n' => 11]));
        $keys = [];
        foreach (['number' => 'Số lượng', 'date' => 'Ngày hẹn', 'radio' => 'Khung giờ', 'checkboxes' => 'Dịch vụ'] as $type => $label) {
            $page->call('addField', $type);
            $i = count($page->get('fields')) - 1;
            $keys[$type] = $page->get("fields.{$i}.key");
            $page->set("fields.{$i}.label", $label);
            if ($type === 'radio' || $type === 'checkboxes') {
                $page->assertSeeHtml('id="bm-o-'.$keys[$type].'"')->set("fields.{$i}.choices", "Buổi sáng\nBuổi chiều");
            }
        }
        $page->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'));

        $fields = FormField::query()->where('form_id', $form->id)->get()->keyBy('key');
        expect(fieldKeys($form))->toBe(['name', 'email', ...array_values($keys), 'consent'])
            ->and($fields[$keys['number']]->type)->toBe('number')
            ->and($fields[$keys['date']]->type)->toBe('date')
            ->and($fields[$keys['radio']]->type)->toBe('radio')
            ->and(array_column($fields[$keys['radio']]->options['choices'], 'value'))->toBe(['buoi-sang', 'buoi-chieu'])
            ->and($fields[$keys['checkboxes']]->type)->toBe('checkboxes')
            ->and(array_column($fields[$keys['checkboxes']]->options['choices'], 'value'))->toBe(['buoi-sang', 'buoi-chieu']);
    });
});

it('asks for the choices of «Chọn một» and «Chọn nhiều» before saving', function (string $type): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form, $type): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])->call('addField', $type);
        $page->set('fields.2.label', 'Khung giờ')->call('save')->assertSee(__('form_builder.choices_error'));

        expect(fieldKeys($form))->toBe(['name', 'email', 'consent']);
    });
})->with(['radio', 'checkboxes']);

it('saves every type the editor offers and still refuses a type it does not know', function (): void {
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');
    $save = fn (string $type, string $choices = '') => app(Tenancy::class)->enter(1, fn () => app(SaveForm::class)->handle($form->fresh(), [
        'name' => 'Báo giá', 'success' => '', 'active' => true, 'emails' => [],
        'fields' => [['key' => 'name', 'type' => 'text', 'label' => 'Họ tên', 'required' => true, 'choices' => ''],
            ['key' => 'answer', 'type' => $type, 'label' => 'Câu hỏi', 'required' => false, 'choices' => $choices]],
    ], 'vi'));

    foreach (['number' => '', 'date' => '', 'radio' => "A\nB", 'checkboxes' => "A\nB"] as $type => $choices) {
        $save($type, $choices);
        expect(app(Tenancy::class)->enter(1, fn () => FormField::query()->where('form_id', $form->id)->where('key', 'answer')->value('type')))->toBe($type);
    }

    expect(fn () => $save('color'))->toThrow(InvalidArgumentException::class);
});

it('says a moved field\'s new place in a region that was already there, and says nothing when nothing moved', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $region = '<p class="sr-only" role="status" aria-live="polite" data-moved>';
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSee($region, false)->assertDontSee('bm-said-', false)
            // the first field cannot go up, the last cannot go down, a drop on its own place is no move
            ->call('move', 'name', -1)->call('move', 'email', 1)->call('sortField', 'email', 1)
            ->assertSet('said', '')->assertSet('saidSeq', 0)->assertNotDispatched('bm-focus');

        $page->call('move', 'email', -1)
            ->assertSet('said', __('form_builder.moved_up', ['label' => 'Email', 'n' => 1]))
            ->assertDispatched('bm-focus', id: 'bm-up-email', back: true)
            ->assertSee('id="bm-up-email"', false)
            ->assertSeeHtml('wire:key="bm-said-1"');
        $page->call('move', 'email', 1)
            ->assertSet('said', __('form_builder.moved_down', ['label' => 'Email', 'n' => 2]))
            ->assertDispatched('bm-focus', id: 'bm-dn-email', back: true)
            ->assertSee('id="bm-dn-email"', false);
        // the same words again are a new element, so they are read again
        $page->call('move', 'email', -1)->assertSeeHtml('wire:key="bm-said-3"');

        $page->call('sortField', 'email', 9)
            ->assertSet('said', __('form_builder.moved_to', ['label' => 'Email', 'n' => 2]))
            ->assertSet('saidSeq', 4);
        $page->set('fields.1.label', '  ')->call('sortField', 'email', 0)
            ->assertSet('said', __('form_builder.moved_to', ['label' => __('form_builder.field_unnamed'), 'n' => 1]));
        expect(array_column($page->get('fields'), 'key'))->toBe(['email', 'name']);
    });
});

it('puts a removed field back with undo', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->call('removeField', 'name')
            ->assertSet('toastMsg', __('form_builder.toast_field_removed', ['label' => 'Họ tên']))
            ->call('undoLast');
        expect(array_column($page->get('fields'), 'key'))->toBe(['name', 'email'])
            ->and($page->instance()->changeCount())->toBe(0);
    });
});

it('keeps an empty name or field label from being saved and shows where', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set('name', '  ')
            ->assertSee(__('form_builder.name_error'))
            ->set('fields.1.label', '')
            ->call('save')
            ->assertSet('toastMsg', '')
            ->assertSee(__('form_builder.field_label_error'))
            ->assertDispatched('bm-focus', id: 'bm-name');

        expect(Form::query()->find($form->id)?->name['vi'])->toBe('Yêu cầu báo giá');
    });
});

it('keeps a select field without choices from being saved', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])->call('addField', 'select');
        $page->set('fields.2.label', 'Vật liệu')->call('save')->assertSee(__('form_builder.choices_error'));

        expect(fieldKeys($form))->toBe(['name', 'email', 'consent']);
    });
});

it('adds lead email recipients, refusing a malformed or repeated one', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá', emails: ['kd@congty.vn']);

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set('newEmail', 'not-an-email')->call('addEmail')->assertSet('emailError', __('form_builder.email_invalid'))
            ->set('newEmail', 'KD@congty.vn')->call('addEmail')->assertSet('emailError', __('form_builder.email_dup'))
            ->set('newEmail', 'ban-hang@congty.vn')->call('addEmail')->assertSet('emailError', '')
            ->call('removeEmail', 0)
            ->call('save');

        expect(Form::query()->find($form->id)?->notify_emails)->toBe(['ban-hang@congty.vn']);
    });
});

it('refuses a save from a member without forms.manage', function (): void {
    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'editor', ['forms.view']));
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($viewer, $form): void {
        Livewire::actingAs($viewer->fresh())->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSee('data-state="noperm"', false)
            ->set('name', 'Đổi tên')
            ->call('save');

        expect(Form::query()->find($form->id)?->name['vi'])->toBe('Yêu cầu báo giá');
    });
});

it('refuses a field key, a field kind or the recipients set straight from the page', function (string $property, mixed $value): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form, $property, $value): void {
        Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set($property, $value)
            ->assertForbidden();
    });
})->with([
    'key' => ['fields.0.key', 'consent'],
    'kind' => ['fields.0.type', 'color'],
    'a kind of file the platform has not' => ['fields.0.accept', 'exe'],
    'too many files' => ['fields.0.max_files', 9],
    'all fields' => ['fields', []],
    'a row the draft has not' => ['fields.9.label', 'Thêm'],
    'a row named with a leading zero' => ['fields.00.label', 'Thêm'],
    'a list as a label' => ['fields.0.label', ['x']],
    'a word as required' => ['fields.0.required', 'yes'],
]);

it('keeps a form with nothing to fill in but tick boxes from being saved', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->call('removeField', 'name')
            ->call('removeField', 'email')
            ->assertSee(__('form_builder.fields_none'))
            ->call('addField', 'checkbox');
        $page->set('fields.0.label', 'Nhận bản tin')
            ->call('save')
            ->assertSee(__('form_builder.fields_none'))
            ->assertDispatched('bm-focus', id: 'bm-add');

        expect(fieldKeys($form))->toBe(['name', 'email', 'consent']);
        expect(fn () => app(SaveForm::class)->handle($form, [
            'name' => 'X', 'success' => '', 'active' => true, 'emails' => [],
            'fields' => [['key' => 'tick', 'type' => 'checkbox', 'label' => 'Đồng ý nhận tin', 'required' => false, 'choices' => '']],
        ], 'vi'))->toThrow(InvalidArgumentException::class);
    });
});

it('puts the cursor on the message when a full form holds only tick boxes', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->call('removeField', 'name')
            ->call('removeField', 'email');
        foreach (range(1, FormDraft::MAX_FIELDS) as $i) {
            $page->call('addField', 'checkbox');
        }
        $page->call('save')->assertDispatched('bm-focus', id: 'bm-add-err');
    });
});

it('gives an added email or phone box the key the inbox reads, once', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->call('addField', 'tel')
            ->call('addField', 'email');
        $keys = array_column($page->get('fields'), 'key');

        expect($keys[2])->toBe('phone')
            ->and($keys[3])->not->toBe('email')
            ->and($keys[3])->toStartWith('email_');
    });
});

it('keeps a removed email box\'s key for its undo when another email box is added', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->call('removeField', 'email')
            ->call('addField', 'email')
            ->call('undoLast');
        $keys = array_column($page->get('fields'), 'key');

        expect($keys)->toContain('email')
            ->and(count($keys))->toBe(3);
    });
});

it('lets the page change a field\'s kind, required mark and choices', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set('fields.0.type', 'select')
            ->set('fields.0.choices', "Một\nHai")
            ->set('fields.0.required', false)
            ->set('active', false)
            ->call('save')
            ->assertSet('toastMsg', __('form_builder.toast_saved'));

        $field = FormField::query()->where('form_id', $form->id)->where('key', 'name')->firstOrFail();
        expect($field->type)->toBe('select')
            ->and($field->is_required)->toBeFalse()
            ->and(Form::query()->find($form->id)?->status)->toBe('disabled');
    });
});

it('adds a file field with the kind and number of files picked, and saves them beside its other settings', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->call('addField', 'file');
        $key = $page->get('openKey');
        $i = count($page->get('fields')) - 1;
        // a new file field starts as drawings, up to 3 files (board «Biểu mẫu»)
        expect($page->get("fields.{$i}"))->toMatchArray(['type' => 'file', 'accept' => 'cad', 'max_files' => 3]);
        $page->assertSee(__('form_builder.file_accept'))
            ->assertSee(__('form_builder.file_size', ['mb' => 20]))
            ->assertSee(__('form_builder.file_ext', ['ext' => '.step · .stp · .iges · .igs · .dwg · .dxf · .pdf']))
            ->set("fields.{$i}.label", 'Ảnh hiện trạng')
            ->set("fields.{$i}.accept", 'img')
            ->set("fields.{$i}.max_files", '5')
            ->assertSee(__('form_builder.file_preview', ['types' => 'JPG, PNG']))
            ->call('save')
            ->assertSet('toastMsg', __('form_builder.toast_saved'));

        $field = FormField::query()->where('form_id', $form->id)->where('key', $key)->firstOrFail();
        expect($field->type)->toBe('file')
            ->and($field->options)->toBe(['accept' => 'img'])
            ->and($field->validation)->toBe(['max_files' => 5])
            ->and(fieldKeys($form))->toBe(['name', 'email', $key, 'consent'])
            ->and($page->instance()->changeCount())->toBe(0);

        // turned into another kind of field, it keeps no file setting
        $page->set("fields.{$i}.type", 'text')->call('save');
        $field->refresh();
        expect([$field->type, $field->options, $field->validation])->toBe(['text', [], []]);
    });
});

it('keeps a kind the platform has since held back on a field that has it, never lets it be picked anew', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'tuyen-dung', 'Ứng tuyển');
    app(Tenancy::class)->enter(1, fn () => FormField::query()->create(['form_id' => $form->id, 'key' => 'cv', 'type' => 'file', 'label' => ['vi' => 'CV'], 'is_required' => false,
        'options' => ['accept' => 'cv'], 'validation' => ['max_files' => 1], 'sort_order' => 3]));
    config(['forms.file_kinds' => ['cad', 'img']]);

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid]);
        expect($page->instance()->changeCount())->toBe(0);
        $page->set('fields.0.label', 'Tên')->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'));
        expect(FormField::query()->where('form_id', $form->id)->where('key', 'cv')->value('options'))->toBe(['accept' => 'cv']);

        // a held-back kind is never newly given to a field, even straight from the page
        $page->call('addField', 'file');
        $i = count($page->get('fields')) - 1;
        $page->set("fields.{$i}.accept", 'cv')->assertForbidden();
    });

    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(SaveForm::class)->handle(null, [
        'name' => 'Mới', 'success' => '', 'active' => true, 'emails' => [],
        'fields' => [['key' => 'cv', 'type' => 'file', 'label' => 'CV', 'required' => false, 'choices' => '', 'accept' => 'cv', 'max_files' => 1]],
    ], 'vi')))->toThrow(InvalidArgumentException::class);
});

it('offers no file type while the platform takes no kind of file', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');
    config(['forms.file_kinds' => []]);

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSee(__('form_builder.fields_hint_rest', ['n' => 10]))
            ->call('addField', 'file');
        expect(array_column($page->get('fields'), 'type'))->not->toContain('file');
        $page->set('fields.0.type', 'file')->assertForbidden();
    });
});

it('refuses a file field from a member without forms.manage', function (): void {
    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'editor', ['forms.view']));
    $form = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($viewer, $form): void {
        Livewire::actingAs($viewer->fresh())->test(FormEditor::class, ['ulid' => $form->ulid])
            ->call('addField', 'file')
            ->call('save');

        expect(fieldKeys($form))->toBe(['name', 'email', 'consent']);
    });
});

it('refuses a new form once the site holds the most forms', function (): void {
    $manager = builderManager();
    app(Tenancy::class)->enter(1, function (): void {
        foreach (range(1, FormDraft::MAX_FORMS) as $i) {
            Form::query()->create(['key' => 'f-'.$i, 'name' => ['vi' => 'F '.$i]]);
        }
    });

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(FormEditor::class, ['purpose' => 'quote'])
            ->call('save')
            ->assertSet('toastMsg', __('form_builder.forms_max', ['max' => FormDraft::MAX_FORMS]));

        expect(Form::query()->count())->toBe(FormDraft::MAX_FORMS);
    });
});

it('never gives a new form the system contact form key', function (): void {
    $manager = builderManager();

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(FormEditor::class, ['purpose' => 'custom'])
            ->set('name', 'Contact')
            ->call('save');

        expect(Form::query()->where('key', 'contact')->exists())->toBeFalse()
            ->and(Form::query()->where('key', 'contact-2')->exists())->toBeTrue();
    });
});

it('lets the system form be changed but never deleted', function (): void {
    $manager = builderManager();
    $system = seedBuilderForm(1, 'contact', 'Liên hệ');
    $other = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    app(Tenancy::class)->enter(1, function () use ($manager, $system, $other): void {
        expect(Gate::forUser($manager)->allows('update', $system))->toBeTrue()
            ->and(Gate::forUser($manager)->allows('delete', $system))->toBeFalse()
            ->and(Gate::forUser($manager)->allows('delete', $other))->toBeTrue();
    });
});

it('no longer brings back a default field the site removed from its contact form', function (): void {
    $manager = builderManager();

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        $form = app(EnsureContactForm::class)->handle([]);
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid]);
        $page->call('removeField', 'message')->call('save');

        app(EnsureContactForm::class)->handle([]);

        expect(fieldKeys($form))->not->toContain('message')
            ->and(fieldKeys($form))->toContain('consent');
    });
});

it('tells the leads inbox the contact form is off and lets a manager turn it back on', function (): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'contact', 'Liên hệ', 'disabled');

    $this->actingAs($manager)->get('http://a.test/admin/forms')->assertOk()
        ->assertSee('data-state="form-off"', false)
        ->assertSee(__('leads.form_off_band', ['name' => 'Liên hệ']))
        ->assertSee(__('leads.form_on'));

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->call('turnFormOn', $form->ulid)
            ->assertSet('toastMsg', __('leads.form_on_toast', ['name' => 'Liên hệ']))
            ->assertDontSee('data-state="form-off"', false);
        expect(Form::query()->find($form->id)?->status)->toBe('active');
    });
});

it('speaks of the contact form only, whatever form the list is filtered to', function (): void {
    $manager = builderManager();
    seedBuilderForm(1, 'contact', 'Liên hệ', 'disabled');
    $quote = seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá', 'disabled');

    $this->actingAs($manager)->get('http://a.test/admin/forms?form[]='.$quote->ulid)->assertOk()
        ->assertSee(__('leads.form_off_band', ['name' => 'Liên hệ']))
        ->assertDontSee(__('leads.form_off_band', ['name' => 'Yêu cầu báo giá']));

    app(Tenancy::class)->enter(1, fn () => Form::query()->where('key', 'contact')->update(['status' => 'active']));
    $this->actingAs($manager)->get('http://a.test/admin/forms?form[]='.$quote->ulid)->assertOk()
        ->assertDontSee('data-state="form-off"', false);
});

it('changes nothing when the form to turn on is not there', function (string $ulid): void {
    $manager = builderManager();
    $form = seedBuilderForm(1, 'contact', 'Liên hệ', 'disabled');

    app(Tenancy::class)->enter(1, function () use ($manager, $form, $ulid): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->call('turnFormOn', $ulid)
            ->assertSet('toastTone', 'error');
        expect(Form::query()->find($form->id)?->status)->toBe('disabled');
    });
})->with(['an unknown ulid' => ['01JZZZZZZZZZZZZZZZZZZZZZZZ'], 'not a ulid' => ['nope']]);

it('shows a member who only reads leads the band without the button, and refuses the turn on', function (): void {
    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'editor', ['forms.view']));
    $form = seedBuilderForm(1, 'contact', 'Liên hệ', 'disabled');

    $this->actingAs($viewer)->get('http://a.test/admin/forms')->assertOk()
        ->assertSee(__('leads.form_on_ask'))
        ->assertDontSee('turnFormOn', false);

    app(Tenancy::class)->enter(1, function () use ($viewer, $form): void {
        Livewire::actingAs($viewer->fresh())->test(Inbox::class)
            ->call('turnFormOn', $form->ulid)
            ->assertForbidden();
        expect(Form::query()->find($form->id)?->status)->toBe('disabled');
    });
});

it('never turns on another site\'s form from the inbox', function (): void {
    $manager = builderManager(1);
    $other = seedBuilderForm(2, 'contact', 'Liên hệ B', 'disabled');

    app(Tenancy::class)->enter(1, function () use ($manager, $other): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->call('turnFormOn', $other->ulid)
            ->assertSet('toastTone', 'error');
    });
    app(Tenancy::class)->enter(2, fn () => expect(Form::query()->find($other->id)?->status)->toBe('disabled'));
});

it('draws a form\'s card as the board does: its switch on the buttons\' row below 768, under the name from 768, «Sửa» outlined', function (): void {
    $manager = builderManager();
    seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá', 'disabled');

    $html = $this->actingAs($manager)->get('http://a.test/admin/form-builder')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString((string) $html, LIBXML_NOERROR);
    $list = $dom->querySelector('.list-rows[data-kind="facts"][data-cols="forms"]');
    expect($list)->not->toBeNull()->and($list->getAttribute('data-card'))->toBe('acts');

    $row = $list->querySelector('.list-r:not(.list-hd)');
    $cells = [];
    foreach ($row->children as $cell) {
        preg_match('/\blist-c-(\w+)/', (string) $cell->getAttribute('class'), $m);
        $cells[] = $m[1] ?? '?';
    }
    // name (with its line and the wide switch), the card's switch, the two facts, the buttons
    expect($cells)->toBe(['main', 'st', 'f1', 'f2', 'act']);

    $name = $row->querySelector('.list-c-main [role="switch"][data-sw="name"]');
    $card = $row->querySelector('.list-c-st > [role="switch"][data-sw="card"]');
    expect($name)->not->toBeNull()->and($card)->not->toBeNull()
        ->and($row->querySelectorAll('[role="switch"]')->length)->toBe(2);
    foreach (['aria-checked', 'aria-label', 'wire:click'] as $attr) {
        expect($card->getAttribute($attr))->toBe($name->getAttribute($attr));
    }
    expect($card->getAttribute('aria-checked'))->toBe('false');

    // «Sửa» is the board's plain button (.sx-btn: the field edge on the card fill), ⋮ beside it
    $edit = $row->querySelector('.list-c-act [data-row-btn]');
    expect((string) $edit->getAttribute('class'))->toContain('border-border-input')->toContain('bg-surface')->not->toMatch('#(^|\s)bg-admin-primary/10(\s|$)#');
});

it('draws the list\'s tool row as the board does: the search across the row, «Liên hệ đã nhận» an outlined button with the filter mark', function (): void {
    $manager = builderManager();
    seedBuilderForm(1, 'bao-gia', 'Yêu cầu báo giá');

    $html = $this->actingAs($manager)->get('http://a.test/admin/form-builder')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString((string) $html, LIBXML_NOERROR);
    $filters = $dom->querySelector('.list-filters');
    expect($filters)->not->toBeNull();

    // the search box grows to the filter button: nothing caps its width
    $search = $filters->parentElement->firstElementChild;
    expect($search->querySelector('#forms-search'))->not->toBeNull()
        ->and((string) $search->getAttribute('class'))->toContain('flex-[1_1_')->not->toContain('max-w-');

    // from 900px «Liên hệ đã nhận» is the board's plain button (.sx-btn: slightly rounded corners, the field edge on the
    // card fill) and carries the filter mark of «Lọc», not the envelope; the «Lọc» button below 900 stays a pill
    $leads = $filters->querySelector('button[data-fsec="leads"]');
    $lf = $filters->querySelector('button[data-lf]');
    expect($leads)->not->toBeNull()->and($lf)->not->toBeNull();
    $own = preg_split('/\s+/', trim((string) $leads->getAttribute('class')));
    expect($own)->toContain('rounded', 'border-border-input', 'bg-surface', 'hover:bg-surface-hover')
        ->not->toContain('rounded-full')->not->toContain('bg-primary/7')
        ->and(preg_split('/\s+/', trim((string) $lf->getAttribute('class'))))->toContain('rounded-full')->not->toContain('rounded')
        ->and((string) $filters->getAttribute('class'))->not->toContain('[&_');
    expect($leads->querySelector('svg path')->getAttribute('d'))->toBe($lf->querySelector('svg path')->getAttribute('d'));
});

/** @return list<string> the names the list shows, top to bottom, for the given order */
function builderOrder(User $manager, ?string $sort = null): array
{
    return app(Tenancy::class)->enter(1, function () use ($manager, $sort): array {
        $test = Livewire::actingAs($manager)->test(FormList::class);
        if ($sort !== null) {
            $test->set('sort', $sort);
        }

        return array_column($test->viewData('rows'), 'name');
    });
}

it('orders the list by creation, newest, name with Vietnamese letters, or most contacts, and falls back on a wrong value', function (): void {
    $manager = builderManager();
    seedBuilderForm(1, 'zalo', 'Zalo');
    $service = seedBuilderForm(1, 'dich-vu', 'Dịch vụ');
    $signup = seedBuilderForm(1, 'dang-ky', 'Đăng ký');
    $other = seedBuilderForm(1, 'dich-vu-2', 'Dịch vụ');
    app(Tenancy::class)->enter(1, function () use ($service, $signup, $other): void {
        foreach ([[$signup, 3], [$service, 1], [$other, 1]] as [$form, $n]) {
            for ($i = 0; $i < $n; $i++) {
                FormSubmission::query()->create(['form_id' => $form->id, 'data' => [], 'status' => 'new']);
            }
        }
    });

    expect(builderOrder($manager))->toBe(['Zalo', 'Dịch vụ', 'Đăng ký', 'Dịch vụ'])
        ->and(builderOrder($manager, 'old'))->toBe(['Zalo', 'Dịch vụ', 'Đăng ký', 'Dịch vụ'])
        ->and(builderOrder($manager, 'new'))->toBe(['Dịch vụ', 'Đăng ký', 'Dịch vụ', 'Zalo'])
        ->and(builderOrder($manager, 'az'))->toBe(['Dịch vụ', 'Dịch vụ', 'Đăng ký', 'Zalo'])
        ->and(builderOrder($manager, 'leads'))->toBe(['Đăng ký', 'Dịch vụ', 'Dịch vụ', 'Zalo'])
        ->and(builderOrder($manager, 'nonsense'))->toBe(['Zalo', 'Dịch vụ', 'Đăng ký', 'Dịch vụ']);

    // equal names keep creation order: the first «Dịch vụ» is the one with its own key
    app(Tenancy::class)->enter(1, function () use ($manager, $service): void {
        $rows = Livewire::actingAs($manager)->test(FormList::class)->set('sort', 'az')->viewData('rows');
        expect($rows[0]['ulid'])->toBe($service->ulid);
    });
});

it('shows the sort control with its four orders and applies a pick', function (): void {
    $manager = builderManager();
    seedBuilderForm(1, 'a', 'Alpha');
    seedBuilderForm(1, 'b', 'Beta');

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(FormList::class)
            ->assertSee('Oldest first')->assertSee('Newest first')->assertSee('Name A → Z')->assertSee('Most contacts first')
            ->call('setSort', 'new')->assertSet('sort', 'new')
            ->call('setSort', 'bogus')->assertSet('sort', 'old');
    });
});

it('reads the same number of queries whatever the sort and the number of forms', function (): void {
    $manager = builderManager();
    $count = function (string $sort) use ($manager): int {
        return app(Tenancy::class)->enter(1, function () use ($manager, $sort): int {
            $test = Livewire::actingAs($manager)->test(FormList::class)->set('sort', $sort);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $test->call('$refresh');
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        });
    };
    seedBuilderForm(1, 'q1', 'Một');
    $few = $count('leads');
    foreach (['q2' => 'Hai', 'q3' => 'Ba', 'q4' => 'Bốn', 'q5' => 'Năm'] as $key => $name) {
        seedBuilderForm(1, $key, $name);
    }

    expect($count('leads'))->toBe($few)->and($count('az'))->toBe($few)->and($count('new'))->toBe($few);
});
