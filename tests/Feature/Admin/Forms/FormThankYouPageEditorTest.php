<?php

use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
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
            ->{$state === 'off' ? 'assertSee' : 'assertDontSee'}(trans('form_builder.thanks_page_open', [], 'en'))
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

it('lets a stale saved page stay but refuses any other page that is not published', function (Closure $other): void {
    $form = tpForm();
    $user = tpUser();
    $stale = tpEntry(1, status: 'draft');
    $page = $other();
    app(Tenancy::class)->enter(1, fn () => $form->update(['settings' => ['redirect_entry' => $stale]]));

    app(Tenancy::class)->enter(1, function () use ($user, $form, $page): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set('thanksPage', $page)->call('save')
            ->assertSee(trans('form_builder.thanks_page_only', [], 'en'));
    });
    expect(tpStored($form))->toBe($stale);
})->with([
    'another draft' => [fn (): string => tpEntry(1, status: 'draft')],
    'another site\'s page' => [fn (): string => tpEntry(2)],
]);

it('keeps the thank-you choice locked in another language', function (): void {
    $form = tpForm();
    $user = tpUser();
    $page = tpEntry(1);
    $saved = tpEntry(1);
    app(Tenancy::class)->enter(1, function () use ($form, $saved): void {
        $form->update(['settings' => ['redirect_entry' => $saved]]);
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
    });

    app(Tenancy::class)->enter(1, function () use ($user, $form, $page): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid, 'locale' => 'en'])
            ->set('thanksPage', $page)->assertForbidden();
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid, 'locale' => 'en'])
            ->set('afterPage', false)->assertForbidden();
    });
});

it('still shows the saved page in the picker when it is past the first 200', function (): void {
    $form = tpForm();
    $user = tpUser();
    $saved = tpEntry(1, title: 'Trang cảm ơn đã lưu');
    app(Tenancy::class)->enter(1, function () use ($form, $saved): void {
        $form->update(['settings' => ['redirect_entry' => $saved]]);
        $old = now()->subYear();
        Entry::query()->where('ulid', $saved)->toBase()->update(['updated_at' => $old]);
        $rows = [];
        for ($i = 0; $i < FormEditor::THANKS_PICKER_MAX; $i++) {
            $rows[] = ['site_id' => 1, 'ulid' => (string) Str::ulid(), 'type' => 'page', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::connection('pgsql_admin')->table('entries')->insert($rows);
    });

    app(Tenancy::class)->enter(1, function () use ($user, $form): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSeeHtml('data-thanks-chosen')
            ->assertSee(['Trang cảm ơn đã lưu', 'Selected · /cam-on-'])
            ->assertDontSee(trans('form_builder.thanks_page_gone_option', [], 'en'));
    });
});

it('labels each option with the title and the address in the main language', function (): void {
    $form = tpForm();
    $user = tpUser();
    $page = tpEntry(1, title: 'Cảm ơn');
    $slug = app(Tenancy::class)->enter(1, fn () => SiteRoute::query()->whereHas('entry', fn ($q) => $q->where('ulid', $page))->value('path'));

    app(Tenancy::class)->enter(1, function () use ($user, $form, $slug): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->set('afterPage', true)->assertSee('Cảm ơn — '.$slug);
    });
});

it('ties the error and the hint to the picker only when they show', function (): void {
    $form = tpForm();
    $user = tpUser();
    $page = tpEntry(1);

    app(Tenancy::class)->enter(1, function () use ($user, $form, $page): void {
        $editor = Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])->set('afterPage', true);
        expect($editor->html())->not->toContain('aria-describedby=" "')->not->toMatch('/id="bm-thp"[^>]*aria-describedby/');
        $editor->call('touchThanksPage')
            ->assertSee(trans('form_builder.thanks_page_error', [], 'en'))
            ->assertSeeHtml('aria-describedby="bm-thp-e"');
        $editor->set('thanksPage', $page)->assertSeeHtml('aria-describedby="bm-thp-h"')->assertSeeHtml('id="bm-thp-h"');
    });
});

it('puts a saved page that is no longer published first, right after the prompt', function (): void {
    $form = tpForm();
    $user = tpUser();
    $stale = tpEntry(1, status: 'draft', title: 'Trang cũ');
    tpEntry(1, title: 'Trang mới');
    app(Tenancy::class)->enter(1, fn () => $form->update(['settings' => ['redirect_entry' => $stale]]));

    app(Tenancy::class)->enter(1, function () use ($user, $form): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])
            ->assertSeeInOrder([
                trans('form_builder.thanks_page_choose', [], 'en'),
                trans('form_builder.thanks_page_off_option', ['title' => 'Trang cũ'], 'en'),
                'Trang mới — /cam-on-',
            ]);
    });
});

