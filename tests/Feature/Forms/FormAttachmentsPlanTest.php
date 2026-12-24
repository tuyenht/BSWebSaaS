<?php

use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Forms\Actions\SaveForm;
use App\Modules\Forms\Components\FormComponent;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Forms\Support\FormTemplates;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\EdgeCache\PurgePlanEdgeCache;
use App\Modules\Storefront\EdgeCache\PurgeSiteEdgeCache;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Actions\SetPlanFeatures;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Tenant;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * `forms.attachments` decides whether a website's forms take drawings and pictures (the `cad` and `img`
 * kinds of «Tệp đính kèm»); CVs stay the platform's own setting. Off, such a field is neither offered in
 * «Biểu mẫu» nor drawn or kept on the website, a field already there is kept as it is, and the lead is
 * always kept. The plans decide drawing and collecting while config('forms.attachments_by_plan') is on, as
 * shipped (off, every website's fields take what the platform takes, as before the key existed); adding a
 * new such field asks the plan either way. These tests switch it on unless they say otherwise.
 */

beforeEach(function (): void {
    seedTenancy();
    deleteAllPlans();
    Notification::fake();
    Cache::flush(); // the per-IP rate limiter
    Storage::fake('leads');
    config(['services.turnstile.secret_key' => '', 'services.turnstile.site_key' => '', 'forms.file_kinds' => ['cad', 'img'], 'forms.attachments_by_plan' => true]);
});

afterEach(function (): void {
    // a plan change's history row holds its plans (ON DELETE RESTRICT)
    DB::connection('pgsql_admin')->statement('delete from tenant_history where from_plan_id is not null or to_plan_id is not null');
    deleteAllPlans();
});

/**
 * Puts customer 1 and its websites on a plan the sales catalog composed (its item carries a grant of its
 * own) with $grants as its table. Written on the privileged connection.
 *
 * @param  array<string, bool|int>  $grants
 */
function fapComposedPlan(array $grants): int
{
    $admin = DB::connection('pgsql_admin');
    $key = 'fap-'.strtolower((string) Str::ulid());
    $plan = (int) $admin->table('plans')->insertGetId(['key' => $key, 'name' => 'Gói '.$key, 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    foreach ($grants as $feature => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $feature, 'value' => json_encode($value)]);
    }
    $item = (int) $admin->table('billing_items')->insertGetId([
        'code' => 'plan.'.$key, 'kind' => 'plan', 'plan_id' => $plan, 'recurrence' => 'monthly', 'scope' => 'site', 'is_sold' => false, 'sort_order' => 0,
    ]);
    $admin->table('billing_item_grants')->insert(['item_id' => $item, 'feature_key' => 'users.max', 'value' => '10']);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
    $admin->table('sites')->where('tenant_id', 1)->update(['plan_id' => $plan]);

    return $plan;
}

/** A quote form of site 1 with a file field of $kind, made as staff could have made it before the key. */
function fapForm(string $kind = 'cad'): Form
{
    return app(Tenancy::class)->enter(1, function () use ($kind): Form {
        $form = Form::query()->create(['key' => 'quote', 'name' => ['vi' => 'Báo giá'], 'status' => 'active', 'notify_emails' => []]);
        $form->fields()->createMany([
            ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1],
            ['key' => 'drawing', 'type' => 'file', 'label' => ['vi' => 'Tệp kèm theo'], 'is_required' => false, 'sort_order' => 2,
                'options' => ['accept' => $kind], 'validation' => ['max_files' => 2, ...($kind === 'cv' ? ['keep_months' => 3] : [])]],
        ]);

        return $form;
    });
}

/** What the website draws of the quote form, and what one send with a file keeps: [field keys, files kept, leads]. */
function fapSend(UploadedFile $file): array
{
    app()->forgetScopedInstances(); // a new request: the plan is read again
    $drawn = array_column(app(Tenancy::class)->enter(1, fn () => app(FormComponent::class)->data(['form_key' => 'quote']))['fields'], 'key');
    Cache::flush();
    $takesCv = app(Tenancy::class)->enter(1, fn (): bool => FormFieldTypes::fileKind(FormField::query()->where('key', 'drawing')->firstOrFail()) === 'cv');
    test()->from('http://a.test/bao-gia')->post('http://a.test/forms/quote', ['name' => 'Bình', 'drawing' => [$file], ...($takesCv ? ['_cv_months' => ['drawing' => '3']] : [])])->assertSessionHasNoErrors();

    return app(Tenancy::class)->enter(1, fn (): array => [
        $drawn,
        FormSubmissionFile::query()->where('status', FormSubmissionFile::STORED)->count(),
        FormSubmission::query()->count(),
    ]);
}

