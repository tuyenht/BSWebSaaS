<?php

use App\Modules\Admin\Livewire\Entries\Editor as EntryEditor;
use App\Modules\Cms\Actions\CreateEntryDraft;
use App\Modules\Cms\Data\EntryDraftData;
use App\Modules\Cms\Exceptions\EntryCapReachedException;
use App\Modules\Cms\Exceptions\EntryDraftTeamMismatchException;
use App\Modules\Cms\Exceptions\PageMoveRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Fixtures\StorefrontCards;

/*
 * One page or post written as a draft by a content action (an import, a tool), through the editor's
 * own checks: the same rights (create, then the member's category limits), the plan's cap under its
 * lock, the same cleaning of every field and of the body, a link made free the editor's way, the
 * status always a draft by the acting member, and nothing moved along an approval workflow. A draft
 * made this way reads the same as one made by «Lưu nháp» in the editor.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test), Vietnamese default
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    app()->setLocale('vi');
});

/** A member of website $site with $permissions. */
function cedMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'ced-writer-'.$site, $permissions));

    return $user->fresh() ?? $user;
}

/** A post category on website $site. */
function cedCategory(string $name, string $slug, int $site = 1): Taxonomy
{
    return app(Tenancy::class)->enter($site, function () use ($name, $slug): Taxonomy {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => $slug]);

        return $category;
    });
}

/** The `posts` section of website 1 over $category. */
function cedSection(Taxonomy $category): void
{
    app(Tenancy::class)->enter(1, fn () => ContentSection::query()->create([
        'key' => 'posts', 'label' => 'Tin', 'entry_type' => 'post', 'taxonomy_id' => $category->id,
        'permission_prefix' => 'entries', 'sort_order' => 1,
    ]));
}

function cedLimit(User $user, Taxonomy ...$categories): void
{
    app(Tenancy::class)->enter(1, function () use ($user, $categories): void {
        foreach ($categories as $category) {
            MemberCategoryScope::query()->create(['user_id' => $user->id, 'taxonomy_id' => $category->id]);
        }
        app(CategoryScopes::class)->forget();
    });
}

function cedCreate(EntryDraftData $data, User $actor, int $site = 1): Entry
{
    return app(Tenancy::class)->enter($site, fn (): Entry => app(CreateEntryDraft::class)->handle($data, $actor));
}

/** What the action refused with: the exception's class and message (validation: the fields named). */
function cedRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (ValidationException $e) {
        return 'validation:'.implode(',', array_keys($e->errors()));
    } catch (Throwable $e) {
        return $e::class.':'.$e->getMessage();
    }

    return null;
}

/**
 * The fields a refusal named, each with its sentences; null when nothing was refused.
 *
 * @return array<string, array<int, string>>|null
 */
function cedErrors(Closure $run): ?array
{
    try {
        $run();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return null;
}

/** A page of website 1 under $parent, its link $slug. */
function cedPage(string $slug, ?Entry $parent = null, string $type = 'page'): Entry
{
    return app(Tenancy::class)->enter(1, function () use ($slug, $parent, $type): Entry {
        $page = Entry::query()->create(['type' => $type, 'status' => 'published', 'meta' => [], 'parent_id' => $parent?->id]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'T '.$slug, 'slug' => $slug, 'status' => 'published', 'body' => ['blocks' => []]]);

        return $page;
    });
}

/** A picture in website $site's library. */
function cedPicture(string $slug, int $site = 1): Media
{
    return app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media($slug));
}

/** The address the editor shows a library picture at. */
function cedAddress(Media $media): string
{
    return app(EntryProseBody::class)->editorUrl($media->storage_key);
}