it('names each page in the main language while another language is open', function (): void {
    $form = tpForm();
    $user = tpUser();
    $page = tpEntry(1, title: 'Trang cảm ơn');
    app(Tenancy::class)->enter(1, function () use ($form, $page): void {
        $form->update(['settings' => ['redirect_entry' => $page]]);
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        Entry::query()->where('ulid', $page)->firstOrFail()->translations()->create(['locale' => 'en', 'title' => 'Thank you', 'slug' => 'thank-you-'.strtolower(bin2hex(random_bytes(4))), 'status' => 'published', 'body' => ['blocks' => []]]);
    });

    app(Tenancy::class)->enter(1, function () use ($user, $form): void {
        Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid, 'locale' => 'en'])
            ->assertSee('Trang cảm ơn — /cam-on-')
            ->assertDontSee('Thank you — ');
    });
});

/** $n published pages of site 1, older than any made by tpEntry after this call's $age days. */
function tpFill(int $n, int $age = 100): void
{
    app(Tenancy::class)->enter(1, function () use ($n, $age): void {
        $at = now()->subDays($age);
        DB::connection('pgsql_admin')->table('entries')->insert(array_map(
            fn (): array => ['site_id' => 1, 'ulid' => (string) Str::ulid(), 'type' => 'page', 'status' => 'published', 'created_at' => $at, 'updated_at' => $at],
            range(1, $n),
        ));
    });
}

/** The editor on a new page-mode choice, run inside site 1. */
function tpEditor(Form $form, User $user, Closure $then): void
{
    app(Tenancy::class)->enter(1, fn () => $then(Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid])->set('afterPage', true)));
}

/** @return list<string> the titles the picker's list shows, in order */
function tpListed(Testable $editor): array
{
    return array_column($editor->viewData('thanks')['search']['rows'] ?? [], 'title');
}

it('keeps the select for 200 published pages and searches from 201', function (): void {
    $form = tpForm();
    $user = tpUser();
    tpFill(FormEditor::THANKS_PICKER_MAX - 1);
    tpEntry(1);

    tpEditor($form, $user, function (Testable $editor): void {
        $editor->assertSeeHtml('<select id="bm-thp"')->assertDontSeeHtml('wire:model.live.debounce.300ms="thanksSearch"');
        expect($editor->viewData('thanks')['options'])->toHaveCount(FormEditor::THANKS_PICKER_MAX);
    });
    tpFill(1);
    tpEditor($form, $user, function (Testable $editor): void {
        $editor->assertDontSeeHtml('<select id="bm-thp"')->assertSeeHtml('wire:model.live.debounce.300ms="thanksSearch"')
            ->assertSeeHtml('role="status"')
            ->assertSee(trans('form_builder.thanks_page_many', ['max' => 200, 'n' => 8], 'en'));
        expect(tpListed($editor))->toHaveCount(FormEditor::THANKS_RECENT);
    });
});

it('finds a page by name without accents, in any language, or by the start of its address', function (): void {
    $form = tpForm();
    $user = tpUser();
    tpFill(200);
    $page = tpEntry(1, title: 'Đặt hàng thành công');
    app(Tenancy::class)->enter(1, function () use ($page): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        Entry::query()->where('ulid', $page)->firstOrFail()->translations()->create(['locale' => 'en', 'title' => 'Order received', 'slug' => 'order-received', 'status' => 'published', 'body' => ['blocks' => []]]);
    });
    tpEntry(1, title: 'Liên hệ');
    tpEntry(1, status: 'draft', title: 'Đặt hàng nháp');
    tpEntry(1, 'post', title: 'Đặt hàng bài viết');
    tpEntry(2, title: 'Đặt hàng site khác');

    tpEditor($form, $user, function (Testable $editor): void {
        foreach (['dat hang', 'DAT THANH', 'received ord', '/order-rec', 'https://example.test/en/order-received/'] as $typed) {
            $editor->set('thanksSearch', $typed);
            expect(tpListed($editor))->toBe(['Đặt hàng thành công'], $typed);
        }
        $editor->set('thanksSearch', 'dat hang')->assertSee(trans_choice('form_builder.thanks_page_found', 1, ['n' => 1], 'en'));
    });
});

it('says so when nothing matches', function (): void {
    $form = tpForm();
    $user = tpUser();
    tpFill(201);

    tpEditor($form, $user, function (Testable $editor): void {
        $editor->set('thanksSearch', 'bao hanh 2019')
            ->assertSee(trans('form_builder.thanks_page_found_none', [], 'en'))
            ->assertSee(trans('form_builder.thanks_page_none', ['q' => 'bao hanh 2019'], 'en'))
            ->assertDontSeeHtml('id="bm-thp-l"');
    });
});

