<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * W4 — Entries CRUD + block-list editor (Livewire). Every mutation authorizes through
 * EntryPolicy; the Page-JSON body is validated against the shared ComponentRegistry
 * allow-list (W5); Publish runs the Tầng-1 workflow (W6). All work is site-scoped by
 * BelongsToSite + RLS.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

it('creates a draft page and persists its Page-JSON translation (no route yet)', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', 'Giới thiệu')
            ->set('slug', 'gioi-thieu')
            ->call('addBlock', 'hero')
            ->set('blocks.0.props.heading', 'Về chúng tôi')
            ->call('save')
            ->assertHasNoErrors();

        $entry = Entry::query()->where('type', 'page')->first();
        expect($entry)->not->toBeNull()
            ->and($entry->status)->toBe('draft')
            ->and($entry->author_id)->toBe($editor->id);

        $translation = $entry->translationFor('vi');
        expect($translation->slug)->toBe('gioi-thieu')
            ->and($translation->body['blocks'][0]['type'])->toBe('hero')
            ->and($translation->body['blocks'][0]['props']['heading'])->toBe('Về chúng tôi')
            ->and(SiteRoute::query()->where('entry_id', $entry->id)->exists())->toBeFalse();
    });
});

it('refuses a title or slug over the limit with a plain-language message', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', str_repeat('ă', 201))
            ->set('slug', str_repeat('a', 201))
            ->call('save')
            ->assertHasErrors([
                'title' => __('entries.title_too_long', ['max' => 200]),
                'slug' => __('entries.slug_too_long', ['max' => 200]),
            ]);

        expect(Entry::query()->where('type', 'page')->count())->toBe(0);
    });
});

it('adds, reorders and removes blocks from the registry', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create']);

        $component = Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->call('addBlock', 'hero')
            ->call('addBlock', 'cta')
            ->call('addBlock', 'richtext');

        expect(array_column($component->get('blocks'), 'type'))->toBe(['hero', 'cta', 'richtext']);

        $component->call('moveUp', 2); // richtext up one
        expect(array_column($component->get('blocks'), 'type'))->toBe(['hero', 'richtext', 'cta']);

        $component->call('removeBlock', 0); // drop hero
        expect(array_column($component->get('blocks'), 'type'))->toBe(['richtext', 'cta']);
    });
});

it('refuses to add an unregistered block type', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->call('addBlock', 'evil_script')
            ->assertHasErrors('blocks')
            ->assertSet('blocks', []);
    });
});

it('rejects an unknown block on save and persists nothing (block lạ)', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', 'X')
            ->set('slug', 'x')
            ->set('blocks', [['type' => 'evil_script', 'props' => []]])
            ->call('save')
            ->assertHasErrors('blocks');

        expect(Entry::query()->where('type', 'page')->count())->toBe(0);
    });
});

it('publishes a page straight through for an editor (status + route + published_at)', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', 'Giới thiệu')
            ->set('slug', 'gioi-thieu')
            ->call('addBlock', 'hero')
            ->call('publish')
            ->assertHasNoErrors()
            ->assertSet('status', 'published');

        $entry = Entry::query()->where('type', 'page')->first();
        expect($entry->status)->toBe('published')
            ->and($entry->published_at)->not->toBeNull()
            ->and(SiteRoute::query()->where('path', '/gioi-thieu')->where('entry_id', $entry->id)->exists())->toBeTrue();
    });
});

it('parks an author submission as pending (no publish permission, no route)', function (): void {
    $tenancy = app(Tenancy::class);
    $author = User::factory()->create();

    $tenancy->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit']);

        Livewire::actingAs($author->fresh())
            ->test(Editor::class)
            ->set('title', 'Tin mới')
            ->set('slug', 'tin-moi')
            ->call('addBlock', 'richtext')
            ->call('publish')
            ->assertHasNoErrors()
            ->assertSet('status', 'pending');

        $entry = Entry::query()->where('type', 'page')->first();
        expect($entry->status)->toBe('pending')
            ->and($entry->published_at)->toBeNull()
            ->and(SiteRoute::query()->where('entry_id', $entry->id)->exists())->toBeFalse();
    });
});