function fapStep(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('banh-rang.step', "ISO-10303-21;\nHEADER;\n".str_repeat('x', 64));
}

function fapPng(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('anh.png', "\x89PNG\r\n\x1A\n".str_repeat('x', 64));
}

function fapManager(): User
{
    truncateRbac();
    test()->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'admin', ['forms.view', 'forms.manage']));

    return $user->fresh();
}

it('takes drawings and pictures only on a website whose plan takes them, and leaves CVs to the platform', function (): void {
    $kinds = function (): array {
        app()->forgetScopedInstances(); // a new request: the plan is read again

        return app(Tenancy::class)->enter(1, fn (): array => FormFieldTypes::fileKinds());
    };

    // no plan and no value of its own: the switch's default, off
    expect($kinds())->toBe([]);
    config(['forms.file_kinds' => ['cad', 'cv', 'img']]);
    expect($kinds())->toBe(['cv']);

    $plan = fapComposedPlan(['users.max' => 10]);
    expect($kinds())->toBe(['cv']);
    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'forms.attachments', 'value' => 'true']);
    expect($kinds())->toBe(['cad', 'cv', 'img']);

    // the platform still holds back what it holds back, the plan's switch notwithstanding
    config(['forms.file_kinds' => ['img']]);
    expect($kinds())->toBe(['img']);
    config(['forms.file_kinds' => ['cad', 'img']]);
    expect($kinds())->toBe(['cad', 'img']);

    // a website's own value wins over its plan, as for every feature
    enableFormAttachments(1);
    DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->update(['value' => 'false']);
    expect($kinds())->toBe([]);

    // no website: nothing is the website's
    app()->forgetScopedInstances();
    expect(FormFieldTypes::fileKinds())->toBe([]);
});

it('neither draws nor keeps a drawing or picture field while the plan does not take them, keeps the lead, and takes them once it does', function (): void {
    $plan = fapComposedPlan(['users.max' => 10]); // a plan the catalog composed, without «Nhận yêu cầu báo giá kèm tệp»
    fapForm('cad');

    expect(fapSend(fapStep()))->toBe([['name'], 0, 1]);
    // the field and its settings are kept as they were
    expect(app(Tenancy::class)->enter(1, fn () => FormField::query()->where('key', 'drawing')->value('options')))->toBe(['accept' => 'cad']);

    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'forms.attachments', 'value' => 'true']);
    expect(fapSend(fapStep()))->toBe([['name', 'drawing'], 1, 2]);
});

it('keeps taking CVs on a website without the switch while the platform takes them', function (): void {
    config(['forms.file_kinds' => ['cad', 'cv', 'img']]);
    fapComposedPlan(['users.max' => 10]);
    fapForm('cv');

    expect(fapSend(UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n".str_repeat('x', 64))))->toBe([['name', 'drawing'], 1, 1]);
});

it('reads a field naming no kind as a drawing, gated with them', function (): void {
    fapComposedPlan(['users.max' => 10]);
    app(Tenancy::class)->enter(1, function (): void {
        $form = Form::query()->create(['key' => 'quote', 'name' => ['vi' => 'Báo giá'], 'status' => 'active', 'notify_emails' => []]);
        $form->fields()->createMany([
            ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1],
            ['key' => 'drawing', 'type' => 'file', 'label' => ['vi' => 'Tệp'], 'is_required' => false, 'sort_order' => 2, 'options' => [], 'validation' => []],
        ]);
    });

    expect(fapSend(fapStep()))->toBe([['name'], 0, 1]);
    enableFormAttachments(1);
    expect(fapSend(fapPng()))->toBe([['name', 'drawing'], 0, 2])   // a drawing field takes no picture
        ->and(fapSend(fapStep()))->toBe([['name', 'drawing'], 1, 3]);
});

it('offers no drawings or pictures in «Biểu mẫu» while the plan does not take them, refuses them from the page, and keeps a field that has one', function (): void {
    $manager = fapManager();
    fapComposedPlan(['users.max' => 10]);
    $form = fapForm('img');
    app()->forgetScopedInstances();

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        // the quote starting point comes without its drawings field
        expect(array_column(FormTemplates::fields('quote', 'vi'), 'key'))->not->toContain('drawing');

        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSee(__('form_builder.fields_hint_rest', ['n' => 10]));
        // the field already there keeps its kind and is saved as it is
        $page->set('fields.0.label', 'Tên')->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'));
        expect(FormField::query()->where('form_id', $form->id)->where('key', 'drawing')->value('options'))->toBe(['accept' => 'img']);

        $count = count($page->get('fields'));
        $page->call('addField', 'file');
        expect($page->get('fields'))->toHaveCount($count);
        $page->set('fields.0.type', 'file')->assertForbidden();
    });

    // a save made straight from the action refuses a new field of a gated kind
    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(SaveForm::class)->handle(null, [
        'name' => 'Mới', 'success' => '', 'active' => true, 'emails' => [],
        'fields' => [['key' => 'drawing', 'type' => 'file', 'label' => 'Bản vẽ', 'required' => false, 'choices' => '', 'accept' => 'cad', 'max_files' => 1]],
    ], 'vi')))->toThrow(InvalidArgumentException::class);

    // with CVs on, only CVs are offered
    config(['forms.file_kinds' => ['cad', 'cv', 'img']]);
    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])->call('addField', 'file');
        $i = count($page->get('fields')) - 1;
        expect($page->get("fields.{$i}"))->toMatchArray(['type' => 'file', 'accept' => 'cv']);
        $page->set("fields.{$i}.accept", 'cad')->assertForbidden();
    });

    // once the website takes them, they are offered again
    enableFormAttachments(1);
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])->call('addField', 'file');
        $i = count($page->get('fields')) - 1;
        expect($page->get("fields.{$i}"))->toMatchArray(['type' => 'file', 'accept' => 'cad'])
            ->and(array_column(FormTemplates::fields('quote', 'vi'), 'key'))->toContain('drawing');
    });
});

