<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index as EntriesIndex;
use App\Modules\Admin\Support\SectionWords;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

/*
 * The document library's list in the admin: each row's one file (kind and size, or that there is none), the
 * section's own words, and every other list left without them.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->withoutMiddleware(PreventRequestForgery::class);
});

function dllUser(): User
{
    $user = User::factory()->create();
    grantRole($user, 'dll-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'media.view', 'media.upload']);

    return $user->fresh();
}

/** The root category of a content section of posts, made with it. */
function dllSection(string $key = DocumentLibrary::KEY, string $group = 'Catalogue'): Taxonomy
{
    $root = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $root->translations()->create(['locale' => 'vi', 'name' => 'Mục '.$key, 'slug' => $key]);
    ContentSection::query()->create(['key' => $key, 'label' => 'Mục '.$key, 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
    $child = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $root->id, 'position' => 0]);
    $child->translations()->create(['locale' => 'vi', 'name' => $group, 'slug' => $key.'-nhom']);

    return $child->fresh();
}

function dllPost(Taxonomy $category, string $title): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'tl-'.$entry->id, 'status' => 'draft',
        'body' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Nội dung.</p>']]]]]);
    $entry->assignCategories([$category->id]);

    return $entry->fresh();
}

function dllAttach(User $user, Entry $entry, string $slug, string $mime = 'application/pdf', int $size = 8_808_038): void
{
    $site = app(CurrentSite::class)->id();
    $file = Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', $site.$slug), 'disk' => 'r2',
        'storage_key' => "s{$site}/library/{$slug}-abcdef123456.bin", 'original_filename' => "{$slug}.pdf", 'mime' => $mime, 'size' => $size,
    ]);
    app(LegalDocumentFiles::class)->attachOne($entry, $file->ulid, $user);
}

function dllList(User $user, string $section = DocumentLibrary::KEY): mixed
{
    return Livewire::actingAs($user)->test(EntriesIndex::class, ['section' => $section]);
}

/** @return array{all: int, files: int} the queries one draw of the list runs, and those that read document files */
function dllQueries(User $user, string $section = DocumentLibrary::KEY): array
{
    $count = ['all' => 0, 'files' => 0];
    $on = true;
    DB::listen(function (QueryExecuted $query) use (&$count, &$on): void {
        if (! $on) {
            return;
        }
        $count['all']++;
        if (str_contains($query->sql, 'mediables') && in_array(LegalDocumentFiles::COLLECTION, $query->bindings, true)) {
            $count['files']++;
        }
    });
    dllList($user, $section);
    $on = false;

    return $count;
}

it('shows the kind and size of each file, and marks a post without one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dllUser();
        $group = dllSection();
        $pdf = dllPost($group, 'Catalogue sản phẩm');
        dllAttach($user, $pdf, 'catalogue');
        $image = dllPost($group, 'Bảng màu sơn');
        dllAttach($user, $image, 'bang-mau', 'image/png', 2_411_725);
        $none = dllPost($group, 'Bảng giá');

        $list = dllList($user)
            ->assertSeeHtml('list-c-file')->assertSeeHtml('data-cols="documents"')
            ->assertSee('PDF · 8,4 MB')->assertSee('PNG · 2,3 MB')->assertSee('Chưa có tệp')
            ->assertSeeHtml('data-no-file')
            ->assertSeeInOrder(['role="columnheader"', 'Tệp'], false);

        expect($list->viewData('library')['files'])->toEqualCanonicalizing([
            $pdf->ulid => ['label' => 'PDF · 8,4 MB', 'pdf' => true],
            $image->ulid => ['label' => 'PNG · 2,3 MB', 'pdf' => false],
        ])->not->toHaveKey($none->ulid);
    });
});

it('says group, file and date in the line under the name for a narrow list', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dllUser();
        dllAttach($user, dllPost(dllSection(), 'Catalogue sản phẩm'), 'catalogue');

        dllList($user)->assertSeeInOrder(['data-for="cat"', 'Catalogue', 'data-for="file"', 'PDF · 8,4 MB', 'data-for="when"'], false);
    });
});

it('words the list as the library\'s', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dllUser();
        dllPost(dllSection(), 'Catalogue sản phẩm');

        dllList($user)
            ->assertSee('Thêm tài liệu')->assertSee('Tìm tài liệu theo tên')->assertSee('Tên tài liệu')->assertSee('Nhóm')
            ->assertSee('Mọi tài liệu của website:')
            ->assertDontSee('Thêm bài viết')->assertDontSee('Chuyên mục:');
    });
});

it('has an empty state of its own', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        dllSection();

        dllList(dllUser())->assertSee('Chưa có tài liệu nào')->assertSee('Thêm tài liệu đầu tiên: tên, nhóm và một tệp PDF hoặc ảnh.')->assertSee('Thêm tài liệu');
    });
});

it('names what a search did not find', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dllUser();
        dllPost(dllSection(), 'Catalogue sản phẩm');

        dllList($user)->set('search', 'bản vẽ')
            ->assertSee('Không thấy tài liệu «bản vẽ»')->assertSee('Thử từ khác hoặc bỏ lọc nhóm.')->assertSee('Bỏ mọi lọc');
    });
});