it('lists only the current site pages', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(2, function (): void {
        $other = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => null]);
        $other->translations()->create(['locale' => 'vi', 'title' => 'B-only page', 'slug' => 'b', 'status' => 'draft', 'body' => ['blocks' => []]]);
    });

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view']);
        $mine = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $editor->id]);
        $mine->translations()->create(['locale' => 'vi', 'title' => 'A-only page', 'slug' => 'a', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($editor->fresh())
            ->test(Index::class)
            ->assertSee('A-only page')
            ->assertDontSee('B-only page');
    });
});

it('shows a member without entries.view the list\'s no-permission card instead of the pages', function (): void {
    $tenancy = app(Tenancy::class);
    $member = User::factory()->create();
    $tenancy->enter(1, fn () => grantRole($member, 'media-only', ['media.view']));

    $this->actingAs($member)->get('http://a.test/admin/content')->assertOk()
        ->assertSee('data-state="noperm"', false)->assertDontSee('data-te-page="noperm"', false);
});

it('forbids an author from editing another author\'s page (scope own)', function (): void {
    $tenancy = app(Tenancy::class);
    $author = User::factory()->create();
    $owner = User::factory()->create();

    $ulid = $tenancy->enter(1, function () use ($author, $owner): string {
        grantRole($author, 'author', ['entries.view', 'entries.edit.own']);
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Owned', 'slug' => 'owned', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $page->ulid;
    });

    $this->actingAs($author)->get("http://a.test/admin/content/{$ulid}/edit")->assertForbidden();
});

it('persists under the site default locale, not a hardcoded vi', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    // Flip site 1's default to 'en' via the source of truth (site_locales.is_default).
    // Clear the old default first so the partial-unique (one default/site) is never violated.
    $admin = DB::connection('pgsql_admin');
    $admin->table('site_locales')->where('site_id', 1)->update(['is_default' => false]);
    $admin->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'en', 'is_default' => true, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', 'About us')
            ->set('slug', 'about-us')
            ->call('addBlock', 'hero')
            ->call('save')
            ->assertHasNoErrors();

        $entry = Entry::query()->where('type', 'page')->first();
        expect($entry->translationFor('en'))->not->toBeNull()
            ->and($entry->translations()->where('locale', 'vi')->exists())->toBeFalse();
    });
});

it('rejects a slug already owned by another page with a friendly error (no 500)', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any', 'entries.publish']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', 'Liên hệ')->set('slug', 'lien-he')->call('addBlock', 'hero')
            ->call('publish')->assertHasNoErrors()->assertSet('status', 'published');

        // A second page claiming the same slug → friendly slug error, not a DB 500.
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', 'Liên hệ 2')->set('slug', 'lien-he')->call('addBlock', 'hero')
            ->call('publish')->assertHasErrors('slug');

        expect(SiteRoute::query()->where('path', '/lien-he')->count())->toBe(1);
    });
});

it('refuses the site search address for a page with a plain message that says what it is for', function (): void {
    $editor = User::factory()->create();
    app()->setLocale('vi');

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any', 'entries.publish']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', 'Tìm kiếm')->set('slug', 'tim-kiem')->call('addBlock', 'hero')
            ->call('publish')->assertHasErrors('slug')
            ->assertSee('Đường dẫn này dành cho phần có sẵn của website (tìm kiếm, thẻ hoặc tệp của hệ thống). Hãy đổi đường dẫn này (hoặc đường dẫn của trang cha, chuyên mục chứa nó), ví dụ thêm vài chữ vào cuối.');

        expect(SiteRoute::query()->where('path', '/tim-kiem')->exists())->toBeFalse();
    });
});