it('ships with the plans deciding: a drawing field the plan does not take is hidden, its file not kept, the field and the lead kept', function (): void {
    expect((require base_path('config/forms.php'))['attachments_by_plan'])->toBeTrue();
    config(['forms.attachments_by_plan' => (require base_path('config/forms.php'))['attachments_by_plan']]);
    fapComposedPlan(['users.max' => 10]); // a plan the catalog composed, without «Nhận yêu cầu báo giá kèm tệp»
    fapForm('cad');

    expect(fapSend(fapStep()))->toBe([['name'], 0, 1])
        ->and(app(Tenancy::class)->enter(1, fn () => FormField::query()->where('key', 'drawing')->value('options')))->toBe(['accept' => 'cad']);
});

it('with the switch off, draws and keeps a website\'s fields as the platform takes them, while a new one asks the plan', function (): void {
    config(['forms.attachments_by_plan' => false]);
    $manager = fapManager();
    fapComposedPlan(['users.max' => 10]); // a plan the catalog composed, without «Nhận yêu cầu báo giá kèm tệp»
    $form = fapForm('cad');
    app()->forgetScopedInstances();

    // drawing and collecting: the platform's kinds, the plan never read
    $kinds = [];
    $queries = app(Tenancy::class)->enter(1, function () use (&$kinds): int {
        return countQueries(function () use (&$kinds): void {
            $kinds = FormFieldTypes::fileKinds();
        });
    });
    expect($kinds)->toBe(['cad', 'img'])
        ->and($queries)->toBe(0)
        ->and(fapSend(fapStep()))->toBe([['name', 'drawing'], 1, 1]);

    // adding: the plan decides even with the switch off
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        expect(FormFieldTypes::addableFileKinds())->toBe([])
            ->and(array_column(FormTemplates::fields('quote', 'vi'), 'key'))->not->toContain('drawing');
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSee(__('form_builder.fields_hint_rest', ['n' => 10]));
        // the drawing field already there keeps its kind and is saved as it is
        $page->set('fields.0.label', 'Tên')->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'));
        expect(FormField::query()->where('form_id', $form->id)->where('key', 'drawing')->value('options'))->toBe(['accept' => 'cad']);

        $count = count($page->get('fields'));
        $page->call('addField', 'file');
        expect($page->get('fields'))->toHaveCount($count);
        $page->set('fields.0.type', 'file')->assertForbidden();
    });
    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(SaveForm::class)->handle(null, [
        'name' => 'Mới', 'success' => '', 'active' => true, 'emails' => [],
        'fields' => [['key' => 'drawing', 'type' => 'file', 'label' => 'Bản vẽ', 'required' => false, 'choices' => '', 'accept' => 'cad', 'max_files' => 1]],
    ], 'vi')))->toThrow(InvalidArgumentException::class);

    // the existing field is still drawn after the save (the save added the consent box, so no send here)
    app()->forgetScopedInstances();
    expect(array_column(app(Tenancy::class)->enter(1, fn () => app(FormComponent::class)->data(['form_key' => 'quote']))['fields'], 'key'))
        ->toContain('drawing');
});

