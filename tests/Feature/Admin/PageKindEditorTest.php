<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Support\Entries\EntryListFilter;
use App\Modules\Admin\Support\Entries\EntryListQuery;
use App\Modules\Admin\Support\Entries\PendingChangeDiff;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale as SiteLocaleRow;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;

/*
 * «Thuộc tính trang» › «Loại trang» in the page editor (board 07): what a page is (entries.page_kind,
 * none for a plain page), picked from the board's kinds, each naming the layout it gives; «Trang chủ»
 * only on the Home page. The kind is every language's: saved live or into the pending change, kept in
 * each version and put back by a restore, the page's template_override always following it (the
 * contents layout for a legal text, none otherwise). The Trang list's «Mẫu trang» reads it too.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function kindEdMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish'], string $role = 'kind-editor'): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role.'-'.count($permissions), $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** A draft page of site 1 with $kind (none: a plain page), its layout as the kind gives it. */
function kindEdPage(?PageKind $kind = null, string $slug = 'gioi-thieu-cong-ty', ?User $author = null): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $author?->id, 'meta' => [],
        'page_kind' => $kind, 'template_override' => PageKind::templateOf($kind)]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'T '.$slug, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);

    return $page->fresh() ?? $page;
}

/** A draft post of site 1 in the «Tin tức» section. */
function kindEdPost(): Entry
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id,
        'permission_prefix' => 'entries', 'sort_order' => 1]);
    $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
    $post->translations()->create(['locale' => 'vi', 'title' => 'Máy phay mới', 'slug' => 'may-phay-moi', 'status' => 'draft', 'body' => ['blocks' => []]]);
    $post->assignCategories([$category->id]);

    return $post->fresh() ?? $post;
}

it('shows «Loại trang» on a page with the board\'s kinds and layouts, «Trang chủ» left out, and nothing on a post', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = kindEdPage();
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('pageKind', 'standard')
            ->assertSeeHtml('data-kind-field')
            ->assertSee(__('entries.ed.kind_label'))->assertSee(__('entries.ed.kind_hint'))->assertSee(__('entries.ed.kind_tpl_note'))
            ->assertSee(__('entries.ed.more_sub_page'))->assertSee(__('entries.ed.more_sub_page_s'))
            // the board's rows in its order, each with the layout it gives
            ->assertSeeInOrder(['Trang thường', 'Mẫu: Mặc định', 'Giới thiệu', 'Mẫu: Trang giới thiệu', 'Dịch vụ', 'Mẫu: Chuyên mục dịch vụ',
                'Liên hệ', 'Mẫu: Liên hệ', 'Văn bản pháp lý', 'Mẫu: Văn bản có mục lục'])
            ->assertSeeHtml('data-kind="standard"')->assertSeeHtml('data-kind="legal"')
            // another page is not made the Home page from here
            ->assertDontSeeHtml('data-kind="home"')
            // the layout of the kind picked, read only; the contents hint only for a legal text
            ->assertSeeHtml('data-kind-tpl')
            ->assertDontSeeHtml('data-kind-toc');

        $legal = kindEdPage(PageKind::Legal, 'chinh-sach');
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $legal->ulid])
            ->assertSet('pageKind', 'legal')
            ->assertSeeHtml('data-kind-toc')
            ->assertSee(__('entries.ed.kind_toc'));

        Livewire::actingAs($user)->test(Editor::class, ['ulid' => kindEdPost()->ulid])
            ->assertSet('pageKind', '')
            ->assertDontSeeHtml('data-kind-field');
    });
});

it('reads a plain Home page as «Trang chủ» and offers it there only', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $home = kindEdPage(null, 'home');
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $home->ulid])
            ->assertSet('pageHome', true)
            ->assertSet('pageKind', 'home')
            ->assertSeeHtml('data-kind="home"')
            ->assertSeeInOrder(['Trang chủ', 'Mẫu: Trang chủ'])
            // leaving Home is «chọn trang khác làm trang chủ», not a kind pick
            ->assertDontSeeHtml('data-kind="standard"')->assertDontSeeHtml('data-kind="about"')->assertDontSeeHtml('data-kind="legal"');
    });
});