it('seeds list-typed props as empty arrays from the section schema (fixes paragraphs/items)', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create']);

        $component = Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->call('addBlock', 'richtext')
            ->call('addBlock', 'features');

        $blocks = $component->get('blocks');

        // richtext renders paragraphs[], never the old 'body' key (latent-bug fix).
        expect($blocks[0]['props'])->toHaveKey('paragraphs')
            ->and($blocks[0]['props']['paragraphs'])->toBe([])
            ->and($blocks[0]['props'])->not->toHaveKey('body')
            // features now seeds items[] (was missing → unauthorable).
            ->and($blocks[1]['props']['items'])->toBe([]);
    });
});

it('adds, reorders and removes items within a list prop (repeater)', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create']);

        $component = Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->call('addBlock', 'features')
            ->call('addItem', 0, 'items')
            ->call('addItem', 0, 'items');

        // each new item is built from the list's item schema {title, text}
        expect($component->get('blocks.0.props.items'))->toHaveCount(2)
            ->and($component->get('blocks.0.props.items.0'))->toHaveKeys(['title', 'text']);

        $component->set('blocks.0.props.items.0.title', 'A')
            ->set('blocks.0.props.items.1.title', 'B')
            ->call('moveItemUp', 0, 'items', 1);
        expect(array_column($component->get('blocks.0.props.items'), 'title'))->toBe(['B', 'A']);

        $component->call('removeItem', 0, 'items', 0);
        expect(array_column($component->get('blocks.0.props.items'), 'title'))->toBe(['A']);
    });
});

it('round-trips nested list props through save', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', 'Dịch vụ')
            ->set('slug', 'dich-vu')
            ->call('addBlock', 'features')
            ->call('addItem', 0, 'items')
            ->set('blocks.0.props.items.0.title', 'Bảo ôn')
            ->set('blocks.0.props.items.0.text', 'Cách nhiệt đường ống')
            ->call('save')
            ->assertHasNoErrors();

        $entry = Entry::query()->where('type', 'page')->first();
        $items = $entry->translationFor('vi')->body['blocks'][0]['props']['items'];
        expect($items[0]['title'])->toBe('Bảo ôn')
            ->and($items[0]['text'])->toBe('Cách nhiệt đường ống');
    });
});

it('stores the text of a new text block as one formatted text, cleaned', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('title', 'Giới thiệu')
            ->set('slug', 'gioi-thieu')
            ->call('addBlock', 'richtext')
            ->set('blocks.0.props.html', '<p>Đoạn văn <b>đầu tiên</b>.</p><script>alert(1)</script>')
            ->call('save')
            ->assertHasNoErrors();

        $entry = Entry::query()->where('type', 'page')->first();
        expect($entry->translationFor('vi')->body['blocks'][0]['props'])
            ->toMatchArray(['html' => '<p>Đoạn văn <strong>đầu tiên</strong>.</p>'])->not->toHaveKey('paragraphs');
    });
});

it('edits a specific locale translation when ?locale= is enabled', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any']);
        SiteLocale::query()->firstOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true]);
        SiteLocale::query()->firstOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true]);

        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $editor->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $entry->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'en'])
            ->assertSet('locale', 'en')
            ->assertSet('title', 'About')
            ->assertSet('slug', 'about');
    });
});

it('creates a new locale translation for a missing language (Thêm)', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any']);
        SiteLocale::query()->firstOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true]);
        SiteLocale::query()->firstOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true]);

        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $editor->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'en'])
            ->assertSet('locale', 'en')
            ->assertSet('title', '')
            ->set('title', 'About us')
            ->set('slug', 'about-us')
            ->call('save')
            ->assertHasNoErrors();

        expect($entry->translationFor('en')->title)->toBe('About us')
            ->and($entry->translations()->count())->toBe(2);
    });
});

it('falls back to the default locale when ?locale= is not enabled', function (): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any']);
        SiteLocale::query()->firstOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true]);

        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $editor->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'zz'])
            ->assertSet('locale', 'vi')
            ->assertSet('title', 'Giới thiệu');
    });
});