it('lets a website on a plan from before the catalog, or with no plan, keep adding drawings with the switch off once the keep run gave it the key', function (bool $onOldPlan): void {
    config(['forms.attachments_by_plan' => false]);
    $manager = fapManager();
    $admin = DB::connection('pgsql_admin');
    if ($onOldPlan) {
        // a plan staff made by hand before the catalog: no sales item, the key not held yet
        $plan = (int) $admin->table('plans')->insertGetId(['key' => 'fap-old', 'name' => 'Gói cũ', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
    }
    app()->forgetScopedInstances();
    expect(app(Tenancy::class)->enter(1, fn (): array => FormFieldTypes::addableFileKinds()))->toBe([]);

    test()->artisan('billing:keep-existing-features', ['--key' => ['forms.attachments']])->assertSuccessful();
    app()->forgetScopedInstances();

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        expect(FormFieldTypes::addableFileKinds())->toBe(['cad', 'img'])
            ->and(array_column(FormTemplates::fields('quote', 'vi'), 'key'))->toContain('drawing');
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['purpose' => 'quote'])->call('addField', 'file');
        $i = count($page->get('fields')) - 1;
        expect($page->get("fields.{$i}"))->toMatchArray(['type' => 'file', 'accept' => 'cad']);
        $page->set("fields.{$i}.accept", 'img')->assertSet("fields.{$i}.accept", 'img')
            ->set("fields.{$i}.label", 'Ảnh mẫu')->set('name', 'Báo giá mới')->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'));
        expect(FormField::query()->where('type', 'file')->orderBy('id')->get()->map(fn (FormField $f): string => FormFieldTypes::fileKind($f))->all())
            ->toBe(['cad', 'img']);
    });

    if ($onOldPlan) {
        $admin->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    }
})->with([
    'a plan from before the catalog' => [true],
    'no plan' => [false],
]);

it('keeps the file type on a kept field\'s own type list while no kind may be added, and lets it be chosen again', function (): void {
    $manager = fapManager();
    fapComposedPlan(['users.max' => 10]);
    $form = fapForm('img');
    app()->forgetScopedInstances();

    app(Tenancy::class)->enter(1, function () use ($manager, $form): void {
        $options = function (string $html, string $key): array {
            $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

            return array_map(fn (Element $o): string => (string) $o->getAttribute('value'), iterator_to_array($dom->querySelectorAll("#bm-t-{$key} option")));
        };
        $page = Livewire::actingAs($manager)->test(FormEditor::class, ['ulid' => $form->ulid]);
        $page->call('toggleField', 'drawing');
        expect($options($page->html(), 'drawing'))->toContain('file')
            ->and($page->get('fields.1'))->toMatchArray(['key' => 'drawing', 'type' => 'file', 'accept' => 'img']);
        $page->call('toggleField', 'name');
        expect($options($page->html(), 'name'))->not->toContain('file');

        // switched to text and back: the kept field takes its kind again; another row may not become one
        $page->set('fields.1.type', 'text')->set('fields.1.type', 'file')->assertOk();
        expect($page->get('fields.1'))->toMatchArray(['type' => 'file', 'accept' => 'img']);
        $page->call('save')->assertSet('toastMsg', __('form_builder.toast_saved'));
        expect(FormField::query()->where('form_id', $form->id)->where('key', 'drawing')->first(['type', 'options'])?->only(['type', 'options']))
            ->toBe(['type' => 'file', 'options' => ['accept' => 'img']]);
        $page->set('fields.0.type', 'file')->assertForbidden();
    });
});

it('drops the websites\' cached pages when the plan they are on starts or stops taking drawings', function (): void {
    edgeCacheRecorder();
    Bus::fake([PurgeSiteEdgeCache::class, PurgePlanEdgeCache::class]);
    $without = fapComposedPlan(['users.max' => 10]);   // customer 1 and its websites on it
    // a plan staff set by hand that takes them
    $with = (int) DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'fap-hand', 'name' => 'Gói tay', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $with, 'feature_key' => 'forms.attachments', 'value' => 'true']);

    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), Plan::query()->findOrFail($with), 'Khách mua gói kèm tệp');
    expect(Bus::dispatched(PurgeSiteEdgeCache::class)->map(fn (PurgeSiteEdgeCache $job): int => $job->siteId)->sort()->values()->all())->toBe([1, 2]);

    // staff take the switch off the plan
    app(SetPlanFeatures::class)->handle($with, []);
    Bus::assertDispatched(PurgePlanEdgeCache::class, fn (PurgePlanEdgeCache $job): bool => $job->planId === $with);
    Bus::assertNotDispatched(PurgePlanEdgeCache::class, fn (PurgePlanEdgeCache $job): bool => $job->planId === $without);
});