it('refuses any kind but «Trang chủ» on the Home page, a crafted request too, and saves nothing', function (string $value): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user, $value): void {
        $home = kindEdPage(null, 'home');
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $home->ulid])
            ->set('pageKind', $value)
            ->assertHasErrors(['pageKind'])
            ->assertSet('pageKind', 'home')
            ->call('save')
            ->assertHasNoErrors();
        expect($home->fresh()->page_kind)->toBeNull();
    });
})->with(['a plain page' => ['standard'], 'Giới thiệu' => ['about']]);

it('reads a page that is the Home page in another language only as «Trang chủ», for a member who may not delete it too', function (): void {
    $user = kindEdMember(['entries.view', 'entries.edit.any']);
    app(Tenancy::class)->enter(1, function () use ($user): void {
        SiteLocaleRow::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
        $page = kindEdPage(null, 'gioi-thieu-cong-ty');
        $page->translations()->create(['locale' => 'en', 'title' => 'Home', 'slug' => 'home', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('pageHome', false)
            ->assertSet('kindHome', true)
            ->assertSet('pageKind', 'home')
            ->assertSeeHtml('data-kind="home"')->assertDontSeeHtml('data-kind="standard"');
    });
});

it('saves each kind, a plain page as none, its layout following it', function (?PageKind $from, string $to, ?string $stored, ?string $template): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user, $from, $to, $stored, $template): void {
        $page = kindEdPage($from);
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->set('pageKind', $to)
            ->assertHasNoErrors()
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('pageKind', $to)
            ->assertSet('pageKindLoaded', $to);
        $row = Entry::query()->whereKey($page->id)->toBase()->first(['page_kind', 'template_override']);
        expect($row->page_kind)->toBe($stored)
            ->and($row->template_override)->toBe($template);
    });
})->with([
    'about' => [null, 'about', 'about', null],
    'service' => [null, 'service', 'service', null],
    'contact' => [null, 'contact', 'contact', null],
    'legal' => [null, 'legal', 'legal', 'page-toc'],
    'legal back to a plain page' => [PageKind::Legal, 'standard', null, null],
    'legal to about' => [PageKind::Legal, 'about', 'about', null],
]);

it('refuses a kind that does not exist, and «Trang chủ» on a page that is not the Home page, keeping the stored one', function (string $value): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user, $value): void {
        $page = kindEdPage(PageKind::About);
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->set('pageKind', $value)
            ->assertHasErrors(['pageKind'])
            ->assertSet('pageKind', 'about')
            ->call('save')
            ->assertHasNoErrors();
        expect($page->fresh()->page_kind)->toBe(PageKind::About);
    });
})->with(['an unknown value' => ['evil'], 'the Home page' => ['home']]);

it('gives a post no kind', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $post = kindEdPost();
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('pageKind', 'about')
            ->assertSet('pageKind', '')
            ->call('save')
            ->assertHasNoErrors();
        expect($post->fresh()->page_kind)->toBeNull();
    });
});

it('leaves the kind to the website\'s default language: another language\'s form keeps it and stores nothing', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        SiteLocaleRow::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
        $page = kindEdPage(PageKind::About);
        $page->translations()->create(['locale' => 'en', 'title' => 'About us', 'slug' => 'about-us', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->assertSeeHtml('data-kind-btn aria-haspopup="listbox"')
            ->set('pageKind', 'legal')
            ->assertSet('pageKind', 'about')
            ->assertDispatched('bs-toast')
            ->set('title', 'About our company')
            ->call('save')
            ->assertHasNoErrors();
        $stored = $page->fresh();
        expect($stored->page_kind)->toBe(PageKind::About)
            ->and($stored->translationFor('en')?->title)->toBe('About our company');
    });
});