it('leaves another section\'s list without the column, the words and the query', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dllUser();
        dllPost(dllSection('posts', 'Thời sự'), 'Tin mới');

        $list = dllList($user, 'posts')
            ->assertSee('Tin mới')->assertSee('Thêm bài viết')
            ->assertDontSeeHtml('list-c-file')->assertDontSeeHtml('data-cols=')->assertDontSeeHtml('data-for="file"')
            ->assertDontSee('Chưa có tệp');

        expect($list->viewData('library'))->toBeNull()
            ->and(dllQueries($user, 'posts')['files'])->toBe(0);
    });
});

it('shows each website its own files', function (): void {
    foreach ([1 => [8_808_038, 'PDF · 8,4 MB'], 2 => [5_347_738, 'PDF · 5,1 MB']] as $site => [$size, $label]) {
        app(Tenancy::class)->enter($site, function () use ($site, $size): void {
            dllAttach(dllUser(), dllPost(dllSection(), "Tài liệu trang {$site}"), "tep-{$site}", size: $size);
        });
    }

    app(Tenancy::class)->enter(1, function (): void {
        dllList(dllUser())->assertSee('PDF · 8,4 MB')->assertDontSee('PDF · 5,1 MB')->assertDontSee('Tài liệu trang 2');
    });
    app(Tenancy::class)->enter(2, function (): void {
        dllList(dllUser())->assertSee('PDF · 5,1 MB')->assertDontSee('PDF · 8,4 MB')->assertDontSee('Tài liệu trang 1');
    });
});

it('reads the files of a page in one query, however many rows', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dllUser();
        $group = dllSection();
        $add = function (int $from, int $to) use ($user, $group): void {
            for ($i = $from; $i <= $to; $i++) {
                $post = dllPost($group, "Tài liệu {$i}");
                if ($i % 2 === 1) {
                    dllAttach($user, $post, "tep-{$i}");
                }
            }
        };
        $add(1, 2);
        dllList($user); // what is read once and kept is read before counting
        $two = dllQueries($user);

        $add(3, 12);
        $twelve = dllQueries($user);

        expect($two['files'])->toBe(1)->and($twelve)->toBe($two);
    });
});

it('publishes the post with a file and says why the other one stays, in one bulk action', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dllUser();
        $group = dllSection();
        $with = dllPost($group, 'Có tệp');
        dllAttach($user, $with, 'catalogue');
        $without = dllPost($group, 'Không tệp');

        dllList($user)->set('selected', [$with->ulid, $without->ulid])->call('bulkPublish')
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains($params['text'], __('entries.bulk_document_no_file', ['count' => 1])));

        expect($with->fresh()->status)->toBe('published')->and($without->fresh()->status)->toBe('draft');
    });
});

it('refuses the row\'s publish for a post without a file, in the list\'s message', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dllUser();
        $post = dllPost(dllSection(), 'Không tệp');

        dllList($user)->call('changeStatus', $post->ulid, 'published')
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === __('document_library.no_file'));

        expect($post->fresh()->status)->toBe('draft');
    });
});

it('writes the kind and size as the editor\'s card does, in the admin\'s language', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        app()->setLocale('en');
        $user = dllUser();
        $post = dllPost(dllSection(), 'Colour chart');
        dllAttach($user, $post, 'bang-mau', 'image/webp', 2_411_725);

        dllList($user)->assertSee('WebP · 2.3 MB');
        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $post->ulid])->assertSee('WebP · 2.3 MB');
    });
});

it('says what became of a document in the section\'s own words', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dllUser();
        $post = dllPost(dllSection(), 'Có tệp');
        dllAttach($user, $post, 'catalogue');

        dllList($user)->set('selected', [$post->ulid])->call('bulkPublish')
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === 'Đã đăng 1 tài liệu.')
            ->call('restore', $post->ulid)
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === 'Tài liệu này vừa được người khác thay đổi — danh sách đã được tải lại.');
    });
});

it('has the messages of the list in its own words in every language', function (string $locale): void {
    app()->setLocale($locale);
    foreach (['desc_post', 'workflow_governed', 'row_stale', 'err_duplicate_refused', 'bulk_skipped', 'bulk_skipped_trash', 'bulk_restored', 'bulk_published', 'bulk_sent', 'bulk_unpublished', 'bulk_drafted', 'bulk_duplicated', 'bulk_trashed', 'bulk_destroyed', 'bulk_too_many', 'bulk_governed', 'bulk_path_taken', 'bulk_expired', 'bulk_blocked', 'bulk_failed', 'bulk_conflict'] as $key) {
        expect(Lang::has('sections.documents.entries.'.$key, $locale, false))->toBeTrue($key)
            ->and(SectionWords::text(DocumentLibrary::KEY, 'entries.'.$key))->not->toContain('văn bản');
    }
})->with(['vi', 'en', 'ja', 'zh']);