it('lists the newest 20 matches and says there are more', function (): void {
    $form = tpForm();
    $user = tpUser();
    tpFill(200);
    foreach (range(1, 21) as $n) {
        tpEntry(1, title: "Cảm ơn {$n}");
        $this->travel(1)->minutes();
    }

    tpEditor($form, $user, function (Testable $editor): void {
        $editor->set('thanksSearch', 'cam on')->assertSee(trans('form_builder.thanks_page_found_more', ['n' => 20], 'en'));
        expect(tpListed($editor))->toHaveCount(20)->not->toContain('Cảm ơn 1')
            ->and(tpListed($editor)[0])->toBe('Cảm ơn 21');
    });
});

it('picks a page found and saves it, and keeps it shown outside the next search', function (): void {
    $form = tpForm();
    $user = tpUser();
    tpFill(201);
    $page = tpEntry(1, title: 'Cảm ơn quý khách');

    tpEditor($form, $user, function (Testable $editor) use ($page): void {
        $editor->set('thanksSearch', 'quy khach')
            ->assertSeeHtml('aria-pressed="false"')
            ->assertSeeHtml('$set(\'thanksPage\', \''.$page.'\')')
            ->set('thanksPage', $page)
            ->assertSeeHtml('aria-pressed="true"')
            ->set('thanksSearch', 'khong co trang nay')
            ->assertSee(['Cảm ơn quý khách', 'Selected · /cam-on-'])
            ->call('save')->assertSet('toastTone', 'success');
    });
    expect(tpStored($form))->toBe($page);
});

it('keeps a chosen page that is no longer published shown above the search', function (): void {
    $form = tpForm();
    $user = tpUser();
    tpFill(201);
    $stale = tpEntry(1, status: 'draft', title: 'Trang cũ');
    app(Tenancy::class)->enter(1, fn () => $form->update(['settings' => ['redirect_entry' => $stale]]));

    tpEditor($form, $user, fn (Testable $editor) => $editor->set('thanksSearch', 'khong co')
        ->assertSeeHtml('data-thanks-chosen')
        ->assertSee(trans('form_builder.thanks_page_off_option', ['title' => 'Trang cũ'], 'en')));
});

it('refuses another website\'s page picked from the search', function (): void {
    $form = tpForm();
    $user = tpUser();
    tpFill(201);
    $other = tpEntry(2);

    tpEditor($form, $user, function (Testable $editor) use ($other): void {
        $editor->set('thanksSearch', 'cam on');
        expect(tpListed($editor))->toBe([]);
        $editor->set('thanksPage', $other)->call('save')->assertSee(trans('form_builder.thanks_page_only', [], 'en'));
    });
    expect(tpStored($form))->toBeNull();
});

it('asks the same queries for one page found as for twenty', function (): void {
    $form = tpForm();
    $user = tpUser();
    tpFill(201);
    tpEntry(1, title: 'Riêng một');
    foreach (range(1, 20) as $n) {
        tpEntry(1, title: "Nhiều trang {$n}");
    }

    tpEditor($form, $user, function (Testable $editor): void {
        $count = function (string $typed) use ($editor): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $editor->set('thanksSearch', $typed);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count('rieng');
        $one = $count('rieng mot');
        expect($count('nhieu trang'))->toBe($one)->and(tpListed($editor))->toHaveCount(20);
    });
});

it('refuses a search text longer than the box takes', function (): void {
    $form = tpForm();
    $user = tpUser();

    tpEditor($form, $user, fn (Testable $editor) => $editor->set('thanksSearch', str_repeat('a', 101))->assertForbidden());
});

it('locks the search in another language', function (): void {
    $form = tpForm();
    $user = tpUser();
    app(Tenancy::class)->enter(1, fn () => SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(FormEditor::class, ['ulid' => $form->ulid, 'locale' => 'en'])
        ->set('thanksSearch', 'cam')->assertForbidden());
});

it('reads and shows no page to a member who may not change forms', function (): void {
    $form = tpForm();
    tpFill(201);
    tpEntry(1, title: 'Cảm ơn kín');
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'viewer', ['forms.view']));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user->fresh())->test(FormEditor::class, ['ulid' => $form->ulid])
        ->set('afterPage', true)->set('thanksSearch', 'cam on')
        ->assertDontSee('Cảm ơn kín')->assertDontSeeHtml('id="bm-thp"'));
});