it('saves a scheduled page, or an old page still in the retired private, without touching its status or its translation state', function (string $status): void {
    $tenancy = app(Tenancy::class);
    $editor = User::factory()->create();

    $tenancy->enter(1, function () use ($editor, $status): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $entry = Entry::query()->create(['type' => 'page', 'status' => $status, 'author_id' => $editor->id, 'published_at' => now()->addDay()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Sắp ra mắt', 'slug' => 'sap-ra-mat', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->set('title', 'Sắp ra mắt (sửa)')
            ->call('save')
            ->assertHasNoErrors();

        $entry->refresh();
        $translation = $entry->translationFor('vi');
        expect($entry->status)->toBe($status)
            ->and($translation->title)->toBe('Sắp ra mắt (sửa)')
            ->and($translation->status)->toBe('draft');
    });
})->with(['scheduled', 'private']);

/** A new page written in Vietnamese (the website's default) and English, both drafts; English open to visitors or not. */
function twoVersionEditorPage(bool $englishOpen = true): Entry
{
    SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => $englishOpen]);
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft']);
    foreach (['vi' => 'gioi-thieu', 'en' => 'about'] as $locale => $slug) {
        $page->translations()->create(['locale' => $locale, 'title' => $slug, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
    }

    return $page;
}

it('says both versions went up when «Đăng» on another language took the default one along', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = twoVersionEditorPage();

        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('publish')
            ->assertDispatched('bs-toast', text: __('entries.ed.toast_published_with', [
                'unit' => __('entries.noun_page'),
                'lang' => __('entries.lang_inline', ['name' => __('entries.lang_short_en')]),
                'main' => __('entries.lang_inline', ['name' => __('entries.lang_short_vi')]),
            ]));
    });
});

it('reads «Chưa đăng» with «Đăng» on an unpublished version of a live entry, and says when visitors still see nothing', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = twoVersionEditorPage(englishOpen: false);
        $page->update(['status' => 'published', 'published_at' => now()->subDay()]);

        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->assertViewHas('pill', ['status' => 'draft', 'label' => __('entries.status_not_public')])
            ->assertSee(__('entries.ed.vis_version_off'))->assertDontSee(__('entries.ed.vis_published'))
            ->assertViewHas('actions', fn (array $actions): bool => $actions['primary'] === __('entries.publish') && $actions['primaryAction'] === 'publish')
            ->call('publish')
            ->assertDispatched('bs-toast', text: __('entries.ed.toast_published_unseen', [
                'lang' => __('entries.lang_inline', ['name' => __('entries.lang_short_en')]),
                'main' => __('entries.lang_inline', ['name' => __('entries.lang_short_vi')]),
            ]))
            ->assertViewHas('pill', ['status' => 'draft', 'label' => __('entries.ed.pill_lang_closed')])
            ->assertSee(__('entries.ed.vis_lang_closed'))->assertDontSee(__('entries.ed.vis_published'));
    });
});

it('tells in the restore question whether visitors read the restored text at once', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = twoVersionEditorPage(englishOpen: false);
        $page->update(['status' => 'published', 'published_at' => now()->subDay()]);
        $page->translations()->where('locale', 'vi')->update(['status' => 'published']);
        $ask = function (string $locale) use ($editor, $page): array {
            app(RecordEntryRevision::class)->forLocale($page, $page->translations()->where('locale', $locale)->firstOrFail(), RevisionKind::Edit, null);
            $version = EntryRevision::query()->where('entry_id', $page->id)->where('locale', $locale)->firstOrFail();

            return Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid, 'locale' => $locale])
                ->call('loadRevisions')->call('askRestore', $version->ulid)->get('revAsk');
        };

        expect($ask('vi')['live'])->toBeTrue()
            ->and([$ask('en')['live'], $ask('en')['statusLine']])->toBe([false, __('entries.rev.ask_status', ['status' => __('entries.status_not_public')])]);

        $page->translations()->where('locale', 'en')->update(['status' => 'published']);
        expect([$ask('en')['live'], $ask('en')['statusLine']])->toBe([false, __('entries.rev.ask_status', ['status' => __('entries.ed.pill_lang_closed')])]);

        // and the line after the restore
        foreach (['vi' => 'entries.rev.done_live', 'en' => 'entries.rev.done_kept'] as $locale => $done) {
            $version = EntryRevision::query()->where('entry_id', $page->id)->where('locale', $locale)->firstOrFail();
            $page->translations()->where('locale', $locale)->update(['title' => 'Đổi']);
            Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid, 'locale' => $locale])
                ->call('loadRevisions')->call('askRestore', $version->ulid)->call('restoreRevision')
                ->assertDispatched('bs-toast', fn (string $event, array $params): bool => str_starts_with($params['text'], Str::before(__($done), ':at'))
                    && str_ends_with($params['text'], Str::after(__($done), ':at')));
        }
    });
});

