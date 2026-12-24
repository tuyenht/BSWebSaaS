<?php

use App\Modules\Admin\Livewire\Categories\Index as CategoriesScreen;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The categories screen of the «Văn bản» section: document types in its own words, a type that stays in
 * its section, and no document, a draft or one in the Trash too, left without a type.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->withoutMiddleware(PreventRequestForgery::class);
    foreach ([1, 2] as $site) {
        DB::connection('pgsql_admin')->table('site_features')->upsert(
            [['site_id' => $site, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
            ['site_id', 'feature_key'],
            ['value', 'updated_at'],
        );
        app(Tenancy::class)->enter($site, fn (): bool => app(OpenLegalDocumentSection::class)->handle());
    }
});

function ldkManager(): User
{
    $user = User::factory()->create();
    grantRole($user, 'ldk-manager', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.delete.any', 'taxonomies.manage']);

    return $user->fresh();
}

function ldkRoot(): Taxonomy
{
    return Taxonomy::query()->findOrFail(ContentSection::query()->where('key', LegalDocumentSection::KEY)->firstOrFail()->taxonomy_id);
}

function ldkCategory(string $name, ?Taxonomy $parent = null): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 9, 'parent_id' => $parent?->id]);
    $category->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'ldk-'.$category->id]);
    app(TaxonomyPaths::class)->refreshBranch($category->id);

    return $category->fresh();
}

/** The root of a section of ordinary posts, «Tin tức». */
function ldkNews(): Taxonomy
{
    $root = ldkCategory('Tin tức');
    ContentSection::query()->create(['key' => 'tin_tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

    return $root;
}

function ldkDraft(Taxonomy ...$categories): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Bản nháp', 'slug' => 'ldk-'.$entry->id, 'status' => 'draft', 'body' => ['blocks' => []]]);
    $entry->assignCategories(array_values(array_map(static fn (Taxonomy $category): int => $category->id, $categories)));

    return $entry->fresh();
}

function ldkScreen(User $user): mixed
{
    return Livewire::actingAs($user)->withQueryParams(['section' => LegalDocumentSection::KEY])->test(CategoriesScreen::class);
}

/** What the screen answers to one of its actions. */
function ldkAnswer(mixed $screen, string $action, mixed ...$with): array
{
    $said = [];
    $screen->call($action, ...$with)->assertReturned(function (mixed $answer) use (&$said): bool {
        $said = $answer;

        return is_array($answer);
    });

    return $said;
}

/** @return array<string, array<string, mixed>> the places a dialog offers, by name */
function ldkPlaces(array $groups): array
{
    return collect($groups)->flatMap(fn (array $group): array => $group['options'])->keyBy('name')->all();
}

it('speaks of document types, and leaves the words of every other section', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = ldkManager();
        ldkNews();
        ldkScreen($user)->assertSee('Thêm loại văn bản')->assertSee('Cây loại văn bản')->assertDontSee('Thêm chuyên mục')->assertDontSee('Cây chuyên mục');
        Livewire::actingAs($user)->withQueryParams(['section' => 'tin_tuc'])->test(CategoriesScreen::class)
            ->assertSee('Thêm chuyên mục')->assertDontSee('loại văn bản');
    });
});

it('leaves no draft without a type when its type is deleted', function (bool $trashed): void {
    app(Tenancy::class)->enter(1, function () use ($trashed): void {
        $user = ldkManager();
        $news = ldkCategory('Tin công ty', ldkNews());
        $root = ldkRoot();
        [$kind, $other] = [ldkCategory('Hướng dẫn', $root), ldkCategory('Quy chế', $root)];
        $draft = ldkDraft($kind);
        if ($trashed) {
            $draft->delete();
        }
        $screen = ldkScreen($user);
        $delete = fn (string $items, ?Taxonomy $into): array => ldkAnswer($screen, 'delete', LegalDocumentSection::KEY, $kind->ulid, null, $items, $into?->ulid, true);
        $refused = ['ok' => false, 'reason' => 'document_kind_required', 'message' => 'Mỗi văn bản phải có loại — hãy chọn loại văn bản để chuyển sang.'];

        // to no category, to the section's own one (no type picked), to another section
        expect($delete('detach', null))->toBe($refused)
            ->and($delete('reassign', $root))->toBe($refused)
            ->and($delete('reassign', $news))->toBe($refused)
            ->and(Entry::withTrashed()->findOrFail($draft->id)->primaryCategory()?->id)->toBe($kind->id);

        expect($delete('reassign', $other)['ok'])->toBeTrue()
            ->and(Entry::withTrashed()->findOrFail($draft->id)->primaryCategory()?->id)->toBe($other->id);
    });
})->with(['a draft' => false, 'a draft in the Trash' => true]);