/** A draft saved with the editor's «Lưu nháp» on website 1, the form filled from $data; its ulid. */
function cedEditorSave(EntryDraftData $data, User $actor): string
{
    return app(Tenancy::class)->enter(1, function () use ($data, $actor): string {
        $form = Livewire::actingAs($actor)->test(EntryEditor::class, $data->type === 'post' ? ['section' => 'posts'] : []);
        $form->set('title', $data->title)->set('slug', $data->slug)->set('bodyHtml', $data->bodyHtml)
            ->set('excerpt', $data->excerpt)->set('seoDescription', $data->seoDescription);
        if ($data->type === 'post') {
            $form->set('categoryId', Taxonomy::query()->where('ulid', $data->categoryUlid)->value('id'));
        }
        if ($data->parentUlid !== null) {
            $form->set('parentUlid', $data->parentUlid);
        }

        return (string) $form->call('save')->assertHasNoErrors()->get('ulid');
    });
}

/**
 * Everything a new draft stores that the two roads must agree on (ids, keys and times left out): the
 * entry's columns, its translation, its categories, its revisions, its block image rows, its audit rows,
 * its addresses and where its workflow says it stands.
 *
 * @return array<string, mixed>
 */
function cedRow(string $ulid): array
{
    return app(Tenancy::class)->enter(1, function () use ($ulid): array {
        $entry = Entry::query()->where('ulid', $ulid)->firstOrFail();
        $translation = EntryTranslation::query()->where('entry_id', $entry->id)->sole();
        $workflow = app(EntryWorkflowResolver::class)->forEntry($entry);

        return [
            'site_id' => $entry->site_id,
            'type' => $entry->type,
            'status' => $entry->status,
            'author_id' => $entry->author_id,
            'parent_id' => $entry->parent_id,
            'workflow_state' => $entry->workflow_state,
            'workflow_stage' => $workflow !== null ? app(EntryWorkflowResolver::class)->originFor($workflow, $entry) : null,
            'template_override' => $entry->template_override,
            'page_kind' => $entry->page_kind,
            'cover_media_id' => $entry->cover_media_id,
            'meta' => $entry->meta,
            'published_at' => $entry->published_at,
            'deleted_at' => $entry->deleted_at,
            'locale' => $translation->locale,
            'title' => $translation->title,
            'body' => $translation->body,
            'excerpt' => $translation->excerpt,
            'seo_title' => $translation->seo_title,
            'seo_description' => $translation->seo_description,
            'og_image_id' => $translation->og_image_id,
            'cover_alt' => $translation->cover_alt,
            'focus_keyword' => $translation->focus_keyword,
            'translation_status' => $translation->status,
            'categories' => DB::table('entry_taxonomies')->where('entry_id', $entry->id)->orderBy('position')->get(['taxonomy_id', 'position'])->map(fn ($r): array => (array) $r)->all(),
            'revisions' => EntryRevision::query()->where('entry_id', $entry->id)->count(),
            'mediables' => Mediable::query()->where('mediable_type', 'entry')->where('mediable_id', $entry->id)->count(),
            'routes' => SiteRoute::query()->where('entry_id', $entry->id)->count(),
            'audit' => DB::connection('pgsql_admin')->table('audit_logs')->where('auditable_id', $entry->id)
                ->where('auditable_type', 'like', '%ntry%')->orderBy('id')->pluck('action')->all(),
        ];
    });
}