it('reads «Chưa đăng» on a one-language website whose live entry has no published version, until it is published', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()->subDay()]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('langBar', [])
            ->assertViewHas('pill', ['status' => 'draft', 'label' => __('entries.status_not_public')])
            ->assertSee(__('entries.ed.vis_version_off'))->assertDontSee(__('entries.ed.vis_published'))
            ->call('publish')
            ->assertViewHas('pill', ['status' => 'published', 'label' => __('entries.ed.pill_published')])
            ->assertSee(__('entries.ed.vis_published'));
        expect($page->translations()->firstOrFail()->status)->toBe('published');
    });
});

it('says what visitors have when the open language is closed to them', function (): void {
    $editor = User::factory()->create();
    $in = fn (string $code): string => __('entries.lang_inline', ['name' => __('entries.lang_short_'.$code)]);

    app(Tenancy::class)->enter(1, function () use ($editor, $in): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = twoVersionEditorPage(englishOpen: false);
        $open = fn () => Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en']);

        // the first time: the default version went up with it, the open one is not there for visitors
        $open()->call('publish')
            ->assertDispatched('bs-toast', text: __('entries.ed.toast_published_main', ['unit' => __('entries.noun_page'), 'lang' => $in('en'), 'main' => $in('vi')]))
            ->assertViewHas('pill', ['status' => 'draft', 'label' => __('entries.ed.pill_lang_closed')]);
        // and again on a live page
        $open()->call('publish')->assertDispatched('bs-toast', text: __('entries.ed.toast_lang_closed', ['lang' => $in('en')]));
        // taken off and put back up from here: the default version is there for visitors again
        app(TransitionEntryStatus::class)->handle($page->fresh(), EntryStatus::Draft, $editor->fresh());
        $open()->call('publish')
            ->assertDispatched('bs-toast', text: __('entries.ed.toast_published_main', ['unit' => __('entries.noun_page'), 'lang' => $in('en'), 'main' => $in('vi')]));
        // the version visitors read says so
        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->assertViewHas('pill', fn (array $pill): bool => $pill['status'] === 'published');
    });
});

it('names the default version and its address when that one is taken, not the open version\'s link field', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = twoVersionEditorPage();
        $other = Entry::query()->create(['type' => 'page', 'status' => 'published']);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/gioi-thieu', 'entry_id' => $other->id]);

        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('publish')
            ->assertHasNoErrors('slug')
            ->assertHasErrors('workflow')
            ->assertSee(__('entries.version_path_taken', ['lang' => __('entries.lang_inline', ['name' => __('entries.lang_short_vi')]), 'path' => '/gioi-thieu']));
        expect($page->fresh()->status)->toBe('draft');

        // an address the website keeps for a page of its own is said as that
        $page->translations()->where('locale', 'vi')->update(['slug' => trim(PathBuilder::SEARCH_PATH, '/')]);
        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('publish')
            ->assertSee(__('entries.version_path_reserved', ['lang' => __('entries.lang_inline', ['name' => __('entries.lang_short_vi')]), 'path' => PathBuilder::SEARCH_PATH]));
    });
});