it('asks where the documents go when all of a type\'s are in the Trash', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = ldkManager();
        $news = ldkCategory('Tin công ty', ldkNews());
        $root = ldkRoot();
        [$kind, $other] = [ldkCategory('Hướng dẫn', $root), ldkCategory('Quy chế', $root)];
        foreach ([$kind, $news] as $category) {
            ldkDraft($category)->delete();
        }
        $preview = fn (string $section, Taxonomy $category): array => ldkAnswer(Livewire::actingAs($user)->withQueryParams(['section' => $section])->test(CategoriesScreen::class),
            'deletePreview', $section, $category->ulid, 'lift', null, false, 'reassign');

        $shown = $preview(LegalDocumentSection::KEY, $kind);
        expect($shown)->toMatchArray(['items' => 0, 'held' => true, 'inTrash' => true, 'kindRequired' => true])
            ->and(ldkPlaces($shown['targets'])['Quy chế']['ok'])->toBeTrue()
            ->and(ldkPlaces($shown['targets'])['Tin công ty']['reason'])->toBe('document_kind_required')
            // the choice the dialog now sends goes through
            ->and(ldkAnswer(ldkScreen($user), 'delete', LegalDocumentSection::KEY, $kind->ulid, null, 'reassign', $other->ulid, false)['ok'])->toBeTrue()
            ->and($preview(LegalDocumentSection::KEY, ldkCategory('Chưa dùng', $root)))->toMatchArray(['held' => false, 'inTrash' => false, 'kindRequired' => false])
            // posts of another section too: they may go without a category there, once the person says so
            ->and($preview('tin_tuc', $news))->toMatchArray(['items' => 0, 'held' => true, 'inTrash' => true, 'kindRequired' => false, 'governed' => false, 'sectionChange' => true, 'leavingItems' => 0]);
        $detach = fn (bool $confirm): array => ldkAnswer(Livewire::actingAs($user)->withQueryParams(['section' => 'tin_tuc'])->test(CategoriesScreen::class),
            'delete', 'tin_tuc', $news->ulid, null, 'detach', null, $confirm);
        expect($detach(false)['reason'])->toBe('section_changed')
            ->and($detach(true)['ok'])->toBeTrue();
    });
});

it('says what happens to posts in the Trash in the words of the board', function (): void {
    $r = ['from' => 'Tin tức', 'section' => 'Dịch vụ'];
    expect(__('categories.ui_cx_trash_line', $r))->toBe('Bài trong Thùng rác của chuyên mục sẽ chuyển từ Tin tức sang Dịch vụ — quyền và quy trình duyệt sẽ theo Dịch vụ.')
        ->and(__('categories.ui_cx_leave_trash_note', $r))->toBe('Bài trong Thùng rác sẽ rời loại nội dung này: bài trong Thùng rác thuộc chuyên mục này sẽ rời Tin tức — quyền và quy trình duyệt sẽ theo mặc định của website.');
});

it('lets a type go when its documents have another one next, or it has none', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = ldkManager();
        $news = ldkCategory('Tin công ty', ldkNews());
        $root = ldkRoot();
        $other = ldkCategory('Quy chế', $root);
        $detach = fn (Taxonomy $kind): array => ldkAnswer(ldkScreen($user), 'delete', LegalDocumentSection::KEY, $kind->ulid, null, 'detach', null, true);

        $two = ldkDraft($first = ldkCategory('Hướng dẫn', $root), $other);
        expect($detach($first)['ok'])->toBeTrue()
            ->and($two->fresh()->primaryCategory()?->id)->toBe($other->id)
            ->and($detach(ldkCategory('Chưa dùng', $root))['ok'])->toBeTrue();

        // the next one is a category of the news: no type
        ldkDraft($last = ldkCategory('Thông cáo', $root), $news, $other);
        expect($detach($last)['reason'])->toBe('document_kind_required');
    });
});