it('asks the policy on «Loại trang» as it arrives', function (): void {
    $own = kindEdMember(['entries.view', 'entries.create', 'entries.edit.own'], 'kind-author');
    app(Tenancy::class)->enter(1, function () use ($own): void {
        $mine = kindEdPage(null, 'cua-toi', $own);
        $form = Livewire::actingAs($own)->test(Editor::class, ['ulid' => $mine->ulid]);
        $mine->update(['author_id' => null]);
        $form->set('pageKind', 'about')->assertForbidden();
        expect($mine->fresh()->page_kind)->toBeNull();
    });
});

it('sets the kind from a start on a new page: Giới thiệu, Dịch vụ, Liên hệ, and «Trang trống» a plain page', function (string $start, ?string $stored): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user, $start, $stored): void {
        Livewire::actingAs($user)->test(Editor::class)
            ->call('pickStartTemplate', $start)
            ->assertSet('pageKind', $stored ?? 'standard')
            ->set('title', 'Trang mới '.$start)
            ->call('save')
            ->assertHasNoErrors();
        $page = Entry::query()->whereKey(EntryTranslation::query()->where('title', 'Trang mới '.$start)->sole()->entry_id)->sole();
        expect($page->page_kind?->value)->toBe($stored);
    });
})->with([
    'about' => ['about', 'about'],
    'service' => ['service', 'service'],
    'contact' => ['contact', 'contact'],
    'blank' => ['blank', null],
]);

it('holds a new kind in the pending change of a member who may not publish, shows it as a change, and applies it with its layout', function (): void {
    $publisher = kindEdMember();
    $writer = kindEdMember(['entries.view', 'entries.edit.any'], 'kind-writer');
    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $page = kindEdPage(PageKind::About);
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $publisher);

        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid])
            ->set('pageKind', 'legal')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('bs-toast', text: __('entries.chg.t_saved'));
        $live = $page->fresh();
        $change = EntryDraft::query()->where('entry_id', $page->id)->firstOrFail();
        expect($live->page_kind)->toBe(PageKind::About)
            ->and($live->template_override)->toBeNull()
            ->and($change->content['shared']['page_kind'] ?? null)->toBe('legal')
            ->and($change->content['shared']['template_override'] ?? null)->toBe('page-toc');

        // the change says the kind changed
        $diff = app(PendingChangeDiff::class)->between($live, $change, $live->translations()->get()->keyBy('locale'), null, fn (array $ids): array => [], ['vi'], MediaRefs::rows([]));
        expect(collect($diff['rows'])->firstWhere('label', __('entries.rev.f_kind')))
            ->toMatchArray(['now' => 'Văn bản pháp lý', 'seen' => 'Giới thiệu']);

        // a text edit on top keeps the kind the change holds
        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('pageKind', 'legal')
            ->set('title', 'Điều khoản')
            ->call('save')
            ->assertHasNoErrors();
        expect(EntryDraft::query()->where('entry_id', $page->id)->firstOrFail()->content['shared']['page_kind'] ?? null)->toBe('legal');

        Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('pageKind', 'legal')
            ->call('askApplyChange')
            ->call('applyChange')
            ->assertHasNoErrors();
        $live = $page->fresh();
        expect($live->page_kind)->toBe(PageKind::Legal)
            ->and($live->template_override)->toBe('page-toc');
    });
});

it('writes no change when the kind is picked back to the live one', function (): void {
    $publisher = kindEdMember();
    $writer = kindEdMember(['entries.view', 'entries.edit.any'], 'kind-writer');
    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $page = kindEdPage(PageKind::About);
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $publisher);

        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid])
            ->set('pageKind', 'legal')
            ->set('pageKind', 'about')
            ->call('save')
            ->assertHasNoErrors();
        expect(EntryDraft::query()->where('entry_id', $page->id)->exists())->toBeFalse();
    });
});