describe('parity with the editor', function (): void {
    it('writes a page draft the editor would write, the link made free the same way', function (): void {
        $writer = cedMember();
        $data = new EntryDraftData(
            type: 'page', locale: 'vi', title: 'Giới thiệu công ty',
            bodyHtml: '<p>Chào <strong>bạn</strong></p>', excerpt: "Tóm tắt\r\nngắn", seoDescription: "Mô tả\tcho Google",
        );

        $byEditor = cedEditorSave($data, $writer);
        $byAction = cedCreate($data, $writer);

        $editorRow = cedRow($byEditor);
        $actionRow = cedRow($byAction->ulid);
        expect($actionRow)->toBe($editorRow)
            ->and($actionRow['status'])->toBe('draft')
            ->and($actionRow['author_id'])->toBe($writer->id)
            ->and($actionRow['routes'])->toBe(0)
            // a second page of the same title: the editor's next free link, at the end of the top-level pages
            ->and(app(Tenancy::class)->enter(1, fn (): array => [
                EntryTranslation::query()->where('entry_id', $byAction->id)->value('slug'),
                Entry::query()->where('ulid', $byEditor)->value('position') + 1 === $byAction->position,
            ]))->toBe(['gioi-thieu-cong-ty-2', true]);
    });

    it('writes a post draft the editor would write, filed under the same category', function (): void {
        $writer = cedMember();
        $news = cedCategory('Tin tức', 'tin-tuc');
        cedSection($news);
        $data = new EntryDraftData(type: 'post', locale: 'vi', title: 'Khai trương xưởng', bodyHtml: '<h2>Mở cửa</h2><p>Nội dung</p>', categoryUlid: $news->ulid);

        $byEditor = cedEditorSave($data, $writer);
        $byAction = cedCreate($data, $writer);

        expect(cedRow($byAction->ulid))->toBe(cedRow($byEditor))
            ->and(cedRow($byAction->ulid)['categories'])->toBe([['taxonomy_id' => $news->id, 'position' => 0]]);
    });

    it('starts a post of a governed section where the editor does, never moving it along', function (): void {
        $writer = cedMember();
        $news = cedCategory('Tin tức', 'tin-tuc');
        cedSection($news);
        $initial = app(Tenancy::class)->enter(1, fn (): string => (string) app(InstantiateWorkflow::class)->handle('editorial', 'posts', active: true)->initialState()?->key);
        $data = new EntryDraftData(type: 'post', locale: 'vi', title: 'Bài chờ duyệt', bodyHtml: '<p>Nội dung</p>', categoryUlid: $news->ulid);

        $byEditor = cedRow(cedEditorSave($data, $writer));
        $byAction = cedRow(cedCreate($data, $writer)->ulid);

        expect($byAction)->toBe($byEditor)
            ->and($byAction['workflow_stage'])->toBe($initial)
            ->and($byAction['workflow_state'])->toBeNull()
            ->and($byAction['status'])->toBe('draft');
    });

    it('places a sub-page under its parent as the editor does', function (): void {
        $writer = cedMember();
        $parent = app(Tenancy::class)->enter(1, fn (): Entry => Entry::query()->create(['type' => 'page', 'status' => 'published', 'meta' => []]));
        $data = new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang con', parentUlid: $parent->ulid);

        $byEditor = cedRow(cedEditorSave($data, $writer));
        $byAction = cedRow(cedCreate($data, $writer)->ulid);

        expect($byAction)->toBe($byEditor)
            ->and($byAction['parent_id'])->toBe($parent->id);
    });

    it('keeps a typed link that another page holds, as the editor does (publishing is where it is refused)', function (): void {
        $writer = cedMember();
        app(Tenancy::class)->enter(1, function (): void {
            $held = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
            $held->translations()->create(['locale' => 'vi', 'title' => 'Liên hệ', 'slug' => 'lien-he', 'status' => 'draft', 'body' => ['blocks' => []]]);
        });
        $data = new EntryDraftData(type: 'page', locale: 'vi', title: 'Liên hệ mới', slug: 'lien-he');

        $byEditor = cedEditorSave($data, $writer);
        $byAction = cedCreate($data, $writer);

        expect(app(Tenancy::class)->enter(1, fn (): array => EntryTranslation::query()
            ->whereIn('entry_id', Entry::query()->whereIn('ulid', [$byEditor, $byAction->ulid])->select('id'))
            ->orderBy('id')->pluck('slug')->all()))->toBe(['lien-he', 'lien-he']);
    });

    it('cleans the body exactly as the editor does: no script, no style, no handler', function (): void {
        $writer = cedMember();
        $data = new EntryDraftData(
            type: 'page', locale: 'vi', title: 'Trang có mã',
            bodyHtml: '<p>An toàn</p><script>alert(1)</script><style>p{color:red}</style><p onclick="steal()">Bấm</p><a href="javascript:alert(1)">x</a>',
        );

        $byEditor = cedRow(cedEditorSave($data, $writer));
        $byAction = cedRow(cedCreate($data, $writer)->ulid);
        $html = (string) json_encode($byAction['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        expect($byAction['body'])->toBe($byEditor['body'])
            ->and($html)->toContain('An toàn')
            ->and($html)->not->toContain('script')
            ->and($html)->not->toContain('<style')
            ->and($html)->not->toContain('color:red')
            ->and($html)->not->toContain('onclick')
            ->and($html)->not->toContain('javascript:');
    });
});

describe('the cover and the Google title', function (): void {
    beforeEach(fn () => StorefrontCards::pinMediaConfig());

    it('stores the cover, its words and the Google title the editor would store', function (): void {
        $writer = cedMember(['entries.view', 'entries.create', 'entries.edit.any', 'media.view']);
        $news = cedCategory('Tin tức', 'tin-tuc');
        cedSection($news);
        $cover = cedPicture('xuong-moi');

        $byEditor = app(Tenancy::class)->enter(1, fn (): string => (string) Livewire::actingAs($writer)->test(EntryEditor::class, ['section' => 'posts'])
            ->set('title', 'Xưởng mới')->set('categoryId', $news->id)->set('seoTitle', "Xưởng mới\n| An Vinh")
            ->call('openCoverPicker')->call('togglePickerItem', $cover->id)->call('insertPicked')->assertSet('coverUlid', $cover->ulid)
            ->set('coverAlt', "Thợ  đứng\tmáy")
            ->call('save')->assertHasNoErrors()->get('ulid'));
        $byAction = cedCreate(new EntryDraftData(
            type: 'post', locale: 'vi', title: 'Xưởng mới', categoryUlid: $news->ulid,
            seoTitle: "Xưởng mới\n| An Vinh", coverUrl: cedAddress($cover), coverAlt: "Thợ  đứng\tmáy",
        ), $writer);

        $row = cedRow($byAction->ulid);
        expect($row)->toBe(cedRow($byEditor))
            ->and($row['cover_media_id'])->toBe($cover->id)
            ->and($row['cover_alt'])->toBe('Thợ đứng máy')
            ->and($row['seo_title'])->toBe('Xưởng mới | An Vinh')
            ->and($row['mediables'])->toBe(1);
    });

    it('takes a cover in a language that is not the website\'s default, for the draft has no other', function (): void {
        $writer = cedMember(['entries.view', 'entries.create', 'entries.edit.any', 'media.view']);
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $cover = cedPicture('workshop');
        $held = 0;
        DB::listen(function ($query) use (&$held): void {
            $held += preg_match('/^select .*from "media".*for key share$/s', $query->sql);
        });

        expect(cedCreate(new EntryDraftData(type: 'page', locale: 'en', title: 'Workshop', coverUrl: cedAddress($cover)), $writer)->cover_media_id)->toBe($cover->id)
            // the picture's row is held, so a purge of the file waits for the draft
            ->and($held)->toBe(1);
    });

    it('refuses a cover that is not a picture of this website\'s library, writing nothing', function (): void {
        $writer = cedMember(['entries.view', 'entries.create', 'entries.edit.any', 'media.view']);
        $foreign = cedPicture('anh-b', site: 2);
        $trashed = cedPicture('da-xoa');
        $file = cedPicture('bang-gia');
        app(Tenancy::class)->enter(1, function () use ($trashed, $file): void {
            $trashed->delete();
            $file->forceFill(['mime' => 'application/pdf'])->save();
        });
        $refused = ['cover' => [__('entries.err_cover_foreign')]];

        foreach ([cedAddress($foreign), cedAddress($trashed), cedAddress($file), 'https://example.org/a.png', (string) $foreign->id, "\0", 'https://files.test/a/'."\0".'b.png'] as $address) {
            $errors = cedErrors(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang', coverUrl: $address), $writer));
            // an address of control characters alone names no cover at all
            expect($errors)->toBe($address === "\0" ? null : $refused);
        }

        expect(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(1);
    });

    it('asks for the right to look into the library for a cover, as the editor\'s picker does', function (): void {
        $writer = cedMember();
        $cover = cedPicture('xuong-moi');

        expect(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang', coverUrl: cedAddress($cover)), $writer)))
            ->toBe(AuthorizationException::class.':'.__('entries.err_cover_forbidden'))
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0)
            ->and(cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang'), $writer)->cover_media_id)->toBeNull();
    });

    it('holds the cover\'s words and the Google title to the editor\'s limits, and keeps no words without a cover', function (): void {
        $writer = cedMember();
        $page = fn (string $alt = '', string $seo = ''): EntryDraftData => new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang', seoTitle: $seo, coverAlt: $alt);

        expect(cedErrors(fn () => cedCreate($page(alt: str_repeat('a', 251)), $writer)))->toBe(['cover_alt' => [__('entries.ed.cover_alt_too_long', ['max' => 250])]])
            ->and(cedErrors(fn () => cedCreate($page(alt: 'Thợ <b>đứng</b> máy'), $writer)))->toBe(['cover_alt' => [__('entries.ed.cover_alt_markup')]])
            ->and(cedErrors(fn () => cedCreate($page(seo: str_repeat('a', 256)), $writer)))->toBe(['seo_title' => [__('entries.seo_title_too_long', ['max' => 255])]])
            ->and(cedErrors(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang', seoTitle: "\xC3\x28", coverUrl: "\xC3\x28", coverAlt: "\xC3\x28"), $writer)))
            ->toBe(array_fill_keys(['seo_title', 'cover', 'cover_alt'], [__('entries.err_not_utf8')]));

        $made = cedCreate($page(alt: 'Thợ đứng máy'), $writer);

        expect(cedRow($made->ulid)['cover_alt'])->toBeNull();
    });
});

describe('refusals', function (): void {
    it('refuses a member without the right to create content', function (): void {
        $viewer = cedMember(['entries.view', 'entries.edit.any']);

        expect(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang'), $viewer)))
            ->toBe(AuthorizationException::class.':'.__('entries.err_create_forbidden'))
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0);
    });

    it('files a limited member\'s post only inside their categories, and writes them no page', function (): void {
        $jobs = cedCategory('Tuyển dụng', 'tuyen-dung');
        $news = cedCategory('Tin tức', 'tin-tuc');
        $limited = cedMember();
        cedLimit($limited, $jobs);
        $refusal = app(Tenancy::class)->enter(1, fn (): string => (string) app(CategoryScopes::class)->refusal($limited));

        expect(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'post', locale: 'vi', title: 'Ngoài', categoryUlid: $news->ulid), $limited)))
            ->toBe(AuthorizationException::class.':'.$refusal)
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang'), $limited)))
            ->toBe(AuthorizationException::class.':'.$refusal)
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0)
            ->and(cedCreate(new EntryDraftData(type: 'post', locale: 'vi', title: 'Trong', categoryUlid: $jobs->ulid), $limited)->status)->toBe('draft');
    });

    it('refuses past the free trial\'s cap in the plan\'s own words, writing nothing', function (): void {
        deleteAllPlans();
        Cache::flush();
        $admin = DB::connection('pgsql_admin');
        $plan = (int) $admin->table('plans')->insertGetId([
            'key' => 'ced-trial', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'trial.entries_max', 'value' => json_encode(2)]);
        $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
        $writer = cedMember();

        try {
            cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Một'), $writer);
            cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Hai'), $writer);

            expect(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Ba'), $writer)))
                ->toBe(EntryCapReachedException::class.':'.__('entries.err_cap_full', ['max' => 2]))
                ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(2);
        } finally {
            $admin->statement('truncate tenant_history restart identity cascade');
            deleteAllPlans();
            Cache::flush();
        }
    });

    it('refuses a language the website has not turned on', function (): void {
        $writer = cedMember();

        expect(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'en', title: 'About'), $writer)))->toBe('validation:locale')
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0);
    });

    it('asks for what the editor asks for: a title, a link it can make, a post\'s category, a page without one', function (): void {
        $writer = cedMember();
        $news = cedCategory('Tin tức', 'tin-tuc');

        expect(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: "  \n "), $writer)))->toBe('validation:title,slug')
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang', slug: 'Có Dấu'), $writer)))->toBe('validation:slug')
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: str_repeat('a', 201)), $writer)))->toBe('validation:title')
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'post', locale: 'vi', title: 'Bài'), $writer)))->toBe('validation:category_id')
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang', categoryUlid: $news->ulid), $writer)))->toBe('validation:category_id')
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'product', locale: 'vi', title: 'Máy'), $writer)))->toBe('validation:type')
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang', excerpt: str_repeat('a', 256)), $writer)))->toBe('validation:excerpt')
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0);
    });

    it('refuses a picture that is not one of the website\'s library, as the editor does', function (): void {
        $writer = cedMember();

        expect(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Ảnh', bodyHtml: '<p><img src="https://example.org/a.png" alt="a"></p>'), $writer)))
            ->toBe('validation:body')
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0);
    });

    it('names a post\'s category by its ulid only: a row id, an unknown key, a deleted category or one without a ulid yet is refused as the editor refuses it', function (): void {
        $writer = cedMember();
        $news = cedCategory('Tin tức', 'tin-tuc');
        cedSection($news);
        $gone = cedCategory('Cũ', 'cu');
        $goneUlid = (string) $gone->ulid;
        app(Tenancy::class)->enter(1, fn () => Taxonomy::query()->whereKey($gone->id)->delete());
        // a category made before categories had a ulid (not filled by cms:fill-ulids yet)
        $old = cedCategory('Chưa có mã', 'chua-co-ma');
        DB::connection('pgsql_admin')->table('taxonomies')->where('id', $old->id)->update(['ulid' => null]);
        $refused = ['category_id' => [__('entries.category_invalid')]];
        $post = fn (string $key): EntryDraftData => new EntryDraftData(type: 'post', locale: 'vi', title: 'Bài', categoryUlid: $key);

        expect(cedErrors(fn () => cedCreate($post((string) $news->id), $writer)))->toBe($refused)
            ->and(cedErrors(fn () => cedCreate($post((string) $old->id), $writer)))->toBe($refused)
            ->and(cedErrors(fn () => cedCreate($post((string) Str::ulid()), $writer)))->toBe($refused)
            ->and(cedErrors(fn () => cedCreate($post($goneUlid), $writer)))->toBe($refused)
            ->and(cedErrors(fn () => cedCreate($post('not-a-key'), $writer)))->toBe($refused)
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0)
            // the editor refuses a category that is not one of the website's post categories in the same words
            ->and(app(Tenancy::class)->enter(1, fn (): string => (string) Livewire::actingAs($writer)->test(EntryEditor::class, ['section' => 'posts'])
                ->set('title', 'Bài')->set('categoryId', $gone->id)->call('save')->errors()->first('categoryId')))
            ->toBe(__('entries.category_invalid'))
            ->and(cedCreate($post((string) $news->ulid), $writer)->status)->toBe('draft');
    });

    it('refuses a parent page on a post, as it refuses a category on a page', function (): void {
        $writer = cedMember();
        $news = cedCategory('Tin tức', 'tin-tuc');
        $page = cedPage('gioi-thieu');

        expect(cedErrors(fn () => cedCreate(new EntryDraftData(type: 'post', locale: 'vi', title: 'Bài', categoryUlid: $news->ulid, parentUlid: $page->ulid), $writer)))
            ->toBe(['parent_id' => [__('entries.post_parent_refused')]])
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::query()->where('type', 'post')->count()))->toBe(0);
    });

    it('says a body too large for any page under `body`, the field the caller sent', function (): void {
        $writer = cedMember();
        $huge = '<p>'.str_repeat('a', ValidPageJson::MAX_BYTES + 70_000).'</p>';

        $errors = cedErrors(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Dài', bodyHtml: $huge), $writer));

        expect(array_keys($errors ?? []))->toBe(['body'])
            ->and($errors['body'] ?? [])->toContain(__('entries.err_body_too_large'))
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0);
    });

    it('refuses text that is not UTF-8 under its own field, before cleaning it', function (): void {
        $writer = cedMember();
        $bad = "\xC3\x28";
        $refused = [__('entries.err_not_utf8')];

        expect(cedErrors(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: $bad), $writer)))->toBe(['title' => $refused])
            ->and(cedErrors(fn () => cedCreate(new EntryDraftData(
                type: $bad, locale: $bad, title: $bad, bodyHtml: '<p>'.$bad.'</p>', slug: $bad, excerpt: $bad,
                seoDescription: $bad, categoryUlid: $bad, parentUlid: $bad,
            ), $writer)))->toBe([
                'type' => $refused, 'locale' => $refused, 'title' => $refused, 'slug' => $refused, 'body' => $refused,
                'excerpt' => $refused, 'seo_description' => $refused, 'category_id' => $refused, 'parent_id' => $refused,
            ])
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0);
    });

    it('refuses the parents the editor refuses: the Home page, a page on the last level, a page in the Trash, a post', function (string $case, string $reason): void {
        $writer = cedMember();
        $a = cedPage('a');
        $a1 = cedPage('a1', $a);
        $parent = match ($case) {
            'home' => cedPage('home'),
            'deep' => cedPage('a11', $a1),
            'trash' => tap(cedPage('gone'), fn (Entry $gone) => app(Tenancy::class)->enter(1, fn () => $gone->delete())),
            'post' => cedPage('bai-viet', type: 'post'),
        };
        $before = app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count());

        expect(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang mới', parentUlid: $parent->ulid), $writer)))
            ->toBe(PageMoveRejectedException::class.':'.$reason)
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe($before)
            // the editor turns the same parent away
            ->and(app(Tenancy::class)->enter(1, fn (): bool => Livewire::actingAs($writer)->test(EntryEditor::class, ['parent' => $parent->ulid])
                ->assertSet('parentUlid', null)->errors()->has('parentUlid')))->toBeTrue();
    })->with([
        'the Home page' => ['home', 'parent_home'],
        'a page on the last level' => ['deep', 'too_deep'],
        'a page in the Trash' => ['trash', 'parent_invalid'],
        'a post' => ['post', 'parent_invalid'],
    ]);
});

