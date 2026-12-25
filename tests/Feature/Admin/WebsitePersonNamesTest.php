<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\CatalogSettings;
use App\Modules\Admin\Livewire\ConsentNoticeSettings;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Livewire\Entries\ReviewChanges;
use App\Modules\Admin\Livewire\Entries\ReviewInbox;
use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Cms\Actions\ApplyEntryDraftTransition;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * A website's own screens name a person by one rule (Cms\Support\SitePersonName): somebody with a role on
 * this website by their name, the platform's staff as «Nhân viên hỗ trợ», anybody else not at all. The same
 * rows are read here on every screen that prints a person beside them, with each kind of person behind them.
 * Who holds a role elsewhere only is «anybody else».
 */

const WPN_NAME = 'Phúc Kỹ Thuật';

const WPN_EMAIL = 'phuc.ky.thuat@nen-tang.test';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    // accounts outlive a test: the ones of the test before give their address back
    DB::connection('pgsql_admin')->update("update users set email = 'cu-' || id || '@cu.test' where email like '%@khach.test' or email like '%@nen-tang.test'");
    resetAiLedger();
    enableTrackingIntegrations(1);
    enableCatalog();
    DB::connection('pgsql_admin')->statement('truncate site_settings restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    Cache::flush();
    app()->setLocale('vi');
});

/** Inside website 1, from a clean container as every request has. */
function wpnIn(Closure $run, int $site = 1): mixed
{
    app()->forgetScopedInstances();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();

    return app(Tenancy::class)->enter($site, $run);
}

/** @param  list<string>  $rights */
function wpnMember(string $name, array $rights, int $site = 1): User
{
    $user = User::factory()->create(['name' => $name]);
    wpnIn(fn () => grantRole($user, 'wpn-'.substr(md5(implode(',', $rights)), 0, 10), $rights), $site);

    return $user->fresh() ?? $user;
}

/** @param  'member'|'staff'|'nobody'|'elsewhere'  $kind */
function wpnPerson(string $kind, string $name = WPN_NAME, string $email = WPN_EMAIL): User
{
    $user = User::factory()->create(['name' => $name, 'email' => $email]);
    match ($kind) {
        'member' => wpnIn(fn () => grantRole($user, 'wpn-plain', ['entries.view'])),
        'elsewhere' => wpnIn(fn () => grantRole($user, 'wpn-plain', ['entries.view']), 2),
        'staff' => app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin')),
        'nobody' => null,
    };

    return $user->fresh() ?? $user;
}

/** Who does the work the screens show; the rows are then given to the person under test. */
function wpnDoer(): User
{
    return User::query()->where('email', 'nguoi-lam@khach.test')->first() ?? (function (): User {
        $doer = wpnMember('Người Làm', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit', 'entries.review', 'entries.approve', 'entries.publish']);
        $doer->forceFill(['email' => 'nguoi-lam@khach.test'])->save();

        return $doer;
    })();
}

/** The id of the category of a governed `posts` section, made once. */
function wpnPosts(): int
{
    $found = ContentSection::query()->where('key', 'posts')->value('taxonomy_id');
    if (is_int($found)) {
        return $found;
    }
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
    SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => 'posts', 'value' => ['pattern' => 'category']]);
    app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

    return $category->id;
}

function wpnEntry(string $type, User $author, string $status = 'draft'): Entry
{
    $slug = 'dong-'.Str::lower(Str::random(8));
    $category = $type === 'post' ? wpnPosts() : null;
    $entry = Entry::query()->create(['type' => $type, 'status' => $status, 'author_id' => $author->id, 'published_at' => $status === 'published' ? now() : null]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Dòng kiểm tên', 'slug' => $slug, 'status' => $status,
        'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => ['Nội dung']]]]]]);
    if ($category !== null) {
        $entry->assignCategories([$category]);
    }

    return $entry->fresh() ?? $entry;
}

/** A post sent for review, written and sent by $person. */
function wpnWaiting(User $person): Entry
{
    $doer = wpnDoer();
    $post = wpnIn(function () use ($person, $doer): Entry {
        $post = wpnEntry('post', $person);
        app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $doer, 'submit');

        return $post->fresh() ?? $post;
    });
    wpnMoved($post, $person);

    return $post;
}