it('keeps the kind in each version, shows it beside the form, and a restore puts it back with its layout', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = kindEdPage(PageKind::Legal, 'dieu-khoan');
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $user);
        $page = $page->fresh();
        app(RecordEntryRevision::class)->forLocale($page, $page->translationFor('vi'), RevisionKind::Edit, $user);
        $version = EntryRevision::query()->where('entry_id', $page->id)->orderByDesc('id')->firstOrFail();
        expect($version->snapshot)->toHaveKey('page_kind', 'legal')
            ->and($version->snapshot['template_override'])->toBe('page-toc')
            // a post's version holds no kind
            ->and(RecordEntryRevision::snapshot($post = kindEdPost(), $post->translationFor('vi')))->not->toHaveKey('page_kind');

        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->set('pageKind', 'about')
            ->call('save')
            ->assertHasNoErrors();
        expect($page->fresh()->template_override)->toBeNull();

        // the version beside the form: the kind is the row, not the layout
        $view = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('viewRevision', $version->ulid)
            ->get('revView');
        $labels = array_column($view['fields'], 'label');
        expect($labels)->toContain(__('entries.rev.f_kind'))
            ->and($labels)->not->toContain(__('entries.rev.f_tpl'))
            ->and(collect($view['fields'])->firstWhere('label', __('entries.rev.f_kind')))->toMatchArray(['value' => 'Văn bản pháp lý', 'now' => 'Giới thiệu', 'differs' => true]);

        app(RestoreEntryRevision::class)->handle($version->fresh(), $user);
        $restored = $page->fresh();
        expect($restored->page_kind)->toBe(PageKind::Legal)
            ->and($restored->template_override)->toBe('page-toc');
    });
});

it('keeps the kind on a restore of a version saved before pages had one, its layout following the kind', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = kindEdPage(PageKind::Legal, 'dieu-khoan');
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $user);
        $page = $page->fresh();
        app(RecordEntryRevision::class)->forLocale($page, $page->translationFor('vi'), RevisionKind::Edit, $user);
        $version = EntryRevision::query()->where('entry_id', $page->id)->orderByDesc('id')->firstOrFail();
        // the version as written before: no kind, and a layout its kind does not give
        $old = $version->snapshot;
        unset($old['page_kind']);
        $old['template_override'] = null;
        $old['title'] = 'Điều khoản cũ';
        EntryRevision::query()->whereKey($version->id)->toBase()->update(['snapshot' => json_encode($old)]);

        app(RestoreEntryRevision::class)->handle($version->fresh(), $user);
        $restored = $page->fresh();
        expect($restored->translationFor('vi')?->title)->toBe('Điều khoản cũ')
            ->and($restored->page_kind)->toBe(PageKind::Legal)
            ->and($restored->template_override)->toBe('page-toc');
    });
});

it('asks before writing over a kind another member saved meanwhile, naming «Loại trang»', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = kindEdPage();
        $form = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid]);
        $page->update(['page_kind' => PageKind::Legal, 'template_override' => 'page-toc']);

        $form->set('title', 'Chính sách mới')->call('save');
        $stale = $form->get('stale');
        expect($stale)->not->toBeNull()
            ->and(collect($stale['rows'])->firstWhere('label', __('entries.ed.kind_label')))->toMatchArray(['mine' => 'Trang thường', 'theirs' => 'Văn bản pháp lý'])
            ->and(array_column($stale['rows'], 'label'))->not->toContain(__('entries.rev.f_tpl'));
    });
});