it('moves a type inside its section only, and lets no other category in', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = ldkManager();
        $newsRoot = ldkNews();
        $news = ldkCategory('Tin công ty', $newsRoot);
        $root = ldkRoot();
        [$kind, $other] = [ldkCategory('Hướng dẫn', $root), ldkCategory('Quy chế', $root)];
        $move = fn (string $section, Taxonomy $category, Taxonomy $under): array => ldkAnswer(Livewire::actingAs($user)->withQueryParams(['section' => $section])->test(CategoriesScreen::class),
            'move', $section, $category->ulid, $under->ulid, 0, true);

        // empty or not, confirmed or not
        expect($move(LegalDocumentSection::KEY, $kind, $newsRoot))
            ->toBe(['ok' => false, 'reason' => 'section_locked', 'message' => 'Loại văn bản chỉ chuyển được trong mục Văn bản. Văn bản có số hiệu, ngày ban hành riêng nên không chuyển sang mục khác; chuyên mục của mục khác cũng không chuyển vào Văn bản.'])
            ->and($move('tin_tuc', $news, $kind)['reason'])->toBe('section_locked')
            ->and($kind->fresh()->parent_id)->toBe($root->id)
            ->and($news->fresh()->parent_id)->toBe($newsRoot->id)
            ->and($move(LegalDocumentSection::KEY, $kind, $other)['ok'])->toBeTrue()
            ->and($kind->fresh()->parent_id)->toBe($other->id);
    });
});

it('offers in both dialogs only the places the rules allow', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = ldkManager();
        $news = ldkCategory('Tin công ty', ldkNews());
        $root = ldkRoot();
        $kind = ldkCategory('Hướng dẫn', $root);
        ldkCategory('Quy chế', $root);
        $screen = ldkScreen($user);

        $places = ldkPlaces(ldkAnswer($screen, 'moveTargets', LegalDocumentSection::KEY, $kind->ulid, '')['groups']);
        expect($places['Quy chế']['ok'])->toBeTrue()
            ->and($places['Tin công ty'])->toMatchArray(['ok' => false, 'reason' => 'section_locked', 'message' => 'Loại văn bản chỉ chuyển được trong mục Văn bản.']);

        // nothing filed there: nothing to choose
        $preview = fn (): array => ldkAnswer($screen, 'deletePreview', LegalDocumentSection::KEY, $kind->ulid, 'lift', null, false, 'reassign');
        $empty = $preview();
        expect($empty['kindRequired'])->toBeFalse()
            // a merge still asks for a place, and only a document type is one
            ->and(ldkPlaces($empty['targets'])['Quy chế']['ok'])->toBeTrue()
            ->and(ldkPlaces($empty['targets'])['Tin công ty']['reason'])->toBe('document_kind_required')
            ->and(collect($empty['targets'])->flatMap(fn (array $group): array => $group['options'])->firstWhere('key', $root->ulid)['reason'])->toBe('document_kind_required');
        ldkDraft($kind);
        $screen = ldkScreen($user);
        $shown = $preview();
        $own = collect($shown['targets'])->flatMap(fn (array $group): array => $group['options'])->firstWhere('key', $root->ulid);
        expect($shown['kindRequired'])->toBeTrue()
            ->and(ldkPlaces($shown['targets'])['Quy chế']['ok'])->toBeTrue()
            ->and(ldkPlaces($shown['targets'])['Tin công ty']['reason'])->toBe('document_kind_required')
            ->and($own['reason'])->toBe('document_kind_required');

        // the news keep their free choice
        ldkDraft($news);
        $other = Livewire::actingAs($user)->withQueryParams(['section' => 'tin_tuc'])->test(CategoriesScreen::class);
        expect(ldkAnswer($other, 'deletePreview', 'tin_tuc', $news->ulid, 'lift', null, false, 'reassign')['kindRequired'])->toBeFalse();
    });
});