/** A live post whose pending change was sent for review and is $person's. */
function wpnChange(User $person, ?string $returnNote = null): Entry
{
    $doer = wpnDoer();
    $post = wpnIn(function () use ($doer, $returnNote): Entry {
        $post = wpnEntry('post', $doer, 'published');
        app(SaveEntryDraft::class)->handle($post, $doer, 'vi', ['title' => 'Dòng kiểm tên đã sửa']);
        foreach ($returnNote === null ? ['submit'] : ['submit', 'reject'] as $move) {
            $change = EntryDraft::query()->where('entry_id', $post->id)->firstOrFail();
            app(ApplyEntryDraftTransition::class)->handle($post->fresh() ?? $post, 'vi', $doer, $move, $change->version(), $move === 'reject' ? $returnNote : null);
        }

        return $post;
    });
    DB::connection('pgsql_admin')->table('entry_drafts')->where('entry_id', $post->id)->update(['updated_by' => $person->id]);
    wpnMoved($post, $person);

    return $post;
}

/** Every workflow move of the entry becomes $person's. */
function wpnMoved(Entry $entry, User $person): void
{
    DB::connection('pgsql_admin')->table('workflow_log')->where('entry_id', $entry->id)->update(['actor_id' => $person->id]);
}

function wpnFile(User $uploader): Media
{
    $name = 'anh-'.Str::lower(Str::random(8));

    return wpnIn(fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => $name, 'hash' => hash('sha256', $name), 'storage_key' => "s1/library/{$name}.png",
        'original_filename' => "{$name}.png", 'mime' => 'image/png', 'size' => 1024, 'width' => 160, 'height' => 120, 'created_by' => $uploader->id,
    ]));
}

/**
 * Each screen: the rights of who reads it, a row of $person on it, the page as text (given that row), how the
 * page says a name, and what it says of a person who is not named.
 *
 * @return array<string, array{rights: list<string>, row: Closure(User): mixed, page: Closure(User, mixed): string, says: Closure(string): string, gone: string}>
 */