it('leaves the kind as stored when a form opened before «Loại trang» existed is saved', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = kindEdPage();
        $form = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid]);
        // another member sets it meanwhile
        $page->update(['page_kind' => PageKind::Contact]);

        $snapshot = $form->snapshot;
        unset($snapshot['checksum'], $snapshot['data']['pageKind'], $snapshot['data']['pageKindLoaded'], $snapshot['data']['storedPrint'][0]['kind']);
        $snapshot['checksum'] = Checksum::generate($snapshot);
        $form->snapshot = $snapshot;

        $form->set('title', 'Liên hệ với chúng tôi')
            ->assertSet('pageKind', '')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('stale', null);
        $stored = $page->fresh();
        expect($stored->page_kind)->toBe(PageKind::Contact)
            ->and($stored->translationFor('vi')?->title)->toBe('Liên hệ với chúng tôi');
    });
});

it('puts back a kind kept on this device, never one the page may not take', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = kindEdPage();
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('restoreKept', ['pageKind' => 'service'])
            ->assertSet('pageKind', 'service')
            ->call('restoreKept', ['pageKind' => 'home'])
            ->assertSet('pageKind', 'service')
            ->call('restoreKept', ['pageKind' => 'evil'])
            ->assertSet('pageKind', 'service');
    });
});

it('purges the website\'s edge cache once a kind change commits', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = kindEdPage();
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $user);
    });
    $edge = edgeCacheRecorder();

    app(Tenancy::class)->enter(1, function () use ($user, $edge): void {
        $page = Entry::query()->where('type', 'page')->sole();
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->set('pageKind', 'legal')
            ->call('save')
            ->assertHasNoErrors();
        expect($page->fresh()->page_kind)->toBe(PageKind::Legal)
            ->and($edge->calls)->toBe([]); // still inside the transaction
    });

    expect($edge->calls)->toBe([['hosts', ['a.test']]]);
});

it('opens a page of any kind for the same number of queries', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $plain = kindEdPage(null, 'trang-a');
        $legal = kindEdPage(PageKind::Legal, 'trang-b');

        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $plain->ulid]); // warm the per-process caches
        $countPlain = countQueries(fn () => Livewire::actingAs($user)->test(Editor::class, ['ulid' => $plain->ulid]));
        $countLegal = countQueries(fn () => Livewire::actingAs($user)->test(Editor::class, ['ulid' => $legal->ulid]));

        expect($countLegal)->toBe($countPlain);
    });
});

it('names each page\'s «Mẫu trang» by its kind on the Trang list and filters by it, an older link read as the kinds it meant', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        kindEdPage(null, 'trang-thuong');
        kindEdPage(PageKind::Legal, 'dieu-khoan');
        kindEdPage(PageKind::About, 'gioi-thieu');

        $list = Livewire::actingAs($user)->test(Index::class)
            ->assertSee('Mẫu: Mặc định')->assertSee('Mẫu: Văn bản có mục lục')->assertSee('Mẫu: Trang giới thiệu');

        $list->set('templateF', ['legal']);
        expect(kindEdListed($list))->toBe(['T dieu-khoan']);
        $list->set('templateF', ['standard', 'about']);
        expect(kindEdListed($list))->toEqualCanonicalizing(['T trang-thuong', 'T gioi-thieu']);

        // a link from before: «Mặc định» and the contents layout
        $old = Livewire::actingAs($user)->withQueryParams(['tpl' => [EntryListFilter::TEMPLATE_NONE, 'page-toc', 'evil']])->test(Index::class)
            ->assertSet('templateF', ['standard', 'legal']);
        expect(kindEdListed($old))->toEqualCanonicalizing(['T trang-thuong', 'T dieu-khoan']);
    });
});