describe('tenant isolation', function (): void {
    it('writes only into the website it runs in', function (): void {
        $writer = cedMember();
        $writer2 = cedMember(site: 2);
        $foreign = cedCategory('Tin B', 'tin-b', site: 2);
        $foreignPage = app(Tenancy::class)->enter(2, fn (): Entry => Entry::query()->create(['type' => 'page', 'status' => 'published', 'meta' => []]));

        // site B's category and page are not found from site A
        expect(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'post', locale: 'vi', title: 'Bài', categoryUlid: $foreign->ulid), $writer)))->toBe('validation:category_id')
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Con', parentUlid: $foreignPage->ulid), $writer)))
            ->toBe(PageMoveRejectedException::class.':parent_invalid')
            // a member of site B only has no right in site A
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang'), $writer2)))
            ->toBe(AuthorizationException::class.':'.__('entries.err_create_forbidden'));

        $made = cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang A'), $writer);

        expect($made->site_id)->toBe(1)
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(1)
            ->and(app(Tenancy::class)->enter(2, fn (): int => Entry::withTrashed()->count()))->toBe(1)
            ->and(DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $made->id)->pluck('site_id')->all())->toBe([1]);
    });

    it('reads the member\'s rights for the website it runs in, even on a User object already used on another website', function (): void {
        $member = User::factory()->create();
        app(Tenancy::class)->enter(2, fn () => grantRole($member, 'ced-writer-2', ['entries.view', 'entries.create', 'entries.edit.any']));
        app(Tenancy::class)->enter(1, fn () => grantRole($member, 'ced-viewer-1', ['entries.view']));
        $member = $member->fresh() ?? $member;

        // the same object: first on website 2, where the member may write…
        $made = cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang B'), $member, site: 2);

        // …then on website 1, where they may only look
        expect($made->site_id)->toBe(2)
            ->and(cedRefusal(fn () => cedCreate(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang A'), $member)))
            ->toBe(AuthorizationException::class.':'.__('entries.err_create_forbidden'))
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0);
    });

    it('refuses to read the rights in a permission team forced to another website', function (): void {
        $writer2 = cedMember(site: 2);

        $refusal = cedRefusal(fn () => app(Tenancy::class)->enter(1, function () use ($writer2): Entry {
            app(TeamContext::class)->force(2);
            try {
                return app(CreateEntryDraft::class)->handle(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang'), $writer2);
            } finally {
                app(TeamContext::class)->forget();
            }
        }));

        expect($refusal)->toBe(EntryDraftTeamMismatchException::class.':'.(new EntryDraftTeamMismatchException(1, 2))->getMessage())
            ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::withTrashed()->count()))->toBe(0);
    });

    it('writes nothing outside a website\'s context', function (): void {
        $writer = cedMember();
        app(CurrentSite::class)->clear();

        expect(fn () => app(CreateEntryDraft::class)->handle(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang'), $writer))
            ->toThrow(RuntimeException::class);
    });
});

describe('one transaction', function (): void {
    it('undoes its own writes when a later step fails, inside the caller\'s same website context', function (): void {
        StorefrontCards::pinMediaConfig();
        $writer = cedMember();
        $news = cedCategory('Tin tức', 'tin-tuc');
        $jobs = cedCategory('Tuyển dụng', 'tuyen-dung');
        $body = app(Tenancy::class)->enter(1, fn (): string => '<p>Máy</p><img src="'
            .e(app(EntryProseBody::class)->editorUrl(StorefrontCards::media('may-tien-cnc')->storage_key)).'" alt="Máy tiện">');
        $data = new EntryDraftData(type: 'post', locale: 'vi', title: 'Bài có ảnh', bodyHtml: $body, categoryUlid: $news->ulid);
        // the member's limits tightened once the entry and its translation are written: the category
        // writer's own check on the write refuses the post's category
        $tighten = true;
        Event::listen('eloquent.created: '.EntryTranslation::class, function () use (&$tighten, $writer, $jobs): void {
            if ($tighten) {
                MemberCategoryScope::query()->create(['user_id' => $writer->id, 'taxonomy_id' => $jobs->id]);
                app(CategoryScopes::class)->forget();
            }
        });

        $failed = app(Tenancy::class)->enter(1, function () use ($data, $writer): array {
            try {
                app(CreateEntryDraft::class)->handle($data, $writer);
                $refused = null;
            } catch (AuthorizationException $e) {
                $refused = $e::class;
            }

            // still inside the caller's own transaction
            return [$refused, Entry::withTrashed()->count(), EntryTranslation::query()->count(), Mediable::query()->count(), MemberCategoryScope::query()->count()];
        });
        expect($failed)->toBe([AuthorizationException::class, 0, 0, 0, 0]);

        $tighten = false;
        app(Tenancy::class)->enter(1, fn () => app(CategoryScopes::class)->forget());
        $made = cedCreate($data, $writer);

        // the same draft without the late refusal writes all three
        expect(app(Tenancy::class)->enter(1, fn (): array => [
            Entry::query()->whereKey($made->id)->count(),
            EntryTranslation::query()->where('entry_id', $made->id)->count(),
            Mediable::query()->where('mediable_type', 'entry')->where('mediable_id', $made->id)->count(),
        ]))->toBe([1, 1, 1]);
    });
});