function wpnScreens(): array
{
    $as = fn (string $name): string => $name;
    $approve = ['entries.view', 'entries.review', 'entries.approve'];

    return [
        'list of pages' => ['rights' => ['entries.view'],
            'row' => fn (User $person) => wpnIn(fn () => wpnEntry('page', $person)),
            'page' => fn (User $reader): string => wpnIn(fn () => Livewire::actingAs($reader)->test(Index::class)->html()),
            'says' => $as, 'gone' => 'Người đã rời website'],
        'list of posts' => ['rights' => ['entries.view'],
            'row' => fn (User $person) => wpnIn(fn () => wpnEntry('post', $person)),
            'page' => fn (User $reader): string => wpnIn(fn () => Livewire::actingAs($reader)->test(Index::class, ['section' => 'posts'])->html()),
            'says' => $as, 'gone' => 'Người đã rời website'],
        'list of posts, searched' => ['rights' => ['entries.view'],
            'row' => fn (User $person) => wpnIn(fn () => wpnEntry('post', $person)),
            'page' => fn (User $reader): string => wpnIn(fn () => Livewire::actingAs($reader)->test(Index::class, ['section' => 'posts'])->set('search', 'Dòng kiểm tên')->html()),
            'says' => $as, 'gone' => 'Người đã rời website'],
        'review inbox' => ['rights' => $approve,
            'row' => fn (User $person) => wpnWaiting($person),
            'page' => fn (User $reader): string => wpnIn(fn () => Livewire::actingAs($reader)->test(ReviewInbox::class)->set('tab', 'queue')->html()),
            'says' => $as, 'gone' => 'Người đã rời website'],
        'review inbox, one opened' => ['rights' => $approve,
            'row' => fn (User $person) => wpnWaiting($person),
            'page' => fn (User $reader, mixed $post): string => wpnIn(fn () => Livewire::actingAs($reader)->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $post->ulid)->html()),
            'says' => $as, 'gone' => 'Người đã rời website'],
        'changes to review' => ['rights' => $approve,
            'row' => fn (User $person) => wpnChange($person),
            'page' => fn (User $reader): string => wpnIn(fn () => Livewire::actingAs($reader)->test(ReviewChanges::class)->html()),
            'says' => $as, 'gone' => 'người viết'],
        'returning a change' => ['rights' => $approve,
            'row' => fn (User $person) => wpnChange($person),
            'page' => fn (User $reader, mixed $post): string => wpnIn(fn () => Livewire::actingAs($reader)->test(ReviewChanges::class)->call('openChange', $post->ulid, 'return')->html()),
            'says' => fn (string $name): string => "Thay đổi trở lại cho {$name} sửa tiếp.", 'gone' => 'người viết'],
        'overview, waiting' => ['rights' => $approve,
            'row' => fn (User $person) => wpnWaiting($person),
            'page' => fn (User $reader): string => (string) test()->actingAs($reader)->get('http://a.test/admin')->assertOk()->getContent(),
            'says' => $as, 'gone' => 'Người đã rời website'],
        'editor, a change held' => ['rights' => ['entries.view', 'entries.edit.any'],
            'row' => fn (User $person) => wpnChange($person),
            'page' => fn (User $reader, mixed $post): string => wpnIn(fn () => Livewire::actingAs($reader)->test(Editor::class, ['ulid' => $post->ulid])->html()),
            'says' => fn (string $name): string => "Bài có thay đổi đang chờ duyệt ({$name},", 'gone' => 'Người đã rời website'],
        'editor, a change returned' => ['rights' => ['entries.view', 'entries.edit.any', 'entries.submit'],
            'row' => fn (User $person) => wpnChange($person, 'Thiếu giá'),
            'page' => fn (User $reader, mixed $post): string => wpnIn(fn () => Livewire::actingAs($reader)->test(Editor::class, ['ulid' => $post->ulid])->html()),
            'says' => fn (string $name): string => "Người duyệt trả lại thay đổi ({$name},", 'gone' => 'người duyệt'],
        'editor, who has the post' => ['rights' => ['entries.view', 'entries.edit.any', 'entries.submit', 'entries.review'],
            'row' => function (User $person): Entry {
                $post = wpnWaiting($person);
                DB::connection('pgsql_admin')->table('entries')->where('id', $post->id)->update(['assigned_to' => $person->id]);

                return $post;
            },
            'page' => fn (User $reader, mixed $post): string => wpnIn(fn () => Livewire::actingAs($reader)->test(Editor::class, ['ulid' => $post->ulid])->html()),
            'says' => fn (string $name): string => "Đang giao cho {$name}", 'gone' => 'Người đã rời website'],
        'search' => ['rights' => ['entries.view', 'entries.edit.any'],
            'row' => fn (User $person) => wpnIn(function () use ($person): Entry {
                ContentSection::query()->firstOrCreate(['key' => 'pages'], ['label' => 'Trang', 'entry_type' => 'page', 'permission_prefix' => 'entries', 'sort_order' => 0]);

                return wpnEntry('page', $person);
            }),
            'page' => function (User $reader): string {
                test()->actingAs($reader);

                return wpnIn(function () use ($reader): string {
                    $hits = [];
                    foreach (app(AdminSearch::class)->overview(SearchQuery::from('kiểm tên', null), $reader) as $group) {
                        foreach ($group->hits as $hit) {
                            $hits[] = $hit->toArray();
                        }
                    }

                    return json_encode($hits, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                });
            },
            'says' => $as, 'gone' => 'Người đã rời website'],
        'library, one file' => ['rights' => ['media.view'],
            'row' => fn (User $person) => wpnFile($person),
            'page' => fn (User $reader, mixed $file): string => wpnIn(fn () => Livewire::actingAs($reader)->test(Library::class)->call('openDetail', $file->ulid)->html()),
            'says' => $as, 'gone' => 'Người đã rời website'],
        'library, who uploaded' => ['rights' => ['media.view'],
            'row' => function (User $person): Media {
                wpnFile(wpnDoer());   // the filter is offered from two uploaders on

                return wpnFile($person);
            },
            'page' => fn (User $reader): string => wpnIn(fn () => Livewire::actingAs($reader)->test(Library::class)->set('tally', true)->html()),
            'says' => $as, 'gone' => 'Người đã rời website'],
        'choosing a picture' => ['rights' => ['catalog.view', 'catalog.manage', 'media.view'],
            'row' => fn (User $person) => wpnFile($person),
            'page' => fn (User $reader, mixed $file): string => wpnIn(fn () => Livewire::actingAs($reader)->test(ProductEditor::class)
                ->call('openImagePicker', 'gallery')->call('openPickerDetail', $file->ulid)->html()),
            'says' => $as, 'gone' => 'Người đã rời website'],
        'consent notice versions' => ['rights' => ['settings.manage'],
            'row' => function (User $person): void {
                $publisher = wpnMember('Người Xuất Bản', ['settings.manage']);
                wpnIn(fn () => Livewire::actingAs($publisher)->test(ConsentNoticeSettings::class)->set('text.vi.title', 'Tiêu đề mới')->call('publish')->assertHasNoErrors());
                DB::connection('pgsql_admin')->table('consent_notices')->where('site_id', 1)->update(['published_by' => $person->id]);
            },
            'page' => fn (User $reader): string => wpnIn(fn () => Livewire::actingAs($reader)->test(ConsentNoticeSettings::class)->html()),
            'says' => $as, 'gone' => 'Bản 2'],
        'last saved settings' => ['rights' => ['settings.manage'],
            'row' => function (User $person): void {
                wpnIn(fn () => app(SettingsRepository::class)->put('catalog', 'mode', ['value' => 'commerce']));
                DB::connection('pgsql_admin')->table('site_settings')->where('site_id', 1)->update(['updated_by' => $person->id]);
            },
            'page' => fn (User $reader): string => wpnIn(fn () => Livewire::actingAs($reader)->test(CatalogSettings::class)->html()),
            'says' => $as, 'gone' => 'Cập nhật lần cuối'],
    ];
}