it('filters a long page list by kind in the database, a plain page stored as none', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $plain = kindEdPage(null, 'trang-thuong');
        $legal = kindEdPage(PageKind::Legal, 'dieu-khoan');
        $about = kindEdPage(PageKind::About, 'gioi-thieu');
        $filter = fn (array $kinds): EntryListFilter => new EntryListFilter('page', 'all', null, '', [], [], $kinds, [], ['vi'], 'vi', null, null);
        $ids = fn (array $kinds): array => (new EntryListQuery($filter($kinds), 1, static fn () => null))->filtered()->pluck('entries.id')->sort()->values()->all();

        expect($ids(['legal']))->toBe([$legal->id])
            ->and($ids(['standard']))->toBe([$plain->id])
            ->and($ids(['standard', 'about']))->toBe(collect([$plain->id, $about->id])->sort()->values()->all())
            ->and((new EntryListQuery($filter([]), 1, static fn () => null))->templateValues())->toEqualCanonicalizing(['standard', 'legal', 'about'])
            // the counts beside each «Mẫu trang» choice, by kind
            ->and((new EntryListQuery($filter([]), 1, static fn () => null))->facets(false)['template'])->toEqualCanonicalizing(['standard' => 1, 'legal' => 1, 'about' => 1]);
    });
});

it('opens a page band led text from ?builder=1 as its layout, with the builder\'s forms on the first draw', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Chính sách', 'slug' => 'chinh-sach', 'status' => 'draft', 'body' => ['blocks' => [
            ['type' => 'page_header', 'props' => ['title' => 'Chính sách', 'subtitle' => '', 'pattern' => 'on']],
            ['type' => 'richtext', 'props' => ['heading' => 'Mục 1', 'paragraphs' => ['Đoạn 1']]],
        ]]]);

        // opened plainly, it is text with its band
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('prose', true)->assertSet('builderOpen', false);

        $open = Livewire::withQueryParams(['builder' => '1'])->actingAs($user)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertViewHas('changes', 0)
            ->assertSet('builderOpen', true)
            ->assertSet('prose', false)
            ->assertSet('proseHead', null)
            ->assertSeeHtml('data-pb-forms="1"');
        $blocks = $open->get('blocks');
        expect($blocks[0]['type'] ?? null)->toBe('page_header');
    });
});

/** @return list<string> the titles of the list's rows */
function kindEdListed(mixed $component): array
{
    return collect($component->viewData('rows')->items())
        ->map(fn (array $row): string => (string) $row['entry']->translations->firstWhere('locale', 'vi')?->title)
        ->all();
}

it('stores no kind on the Home page when «Trang chủ» is picked again, and the list names it «Trang chủ»', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $home = kindEdPage(null, 'home');
        $other = kindEdPage(null, 'trang-khac');

        // a Home page that stores another kind (saved before the Home page was held to «Trang chủ») opens with it and can go back
        $home->forceFill(['page_kind' => PageKind::About])->save();
        $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $home->ulid])
            ->assertSet('pageKind', 'about')->assertHasNoErrors();
        $editor->set('pageKind', 'home')->call('save')->assertHasNoErrors()->assertSet('pageKind', 'home');
        expect($home->fresh()->page_kind)->toBeNull();

        // the list reads the Home page as «Trang chủ» (no stored kind), a plain page as «Mặc định»
        $list = Livewire::actingAs($user)->test(Index::class)->assertSee('Mẫu: Trang chủ')->assertSee('Mẫu: Mặc định');
        $list->set('templateF', ['home']);
        expect(kindEdListed($list))->toBe(['T home']);
        $list->set('templateF', ['standard']);
        expect(kindEdListed($list))->toBe(['T trang-khac']);

        // a Home page that still stores 'home' reads the same
        $home->forceFill(['page_kind' => PageKind::Home])->save();
        $list = Livewire::actingAs($user)->test(Index::class)->set('templateF', ['home']);
        expect(kindEdListed($list))->toBe(['T home']);

        // and the database path names the Home page the same way
        $filter = fn (array $kinds): EntryListFilter => new EntryListFilter('page', 'all', null, '', [], [], $kinds, [], ['vi'], 'vi', null, null);
        $home->forceFill(['page_kind' => null])->save();
        $query = fn (array $kinds): EntryListQuery => new EntryListQuery($filter($kinds), 1, static fn () => null);
        expect($query(['home'])->filtered()->pluck('entries.id')->all())->toBe([$home->id])
            ->and($query(['standard'])->filtered()->pluck('entries.id')->all())->toBe([$other->id])
            ->and($query([])->templateValues())->toEqualCanonicalizing(['home', 'standard'])
            ->and($query([])->facets(false)['template'])->toEqualCanonicalizing(['home' => 1, 'standard' => 1]);
    });
});

