<?php

use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * «Sau khi khách gửi» on the «Biểu mẫu» editor: show the thank-you sentence on the page, or take the
 * visitor to a thank-you page of the website (`settings.redirect_entry`, the page's ulid). The page is
 * checked on save: a published page of THIS website, never another site's, a post or a trashed page.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

function tpForm(): Form
{
    return app(Tenancy::class)->enter(1, function (): Form {
        $form = Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active']);
        $form->fields()->create(['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1]);
        $form->fields()->create(['key' => 'consent', 'type' => 'checkbox', 'label' => ['vi' => 'Tôi đồng ý'], 'is_required' => true, 'sort_order' => 2]);

        return $form;
    });
}

function tpUser(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'admin', ['forms.view', 'forms.manage', 'entries.view']));

    return $user->fresh();
}

function tpEntry(int $site, string $type = 'page', string $status = 'published', bool $trashed = false, string $title = 'Cảm ơn'): string
{
    return app(Tenancy::class)->enter($site, function () use ($type, $status, $trashed, $title): string {
        $entry = Entry::query()->create(['type' => $type, 'status' => $status, 'published_at' => now()]);
        $slug = 'cam-on-'.strtolower(bin2hex(random_bytes(4)));
        $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => $status, 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/'.$slug, 'entry_id' => $entry->id]);
        if ($trashed) {
            $entry->delete();
        }

        return $entry->ulid;
    });
}

function tpStored(Form $form): mixed
{
    return app(Tenancy::class)->enter(1, fn () => $form->fresh()->settings['redirect_entry'] ?? null);
}

it('saves a published page of the website as the thank-you page', function (): void {
    $form = tpForm();
    $user = tpUser();
    $page = tpEntry(1);

    app(Tenancy::class)->enter(1, function () use ($user, $form, $page): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSee(trans('form_builder.after_page', [], 'en'))
            ->set('afterPage', true)->set('thanksPage', $page)
            ->assertSee('/cam-on')
            ->call('save')->assertSet('toastTone', 'success');
    });
    expect(tpStored($form))->toBe($page);
});

it('stores no page while the thank-you sentence is shown on the page', function (): void {
    $form = tpForm();
    $user = tpUser();

    app(Tenancy::class)->enter(1, function () use ($user, $form): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set('success', 'Cảm ơn bạn')->call('save')->assertSet('toastTone', 'success');
    });
    expect(tpStored($form))->toBeNull();
});

it('takes the page away again when the visitor is shown the sentence', function (): void {
    $form = tpForm();
    $user = tpUser();
    $page = tpEntry(1);
    app(Tenancy::class)->enter(1, fn () => $form->update(['settings' => ['redirect_entry' => $page]]));

    app(Tenancy::class)->enter(1, function () use ($user, $form, $page): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSet('afterPage', true)->assertSet('thanksPage', $page)
            ->set('afterPage', false)->call('save')->assertSet('toastTone', 'success');
    });
    expect(tpStored($form))->toBeNull();
});

it('refuses page mode with no page chosen', function (): void {
    $form = tpForm();
    $user = tpUser();

    app(Tenancy::class)->enter(1, function () use ($user, $form): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set('afterPage', true)->call('save')
            ->assertSee(trans('form_builder.thanks_page_error', [], 'en'));
    });
    expect(tpStored($form))->toBeNull();
});

it('refuses a page of another website, a post, a page in the trash and a draft', function (Closure $ulid): void {
    $form = tpForm();
    $user = tpUser();
    $page = $ulid();

    app(Tenancy::class)->enter(1, function () use ($user, $form, $page): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set('afterPage', true)->set('thanksPage', $page)->call('save')
            ->assertSee(trans('form_builder.thanks_page_only', [], 'en'));
    });
    expect(tpStored($form))->toBeNull();
})->with([
    'another site\'s page' => [fn (): string => tpEntry(2)],
    'a post' => [fn (): string => tpEntry(1, 'post')],
    'a page in the trash' => [fn (): string => tpEntry(1, trashed: true)],
    'a draft' => [fn (): string => tpEntry(1, status: 'draft')],
    'a ulid that names nothing' => [fn (): string => '01JZ0000000000000000000000'],
]);

it('warns when the saved page is no longer published or was deleted, and still saves other changes', function (string $state): void {
    $form = tpForm();
    $user = tpUser();
    $page = tpEntry(1, status: $state === 'off' ? 'draft' : 'published', trashed: $state === 'gone');
    app(Tenancy::class)->enter(1, fn () => $form->update(['settings' => ['redirect_entry' => $page]]));

    app(Tenancy::class)->enter(1, function () use ($user, $form, $state): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSee(trans($state === 'off' ? 'form_builder.thanks_page_off' : 'form_builder.thanks_page_gone', ['title' => 'Cảm ơn'], 'en'))
            ->assertSee(trans('form_builder.thanks_page_open', [], 'en'))
            ->set('success', 'Cảm ơn')->call('save')->assertSet('toastTone', 'success');
    });
    expect(tpStored($form))->toBe($page);
})->with(['off', 'gone']);

it('shows the fallback label and the redirect preview while page mode is on', function (): void {
    $form = tpForm();
    $user = tpUser();
    $page = tpEntry(1);
    app(Tenancy::class)->enter(1, fn () => $form->update(['settings' => ['redirect_entry' => $page]]));

    app(Tenancy::class)->enter(1, function () use ($user, $form): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSee(trans('form_builder.success_label_fallback', [], 'en'))
            ->set('showThanks', true)
            ->assertSee(trans('form_builder.preview_redirect', ['title' => 'Cảm ơn'], 'en'));
    });
});

it('lists only published pages of this website in the picker', function (): void {
    $form = tpForm();
    $user = tpUser();
    tpEntry(1, title: 'Trang đã đăng');
    tpEntry(1, status: 'draft', title: 'Trang nháp');
    tpEntry(1, 'post', title: 'Bài viết');
    tpEntry(2, title: 'Trang của site khác');

    app(Tenancy::class)->enter(1, function () use ($user, $form): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set('afterPage', true)
            ->assertSee('Trang đã đăng')->assertDontSee('Trang nháp')->assertDontSee('Bài viết')->assertDontSee('Trang của site khác');
    });
});

it('refuses a forged thank-you page value of the wrong shape', function (): void {
    $form = tpForm();
    $user = tpUser();

    app(Tenancy::class)->enter(1, function () use ($user, $form): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])->set('thanksPage', str_repeat('x', 100))->assertForbidden();
    });
});