dataset('website screens', array_combine(array_keys(wpnScreens()), array_map(fn (string $screen): array => [$screen], array_keys(wpnScreens()))));

it('names a member of the website by their name', function (string $screen): void {
    ['rights' => $rights, 'row' => $row, 'page' => $page, 'says' => $says] = wpnScreens()[$screen];
    $made = $row(wpnPerson('member'));

    expect($page(wpnMember('Người Đọc', $rights), $made))->toContain($says(WPN_NAME))->not->toContain(WPN_EMAIL);
})->with('website screens');

it('names the platform\'s staff by what they are, their name and e-mail nowhere on the page', function (string $screen): void {
    ['rights' => $rights, 'row' => $row, 'page' => $page, 'says' => $says] = wpnScreens()[$screen];
    $made = $row(wpnPerson('staff'));

    expect($page(wpnMember('Người Đọc', $rights), $made))->toContain($says('Nhân viên hỗ trợ'))
        ->not->toContain(WPN_NAME)->not->toContain(WPN_EMAIL);
})->with('website screens');

it('does not name a person with no role on this website, and says so in the screen\'s own words', function (string $screen, string $kind): void {
    ['rights' => $rights, 'row' => $row, 'page' => $page, 'says' => $says, 'gone' => $gone] = wpnScreens()[$screen];
    $made = $row(wpnPerson($kind));

    expect($page(wpnMember('Người Đọc', $rights), $made))->toContain($says($gone))
        ->not->toContain('Nhân viên hỗ trợ')->not->toContain(WPN_NAME)->not->toContain(WPN_EMAIL);
})->with('website screens')->with(['nobody', 'elsewhere']);

it('names who sent a post back on the writer\'s overview', function (string $kind, ?string $said): void {
    $writer = wpnMember('Người Viết', ['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit']);
    $doer = wpnDoer();
    $post = wpnIn(function () use ($writer, $doer): Entry {
        $post = wpnEntry('post', $writer);
        app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $writer, 'submit');
        app(ApplyEntryWorkflowTransition::class)->handle($post->fresh() ?? $post, 'vi', $doer, 'reject', 'Thiếu ảnh minh hoạ');

        return $post;
    });
    wpnMoved($post, wpnPerson($kind));

    $page = (string) $this->actingAs($writer)->get('http://a.test/admin')->assertOk()->assertSee('Thiếu ảnh minh hoạ')->getContent();
    expect($page)->not->toContain(WPN_EMAIL);
    $said === null
        ? expect($page)->toContain('Trả lại ')->not->toContain(WPN_NAME)->not->toContain('Nhân viên hỗ trợ')
        : expect($page)->toContain($said.' trả lại ');
    if ($kind === 'staff') {
        expect($page)->not->toContain(WPN_NAME);
    }
})->with([['member', WPN_NAME], ['staff', 'Nhân viên hỗ trợ'], ['nobody', null]]);