it('refuses «Trang thường» and «Trang pháp lý» on a Home page that stores another kind, and lets a non-Home page that stores «Trang chủ» leave it', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $home = kindEdPage(null, 'home');
        $home->forceFill(['page_kind' => PageKind::About])->save();
        $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $home->ulid]);
        foreach (['standard', 'legal'] as $kind) {
            $editor->set('pageKind', $kind)->assertHasErrors(['pageKind'])->assertSet('pageKind', 'about');
        }
        expect($home->fresh()->page_kind)->toBe(PageKind::About);

        // a page that stores «Trang chủ» without being the Home page is offered every other kind and may leave it
        $other = kindEdPage(null, 'trang-khac');
        $other->forceFill(['page_kind' => PageKind::Home])->save();
        $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $other->ulid]);
        expect(array_column($editor->viewData('pageKinds'), 'value'))->not->toContain('home');
        $editor->set('pageKind', 'about')->call('save')->assertHasNoErrors();
        expect($other->fresh()->page_kind)->toBe(PageKind::About);
    });
});

it('shows no «Loại trang» row in an approval when the Home page\'s kind is picked back to «Trang chủ»', function (): void {
    $publisher = kindEdMember();
    $writer = kindEdMember(['entries.view', 'entries.edit.any'], 'kind-writer');
    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $home = kindEdPage(null, 'home');
        app(PublishEntry::class)->handle($home->fresh(), 'vi', $publisher);

        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $home->ulid])
            ->set('pageKind', 'about')->set('pageKind', 'home')
            ->set('title', 'Trang chủ mới')
            ->call('save')->assertHasNoErrors();
        $live = $home->fresh();
        $change = EntryDraft::query()->where('entry_id', $home->id)->firstOrFail();
        $diff = app(PendingChangeDiff::class)->between($live, $change, $live->translations()->get()->keyBy('locale'), null, fn (array $ids): array => [], ['vi'], MediaRefs::rows([]));
        expect(collect($diff['rows'])->firstWhere('label', __('entries.rev.f_kind')))->toBeNull();

        // a change that holds the stored form of an older save reads the same
        $content = $change->content;
        $content['shared']['page_kind'] = 'home';
        $change->forceFill(['content' => $content])->save();
        $diff = app(PendingChangeDiff::class)->between($live, $change->fresh(), $live->translations()->get()->keyBy('locale'), null, fn (array $ids): array => [], ['vi'], MediaRefs::rows([]));
        expect(collect($diff['rows'])->firstWhere('label', __('entries.rev.f_kind')))->toBeNull();
    });
});

it('keeps a post list\'s «Mẫu trang» link filtering by template, not by kind', function (): void {
    $user = kindEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $first = kindEdPost();
        $wide = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => [], 'template_override' => 'hero']);
        $wide->assignCategories([Taxonomy::query()->where('vocabulary', 'post_cat')->firstOrFail()->id]);
        $wide->translations()->create(['locale' => 'vi', 'title' => 'Bài rộng', 'slug' => 'bai-rong', 'status' => 'draft', 'body' => ['blocks' => []]]);

        $list = Livewire::actingAs($user)->withQueryParams(['tpl' => ['hero']])->test(Index::class, ['section' => 'posts']);
        expect(kindEdListed($list))->toBe(['Bài rộng']);
        $list = Livewire::actingAs($user)->withQueryParams(['tpl' => [EntryListFilter::TEMPLATE_NONE]])->test(Index::class, ['section' => 'posts']);
        expect(kindEdListed($list))->toBe(['Máy phay mới']);
    });
});