it('costs a flat number of queries, however many people the rows are by', function (string $screen): void {
    ['rights' => $rights, 'row' => $row, 'page' => $page, 'says' => $says] = wpnScreens()[$screen];
    $reader = wpnMember('Người Đọc', $rights);
    $add = function (string ...$kinds) use ($row): void {
        foreach ($kinds as $kind) {
            $row(wpnPerson($kind, 'Người '.Str::random(6), Str::lower(Str::random(10)).'@khach.test'));
        }
    };

    $add('member', 'staff');
    $page($reader, null);   // what one request caches for the next (languages, rights)
    $two = countQueries(fn () => $page($reader, null));
    $add('member', 'staff', 'nobody', 'member');
    $page($reader, null);   // giving somebody a role empties the cache of rights
    $html = '';
    $six = countQueries(function () use ($page, $reader, &$html): void {
        $html = $page($reader, null);
    });

    // more than the first two rows were on the page counted (an overview shows a few)
    expect(substr_count($html, 'Dòng kiểm tên'))->toBeGreaterThan(2)
        ->and($html)->toContain($says('Nhân viên hỗ trợ'))
        // the list of changes counts how many wait only once there are more than its first page of five
        ->and($six)->toBe($two + ($screen === 'changes to review' ? 1 : 0));
})->with(['list of pages', 'list of posts', 'review inbox', 'changes to review', 'overview, waiting', 'search']);

it('sorts and filters the list by author as the names it shows, keeping each person\'s own rows apart', function (string $type, string $section): void {
    $reader = wpnMember('Bình Đọc', ['entries.view']);
    $people = ['An Viết' => wpnPerson('member', 'An Viết', 'an@khach.test'), 'staff' => wpnPerson('staff', 'Âu Nền Tảng', 'au@nen-tang.test'),
        'gone' => wpnPerson('nobody', 'Ánh Cũ', 'anh@khach.test'), 'me' => $reader];
    $rows = wpnIn(function () use ($people, $type): array {
        ContentSection::query()->firstOrCreate(['key' => 'pages'], ['label' => 'Trang', 'entry_type' => 'page', 'permission_prefix' => 'entries', 'sort_order' => 0]);

        return array_map(fn (User $person): string => wpnEntry($type, $person)->ulid, $people);
    });

    wpnIn(function () use ($reader, $people, $rows, $section): void {
        $list = Livewire::actingAs($reader)->test(Index::class, ['section' => $section]);
        $facet = $list->viewData('facets')['creator'];
        expect($facet[0]['label'])->toBe(__('entries.f_mine', ['name' => 'Bình Đọc']))
            ->and(array_column($facet, 'label', 'value'))->toMatchArray([
                $people['An Viết']->ulid => 'An Viết', 'staff' => 'Nhân viên hỗ trợ', 'left' => 'Người đã rời website',
            ]);

        // filtered by the people nobody names, the row found is theirs
        $list->set('creatorF', ['left']);
        expect(collect($list->viewData('rows')->items())->map(fn (array $r): string => $r['entry']->ulid)->all())->toBe([$rows['gone']]);

        $list->set('creatorF', [])->call('setSort', 'creator');
        $shown = collect($list->viewData('rows')->items())->map(fn (array $r): string => $r['entry']->ulid)->all();
        $order = [$rows['An Viết'], $rows['me'], $rows['gone'], $rows['staff']];   // An, Bình, Người đã rời, Nhân viên
        expect($shown)->toBe($order);
    });
})->with(['posts' => ['post', 'posts'], 'pages' => ['page', 'pages']]);

it('finds a waiting post by the name the inbox shows, never by a name it does not show', function (): void {
    $reader = wpnMember('Người Đọc', ['entries.view', 'entries.review', 'entries.approve', 'entries.publish']);
    $byMember = wpnWaiting(wpnPerson('member', 'An Viết', 'an@khach.test'));
    $byStaff = wpnWaiting(wpnPerson('staff', 'Âu Nền Tảng', 'au@nen-tang.test'));
    $byGone = wpnWaiting(wpnPerson('nobody', 'Ánh Cũ', 'anh@khach.test'));

    wpnIn(function () use ($reader, $byMember, $byStaff, $byGone): void {
        $inbox = Livewire::actingAs($reader)->test(ReviewInbox::class)->set('tab', 'queue');
        $found = fn (string $name): array => array_column($inbox->set('search', $name)->viewData('rows'), 'ulid');

        expect($found('an viết'))->toBe([$byMember->ulid])
            ->and($found('nhân viên hỗ trợ'))->toBe([$byStaff->ulid])
            ->and($found('người đã rời'))->toBe([$byGone->ulid])
            ->and($found('âu nền tảng'))->toBe([])
            ->and($found('ánh cũ'))->toBe([]);
    });
});

it('offers the platform\'s staff as one line of «Người tạo», and everybody who left as another', function (string $type, string $section, bool $searching): void {
    $reader = wpnMember('Bình Đọc', ['entries.view']);
    $people = [
        'member' => wpnPerson('member', 'An Viết', 'an@khach.test'),
        'namesake' => wpnPerson('member', 'An Viết', 'an2@khach.test'),
        'staff' => wpnPerson('staff', 'Âu Nền Tảng', 'au@nen-tang.test'),
        'staff2' => wpnPerson('staff', 'Yên Nền Tảng', 'yen@nen-tang.test'),
        'gone' => wpnPerson('nobody', 'Ánh Cũ', 'anh@khach.test'),
        'elsewhere' => wpnPerson('elsewhere', 'Oanh Nơi Khác', 'oanh@khach.test'),
    ];
    $rows = wpnIn(function () use ($people, $type): array {
        ContentSection::query()->firstOrCreate(['key' => 'pages'], ['label' => 'Trang', 'entry_type' => 'page', 'permission_prefix' => 'entries', 'sort_order' => 0]);

        return array_map(fn (User $person): string => wpnEntry($type, $person)->ulid, $people);
    });

    wpnIn(function () use ($reader, $people, $rows, $section, $searching): void {
        $list = Livewire::actingAs($reader)->test(Index::class, ['section' => $section]);
        if ($searching) {
            $list->set('search', 'Dòng kiểm tên');
        }
        $found = function (array $chosen) use ($list, $rows): array {
            $list->set('creatorF', $chosen);
            $ulids = collect($list->viewData('rows')->items())->map(fn (array $r): string => $r['entry']->ulid)->all();

            return array_keys(array_intersect($rows, $ulids));
        };

        expect(array_map(fn (array $o): array => [$o['value'], $o['label'], $o['count']], $list->viewData('facets')['creator']))->toEqualCanonicalizing([
            [$reader->ulid, __('entries.f_mine', ['name' => 'Bình Đọc']), 0],
            [$people['member']->ulid, 'An Viết', 1], [$people['namesake']->ulid, 'An Viết', 1],
            ['staff', 'Nhân viên hỗ trợ', 2], ['left', 'Người đã rời website', 2],
        ]);
        foreach (['staff', 'staff2', 'gone', 'elsewhere'] as $who) {
            expect($list->html())->not->toContain($people[$who]->ulid)->not->toContain($people[$who]->name);
        }

        expect($found(['staff']))->toBe(['staff', 'staff2'])
            ->and($found(['left']))->toBe(['gone', 'elsewhere'])
            ->and($found(['staff', $people['member']->ulid]))->toBe(['member', 'staff', 'staff2'])
            ->and($found([$people['member']->ulid]))->toBe(['member'])
            // a value that is nobody's here finds nothing
            ->and($found(['support']))->toBe([])
            ->and($found([(string) Str::ulid()]))->toBe([]);

        // a link kept with one support account's own code opens as the line that account is in now
        expect($found([$people['staff2']->ulid]))->toBe(['staff', 'staff2']);
        $list->assertSet('creatorF', ['staff']);
    });
})->with([
    'posts' => ['post', 'posts', false], 'pages' => ['page', 'pages', false], 'posts searched' => ['post', 'posts', true],
]);

it('keeps the staff reader\'s own rows apart under «Của tôi», and in the staff\'s line too', function (string $type, string $section): void {
    $me = wpnPerson('staff', 'Âu Nền Tảng', 'au@nen-tang.test');
    $other = wpnPerson('staff', 'Yên Nền Tảng', 'yen@nen-tang.test');
    $rows = wpnIn(function () use ($me, $other, $type): array {
        ContentSection::query()->firstOrCreate(['key' => 'pages'], ['label' => 'Trang', 'entry_type' => 'page', 'permission_prefix' => 'entries', 'sort_order' => 0]);

        return ['me' => wpnEntry($type, $me)->ulid, 'other' => wpnEntry($type, $other)->ulid];
    });

    wpnIn(function () use ($me, $rows, $section): void {
        $list = Livewire::actingAs($me)->test(Index::class, ['section' => $section]);
        $found = fn (array $chosen): array => collect($list->set('creatorF', $chosen)->viewData('rows')->items())->map(fn (array $r): string => $r['entry']->ulid)->all();

        expect(array_column($list->viewData('facets')['creator'], 'count', 'value'))->toBe([$me->ulid => 1, 'staff' => 2])
            ->and($found([$me->ulid]))->toBe([$rows['me']])
            ->and($found(['staff']))->toEqualCanonicalizing(array_values($rows));
        $list->set('creatorF', [$me->ulid])->assertSet('creatorF', [$me->ulid]);
    });
})->with(['posts' => ['post', 'posts'], 'pages' => ['page', 'pages']]);
