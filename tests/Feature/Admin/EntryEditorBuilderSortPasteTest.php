<?php

use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Categories\BandEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\BlockKinds;
use App\Modules\Admin\Support\Builder\BuilderClipboard;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Theme\Components\BlockReference;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\StorefrontCards;

/*
 * «Trình dựng» (board 27): «Bố cục» rows dragged to a new place (sortBlocks, one call, Up / Down still
 * there), «Sao chép khối» / «Dán khối đã sao chép» and the copy of a block's look (copyLook / pasteLook).
 * What is copied is kept on the server, per member and per website, for 24 hours (never in the browser);
 * a paste is checked as a save checks the block, and what is no longer on the website is left out with
 * a word saying so.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    config(['media.storage_enforce' => false]);
    StorefrontCards::pinMediaConfig();
    Cache::flush();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        'site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
});

/** A member who may edit pages, shared blocks and pictures; call inside a site's tenancy. */
function espMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any', 'media.view', 'media.upload', 'blocks.manage']): User
{
    $user = User::factory()->create();
    grantRole($user, 'esp-'.md5(implode(',', $permissions)), $permissions);

    return $user->fresh() ?? $user;
}

/** A draft page of the current site with $blocks. */
function espPage(User $by, array $blocks, string $slug = 'gioi-thieu'): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => $slug.'-'.strtolower((string) Str::ulid()), 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $entry->fresh() ?? $entry;
}

function espCta(string $heading, array $props = []): array
{
    return ['type' => 'cta', 'props' => ['heading' => $heading] + $props];
}

function espEditor(User $member, Entry $page): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
}

/** @return list<mixed> */
function espHeadings(Testable $c): array
{
    return array_map(fn (array $b): mixed => $b['props']['heading'] ?? $b['type'], $c->get('blocks'));
}

/** A document (PDF) in the current site's library, for a button that downloads it. */
function espDoc(string $key): Media
{
    return Media::query()->create([
        'collection' => 'library', 'slug' => 'ho-so', 'hash' => hash('sha256', $key),
        'storage_key' => $key, 'disk' => 'r2', 'mime' => 'application/pdf', 'size' => 2_516_582, 'original_filename' => 'Hồ sơ năng lực.pdf',
    ]);
}

/** A category of the current site with a list page, in a section («Tuyển dụng» under «Tin tức»). */
function espCategory(): Taxonomy
{
    $root = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin tức']));
    ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

    return app(CreateTaxonomy::class)->handle('post_cat', $root, new TaxonomyData(names: ['vi' => 'Tuyển dụng']));
}

function espBand(User $member, Taxonomy $category): Testable
{
    return Livewire::actingAs($member)->test(BandEditor::class, ['ulid' => $category->ulid, 'slot' => 'after_list']);
}

/** What a member is told when a block would make the page larger than a save takes. */
function espTooBig(): string
{
    return 'Trang chứa tối đa 256 KB nội dung nên chưa thêm được khối này. Xóa bớt khối hoặc rút gọn nội dung rồi thử lại.';
}

/** A published shared block of the current site. */
function espShared(string $name): ContentBlock
{
    $block = ContentBlock::query()->create(['key' => 'k-'.strtolower((string) Str::ulid()), 'name' => $name, 'region' => 'inline', 'status' => 'published']);
    ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [espCta('Gọi ngay')]]]);

    return $block;
}

it('moves a dragged block to where it was dropped, in one change the history records', function (int $from, int $to, array $order): void {
    app(Tenancy::class)->enter(1, function () use ($from, $to, $order): void {
        $member = espMember();
        $c = espEditor($member, espPage($member, [espCta('A'), espCta('B'), espCta('C'), espCta('D')]));
        $c->call('toggleBlock', $from);
        $v = $c->get('layoutVersion');

        $c->call('sortBlocks', $from, $to)->assertHasNoErrors();

        expect(espHeadings($c))->toBe($order)
            ->and($c->get('layoutVersion'))->toBe($v + 1)
            // the open form follows its block
            ->and($c->get('openBlock'))->toBe($to);
    });
})->with([
    'first to last' => [0, 3, ['B', 'C', 'D', 'A']],
    'last to first' => [3, 0, ['D', 'A', 'B', 'C']],
    'down one' => [1, 2, ['A', 'C', 'B', 'D']],
    'up two' => [3, 1, ['A', 'D', 'B', 'C']],
]);

it('changes nothing for a drop it cannot place', function (mixed $from, mixed $to): void {
    app(Tenancy::class)->enter(1, function () use ($from, $to): void {
        $member = espMember();
        $c = espEditor($member, espPage($member, [espCta('A'), espCta('B'), espCta('C')]));
        $v = $c->get('layoutVersion');

        $c->call('sortBlocks', $from, $to);

        expect(espHeadings($c))->toBe(['A', 'B', 'C'])
            ->and($c->get('layoutVersion'))->toBe($v);
    });
})->with([
    'a place past the end' => [0, 3],
    'a place before the start' => [1, -1],
    'a block that is not there' => [5, 0],
    'a negative block' => [-1, 0],
    'the same place' => [1, 1],
    'text for a place' => [0, '2'],
    'a number with a fraction' => [0, 1.5],
    'nothing' => [null, 1],
]);

it('keeps the other blocks\' open form in step when one is dragged past it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $c = espEditor($member, espPage($member, [espCta('A'), espCta('B'), espCta('C')]));
        $c->call('toggleBlock', 1)->call('sortBlocks', 0, 2);

        expect(espHeadings($c))->toBe(['B', 'C', 'A'])
            ->and($c->get('openBlock'))->toBe(0);
    });
});

it('copies a block to the server, for this member on this website, and pastes it on another page at the end, chosen', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $picture = StorefrontCards::media('anh-sao-chep');
        $first = espEditor($member, espPage($member, [espCta('A'), ['type' => 'hero', 'props' => ['heading' => 'Chào mừng', 'image_url' => $picture->id, 'scheme' => 'dark', 'bg' => 'scheme']]]));
        expect($first->get('hasClip'))->toBeFalse();

        $first->call('copyBlock', 1)->assertHasNoErrors()
            ->assertDispatched('bs-toast', text: 'Đã sao chép “Hero / Banner” — mở trang khác và bấm “Dán khối”');
        expect($first->get('hasClip'))->toBeTrue()
            ->and($first->get('clipName'))->toBe('Hero / Banner')
            // kept on the server under the member and the website, never sent to the browser to keep
            ->and(Cache::get('builder-clip:1:'.$member->id))->toMatchArray(['name' => 'Hero / Banner', 'block' => ['type' => 'hero', 'props' => ['heading' => 'Chào mừng', 'image_url' => $picture->id, 'scheme' => 'dark', 'bg' => 'scheme']]]);

        $other = espEditor($member, espPage($member, [espCta('X'), espCta('Y')], 'trang-khac'));
        expect($other->get('hasClip'))->toBeTrue()
            ->and($other->get('clipName'))->toBe('Hero / Banner');
        $v = $other->get('layoutVersion');

        $other->call('pasteBlock')->assertHasNoErrors()->assertReturned(2)
            ->assertDispatched('bs-toast', text: 'Đã dán khối: Hero / Banner');
        expect($other->get('blocks.2'))->toEqual(['type' => 'hero', 'props' => ['heading' => 'Chào mừng', 'image_url' => $picture->id, 'scheme' => 'dark', 'bg' => 'scheme']])
            ->and($other->get('openBlock'))->toBe(2)
            ->and($other->get('layoutVersion'))->toBe($v + 1);
        // the page saves with it, as a block added by hand
        $other->call('save')->assertHasNoErrors();
    });
});

it('shows «Dán khối đã sao chép» only while something is copied', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $page = espPage($member, [espCta('A')]);
        Livewire::actingAs($member)->withQueryParams(['builder' => '1'])->test(Editor::class, ['ulid' => $page->ulid])
            ->assertDontSeeHtml('data-pb-paste');

        espEditor($member, $page)->call('copyBlock', 0);
        Livewire::actingAs($member)->withQueryParams(['builder' => '1'])->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSeeHtml('data-pb-paste')
            ->assertSee('Dán khối đã sao chép')
            ->assertSee('Kêu gọi (CTA)');
    });
});

it('pastes nothing another member copied, nor what the same member copied on another website', function (): void {
    [$member, $other] = app(Tenancy::class)->enter(1, function (): array {
        $member = espMember();
        espEditor($member, espPage($member, [espCta('Của tôi')]))->call('copyBlock', 0);

        return [$member, espMember()];
    });

    // another member of the same website
    app(Tenancy::class)->enter(1, function () use ($other): void {
        $c = espEditor($other, espPage($other, [espCta('A')], 'cua-nguoi-khac'));
        expect($c->get('hasClip'))->toBeFalse();
        $c->call('pasteBlock')->assertReturned(null)->assertHasErrors('blocks');
        expect(espHeadings($c))->toBe(['A']);
    });

    // the same member on another website
    app(Tenancy::class)->enter(2, function () use ($member): void {
        grantRole($member, 'esp-site2', ['entries.view', 'entries.create', 'entries.edit.any', 'media.view']);
        $c = espEditor($member, espPage($member, [espCta('B')], 'site-hai'));
        expect($c->get('hasClip'))->toBeFalse();
        $c->call('pasteBlock')->assertReturned(null)->assertHasErrors('blocks');
        expect(espHeadings($c))->toBe(['B']);
    });
});

it('forgets a copy after 24 hours', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $page = espPage($member, [espCta('A')]);
        espEditor($member, $page)->call('copyBlock', 0);

        $this->travel(23)->hours();
        expect(espEditor($member, $page)->get('hasClip'))->toBeTrue();

        $this->travel(61)->minutes();
        $c = espEditor($member, $page);
        expect($c->get('hasClip'))->toBeFalse();
        $c->call('pasteBlock')->assertReturned(null)->assertHasErrors(['blocks' => 'Chưa có khối nào được sao chép, hoặc bản chép đã quá 24 giờ. Chọn một khối rồi bấm “Sao chép khối”.']);
        expect(espHeadings($c))->toBe(['A']);
    });
});

it('leaves out a picture or a file no longer on the website, and says so', function (string $case): void {
    [$foreign, $foreignDoc] = app(Tenancy::class)->enter(2, fn (): array => [StorefrontCards::media('anh-site-hai')->id, espDoc('b/library/ho-so-bbbbbbbbbbbb.pdf')->ulid]);
    app(Tenancy::class)->enter(1, function () use ($case, $foreign, $foreignDoc): void {
        $member = espMember();
        $kept = StorefrontCards::media('anh-con');
        $gone = StorefrontCards::media('anh-se-xoa');
        $deletedPage = espPage($member, [espCta('Trang cũ')], 'trang-cu');
        $deletedDoc = espDoc('a/library/ho-so-cu-aaaaaaaaaaaa.pdf');
        $block = match ($case) {
            'deleted picture' => ['type' => 'partners', 'props' => ['heading' => 'Đối tác', 'logos' => [['image_url' => $kept->id, 'name' => 'Còn'], ['image_url' => $gone->id, 'name' => 'Đã xóa']]]],
            'another website\'s picture' => ['type' => 'hero', 'props' => ['heading' => 'Bìa', 'image_url' => $foreign]],
            'a page deleted for good' => espCta('Liên hệ', ['button_label' => 'Xem', 'button_url_do' => ['k' => 'page', 'page' => $deletedPage->ulid]]),
            'another website\'s file' => espCta('Tải về', ['button_label' => 'Tải hồ sơ', 'button_url_do' => ['k' => 'file', 'media' => $foreignDoc]]),
            'a file deleted for good' => espCta('Tải về', ['button_label' => 'Tải hồ sơ', 'button_url_do' => ['k' => 'file', 'file' => $deletedDoc->storage_key]]),
        };
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Khối', 'block' => $block], now()->addDay());
        $gone->delete();
        $deletedPage->forceDelete();
        $deletedDoc->forceDelete();

        $c = espEditor($member, espPage($member, [espCta('A')], 'dich'));
        $c->call('pasteBlock')->assertHasNoErrors()->assertReturned(1)
            ->assertDispatched('bs-toast', text: 'Đã dán khối: Khối. Đã bỏ 1 ảnh, tệp hoặc liên kết trang không còn trên website.');

        $pasted = $c->get('blocks.1.props');
        match ($case) {
            'deleted picture' => expect(array_column($pasted['logos'], 'image_url'))->toBe([$kept->id, null]),
            'another website\'s picture' => expect($pasted['image_url'])->toBeNull(),
            'a page deleted for good', 'another website\'s file', 'a file deleted for good' => expect($pasted['button_url_do'])->toBe(['k' => 'page']),
        };
        $c->call('save')->assertHasNoErrors();
    });
})->with(['deleted picture', 'another website\'s picture', 'a page deleted for good', 'another website\'s file', 'a file deleted for good']);

it('keeps a file of the website\'s Trash on a pasted button, as a save keeps it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $doc = espDoc('a/library/ho-so-thung-aaaaaaaaaaaa.pdf');
        $action = ['k' => 'file', 'media' => $doc->ulid];
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Khối', 'block' => espCta('Tải về', ['button_label' => 'Tải hồ sơ', 'button_url_do' => $action])], now()->addDay());
        $doc->delete();

        $c = espEditor($member, espPage($member, [espCta('A')], 'dich'));
        $c->call('pasteBlock')->assertReturned(1)->assertDispatched('bs-toast', text: 'Đã dán khối: Khối');

        expect($c->get('blocks.1.props.button_url_do'))->toBe($action);
    });
});

it('places a copied shared block of this website, and refuses one deleted or of another website', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => ContentBlock::query()->create(['key' => 'khac', 'name' => 'Khối site khác', 'region' => 'inline', 'status' => 'published'])->ulid);
    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        $member = espMember();
        $shared = espShared('Giờ mở cửa');
        $page = espPage($member, [espCta('A'), ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $shared->ulid]]]);
        espEditor($member, $page)->call('copyBlock', 1)->assertHasNoErrors();
        expect(Cache::get('builder-clip:1:'.$member->id)['name'])->toBe('Giờ mở cửa');

        $c = espEditor($member, espPage($member, [espCta('B')], 'dich'));
        $c->call('pasteBlock')->assertHasNoErrors()->assertReturned(1);
        expect($c->get('blocks.1'))->toBe(['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $shared->ulid]]);

        foreach ([$foreign, (string) Str::ulid()] as $ulid) {
            Cache::put('builder-clip:1:'.$member->id, ['name' => 'Khối', 'block' => ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $ulid]]], now()->addDay());
            $d = espEditor($member, espPage($member, [espCta('C')], 'dich2'));
            $d->call('pasteBlock')->assertReturned(null)
                ->assertHasErrors(['blocks' => 'Khối dùng chung đã sao chép không còn trên website nên không dán được.']);
            expect(espHeadings($d))->toBe(['C']);
        }
    });
});

it('refuses a copy whose kind the website does not have, or that a save would refuse', function (array $block): void {
    app(Tenancy::class)->enter(1, function () use ($block): void {
        $member = espMember();
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Khối', 'block' => $block], now()->addDay());
        $c = espEditor($member, espPage($member, [espCta('A')]));
        $v = $c->get('layoutVersion');

        $c->call('pasteBlock')->assertReturned(null)->assertHasErrors('blocks');

        expect(espHeadings($c))->toBe(['A'])
            ->and($c->get('layoutVersion'))->toBe($v);
    });
})->with([
    'a kind that does not exist' => [['type' => 'khong_co', 'props' => []]],
    'a kind only a slot takes' => [['type' => 'consult', 'props' => []]],
    'an unsafe link' => [espCta('X', ['button_url_do' => ['k' => 'url', 'url' => 'javascript:alert(1)']])],
    'a picture given as an address' => [['type' => 'hero', 'props' => ['image_url' => 'https://evil.test/a.png']]],
    'props that are not a list of fields' => [['type' => 'cta', 'props' => 'x']],
]);

it('treats a copy it cannot read as nothing copied', function (mixed $stored): void {
    app(Tenancy::class)->enter(1, function () use ($stored): void {
        $member = espMember();
        Cache::put('builder-clip:1:'.$member->id, $stored, now()->addDay());
        $c = espEditor($member, espPage($member, [espCta('A')]));

        expect($c->get('hasClip'))->toBeFalse();
        $c->call('pasteBlock')->assertReturned(null)->assertHasErrors('blocks');
        expect(espHeadings($c))->toBe(['A']);
    });
})->with([
    'text' => ['{"type":"cta"}'],
    'no block' => [['name' => 'x']],
    'a block with no kind' => [['name' => 'x', 'block' => ['props' => []]]],
]);

it('refuses a paste on a page that holds the most blocks, or the most shared blocks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $source = espPage($member, [espCta('A'), ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => espShared('Chân trang')->ulid]]]);
        espEditor($member, $source)->call('copyBlock', 0);

        $full = espEditor($member, espPage($member, array_map(fn (int $i): array => espCta('Khối '.$i), range(1, ValidPageJson::MAX_BLOCKS)), 'day'));
        $full->call('pasteBlock')->assertReturned(null)
            ->assertHasErrors(['blocks' => 'Trang chứa tối đa 100 khối nên chưa thêm được. Xóa bớt khối rồi thử lại.']);
        expect($full->get('blocks'))->toHaveCount(ValidPageJson::MAX_BLOCKS);

        espEditor($member, $source)->call('copyBlock', 1);
        $refs = array_map(fn (int $i): array => ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => espShared('Dùng chung '.$i)->ulid]], range(1, BlockReference::LIST_MAX));
        $many = espEditor($member, espPage($member, $refs, 'nhieu'));
        $many->call('pasteBlock')->assertReturned(null)
            ->assertHasErrors(['blocks' => 'Nội dung có quá nhiều khối dùng chung (tối đa 20).']);
        expect($many->get('blocks'))->toHaveCount(BlockReference::LIST_MAX);
    });
});

it('pastes onto written text as a block added there: the text becomes the first block', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        espEditor($member, espPage($member, [espCta('A')]))->call('copyBlock', 0);
        $c = espEditor($member, espPage($member, [['type' => 'richtext_html', 'props' => ['html' => '<p>Bài viết</p>']]], 'van-ban'));
        expect($c->get('prose'))->toBeTrue();

        $c->call('pasteBlock')->assertReturned(1);

        expect($c->get('prose'))->toBeFalse()
            ->and(array_column($c->get('blocks'), 'type'))->toBe(['richtext_html', 'cta']);
    });
});

it('gives a pasted anchor a number when the page already uses it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        espEditor($member, espPage($member, [espCta('A', ['anchor_id' => 'lien-he'])]))->call('copyBlock', 0);
        $c = espEditor($member, espPage($member, [espCta('B', ['anchor_id' => 'lien-he'])], 'dich'));

        $c->call('pasteBlock')->assertReturned(1);

        expect($c->get('blocks.1.props.anchor_id'))->toBe('lien-he-2');
    });
});

it('refuses a shared block pasted into a shared block\'s own layout, as its save does', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $shared = espShared('Khối chung');
        espEditor($member, espPage($member, [['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => espShared('Khác')->ulid]], espCta('Thường')]))->call('copyBlock', 0);

        $c = Livewire::actingAs($member)->test(BlockEditor::class, ['ulid' => $shared->ulid]);
        $before = $c->get('blocks');
        $c->call('pasteBlock')->assertReturned(null)->assertHasErrors('blocks');
        expect($c->get('blocks'))->toBe($before);

        // an ordinary block goes in
        espEditor($member, espPage($member, [espCta('Thường')], 'nguon'))->call('copyBlock', 0);
        $c->call('pasteBlock')->assertHasNoErrors()->assertReturned(count($before));
    });
});

it('lets no member without the right to edit sort, copy or paste', function (string $method, array $args): void {
    app(Tenancy::class)->enter(1, function () use ($method, $args): void {
        $owner = espMember();
        $page = espPage($owner, [espCta('A'), espCta('B')]);
        $viewer = espMember(['entries.view', 'entries.edit.any']);
        Cache::put('builder-clip:1:'.$viewer->id, ['name' => 'Khối', 'block' => espCta('C')], now()->addDay());
        Cache::put('builder-style-clip:1:'.$viewer->id, ['scheme' => 'dark'], now()->addDay());
        $c = Livewire::actingAs($viewer)->test(Editor::class, ['ulid' => $page->ulid]);
        // the right to edit taken away while the editor is open
        Role::findByName('esp-'.md5('entries.view,entries.edit.any'))->syncPermissions(['entries.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $c->call($method, ...$args)->assertForbidden();
        // nothing copied over what was kept
        expect(Cache::get('builder-clip:1:'.$viewer->id))->toBe(['name' => 'Khối', 'block' => espCta('C')])
            ->and(Cache::get('builder-style-clip:1:'.$viewer->id))->toBe(['scheme' => 'dark']);
    });
})->with([
    'sortBlocks' => ['sortBlocks', [0, 1]],
    'copyBlock' => ['copyBlock', [0]],
    'pasteBlock' => ['pasteBlock', []],
    'copyLook' => ['copyLook', [0]],
    'pasteLook' => ['pasteLook', [1]],
]);

it('never lets the browser say something is copied', function (string $prop): void {
    app(Tenancy::class)->enter(1, function () use ($prop): void {
        $member = espMember();
        espEditor($member, espPage($member, [espCta('A')]))->set($prop, $prop === 'hasClip' ? true : 'Khối giả');
    });
})->with(['hasClip', 'clipName'])->throws(Exception::class);

it('copies a block\'s look and pastes it on another block, the twelve look settings and nothing else', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $photo = StorefrontCards::media('anh-nen');
        $look = ['scheme' => 'dark', 'bg' => 'image', 'bg_image' => $photo->id, 'overlay' => '75', 'spacing_top' => 'l', 'spacing_bottom' => 's', 'width' => 'narrow', 'align' => 'center', 'corner' => 'soft', 'shadow' => 'soft', 'hide_on' => 'mobile', 'motion' => 'fade'];
        $c = espEditor($member, espPage($member, [
            espCta('Nguồn', $look + ['anchor_id' => 'nguon', 'extra_style' => ['pattern-cross'], 'text' => 'Chữ riêng']),
            espCta('Đích', ['width' => 'full', 'text' => 'Giữ nguyên', 'anchor_id' => 'dich']),
        ]));

        $c->call('copyLook', 0)->assertDispatched('bs-toast', text: 'Đã chép trình bày — chọn khối khác rồi bấm Dán');
        expect(Cache::get('builder-style-clip:1:'.$member->id))->toBe($look);
        $v = $c->get('layoutVersion');

        $c->call('pasteLook', 1)->assertHasNoErrors()->assertDispatched('bs-toast', text: 'Đã dán trình bày');

        expect($c->get('blocks.1.props'))->toEqual(['heading' => 'Đích', 'text' => 'Giữ nguyên', 'anchor_id' => 'dich'] + $look)
            ->and($c->get('layoutVersion'))->toBe($v + 1);
        $c->call('save')->assertHasNoErrors();
    });
});

it('takes from a pasted look only the twelve look settings, each with a value the panel offers', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): int => StorefrontCards::media('nen-site-hai')->id);
    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        $member = espMember();
        Cache::put('builder-style-clip:1:'.$member->id, [
            'scheme' => 'brand', 'width' => 'rat-rong', 'motion' => ['fade'], 'bg' => 'image', 'bg_image' => $foreign,
            'heading' => 'Chữ lạ', 'anchor_id' => 'chen', 'extra_style' => ['pattern-cross'], 'button_url' => 'javascript:alert(1)', 'ink' => 'light',
        ], now()->addDay());
        $c = espEditor($member, espPage($member, [espCta('A', ['width' => 'full', 'corner' => 'soft'])]));

        $c->call('pasteLook', 0)->assertHasNoErrors();

        // the panel's values only; the others go back to the block's own (as the board's paste: defaults then
        // the copy); a background photo of no library of this website is left out
        expect($c->get('blocks.0.props'))->toEqual(['heading' => 'A', 'scheme' => 'brand', 'bg' => 'scheme']);
    });
});

it('pastes a look only where the block takes it, never on a shared block', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $ref = ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => espShared('Chung')->ulid]];
        $c = espEditor($member, espPage($member, [espCta('A', ['scheme' => 'dark', 'bg' => 'scheme']), $ref]));
        $c->call('copyLook', 0);
        $v = $c->get('layoutVersion');

        $c->call('pasteLook', 1)->call('pasteLook', 7)->call('copyLook', 1);

        expect($c->get('blocks.1'))->toBe($ref)
            ->and($c->get('layoutVersion'))->toBe($v)
            ->and(Cache::get('builder-style-clip:1:'.$member->id))->toBe(['scheme' => 'dark', 'bg' => 'scheme']);
    });
});

it('says so when no look was copied', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $c = espEditor($member, espPage($member, [espCta('A', ['width' => 'full'])]));

        $c->call('pasteLook', 0)->assertHasErrors(['blocks' => 'Chưa có trình bày nào được chép. Chọn một khối rồi chép trình bày của nó trước.']);

        expect($c->get('blocks.0.props'))->toEqual(['heading' => 'A', 'width' => 'full']);
    });
});

it('keys each copy by the website and the member the server knows, never by what the browser sends', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $this->actingAs($member);
        $clip = app(BuilderClipboard::class);

        expect($clip->key(BuilderClipboard::BLOCK))->toBe('builder-clip:1:'.$member->id)
            ->and($clip->key(BuilderClipboard::LOOK))->toBe('builder-style-clip:1:'.$member->id);
    });
    app(Tenancy::class)->enter(1, function (): void {
        auth()->logout();
        expect(app(BuilderClipboard::class)->key(BuilderClipboard::BLOCK))->toBeNull();
    });
});

it('keeps the copy out of the browser: nothing in the page writes it to the browser\'s storage', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $page = espPage($member, [espCta('Nội dung bí mật')]);
        $open = fn (): string => Livewire::actingAs($member)->withQueryParams(['builder' => '1'])->test(Editor::class, ['ulid' => $page->ulid])->html();
        $before = $open();
        espEditor($member, $page)->call('copyBlock', 0)->call('copyLook', 0);

        $html = $open();

        // the page's own uses of the browser's storage (the editor's draft of the text, the theme) are the
        // same with a copy as without; the copy itself is shown by name only, never as data to keep
        expect(substr_count($html, 'localStorage'))->toBe(substr_count($before, 'localStorage'))
            ->and(substr_count($html, 'sessionStorage'))->toBe(substr_count($before, 'sessionStorage'))
            ->and($html)->toContain('data-pb-paste')
            ->and($html)->not->toContain('builder-clip')
            ->and((string) file_get_contents(resource_path('js/admin-builder.js')))->not->toMatch('/(local|session)Storage[^\n]*(clip|paste|copy)/i');
    });
});

it('pastes only a kind «Thêm khối» offers on the screen: a formatted-text block is refused on a page, a shared block and a band', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember(['entries.view', 'entries.create', 'entries.edit.any', 'media.view', 'blocks.manage', 'taxonomies.manage']);
        $text = ['type' => 'richtext_html', 'props' => ['html' => '<p>Văn bản</p>']];
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Văn bản', 'block' => $text], now()->addDay());
        $why = 'Khối "'.BlockKinds::of('richtext_html')['label'].'" không được hỗ trợ.';

        $page = espEditor($member, espPage($member, [espCta('A')]));
        $v = $page->get('layoutVersion');
        $page->call('pasteBlock')->assertReturned(null)->assertHasErrors(['blocks' => $why]);
        expect(espHeadings($page))->toBe(['A'])
            ->and($page->get('layoutVersion'))->toBe($v);

        $shared = Livewire::actingAs($member)->test(BlockEditor::class, ['ulid' => espShared('Chung')->ulid]);
        $before = $shared->get('blocks');
        $shared->call('pasteBlock')->assertReturned(null)->assertHasErrors(['blocks' => $why]);
        expect($shared->get('blocks'))->toBe($before);

        $band = espBand($member, espCategory());
        $band->call('pasteBlock')->assertReturned(null)->assertHasErrors(['blocks' => $why]);
        expect($band->get('blocks'))->toBe([]);

        // a shared block goes on a page but not in a band, whose «Thêm khối» has none
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Chung', 'block' => ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => espShared('Chân trang')->ulid]]], now()->addDay());
        $band->call('pasteBlock')->assertReturned(null)
            ->assertHasErrors(['blocks' => 'Khối "'.BlockKinds::of(BlockReference::TYPE)['label'].'" không được hỗ trợ.']);
        $page->call('pasteBlock')->assertReturned(1);
    });
});

it('refuses to copy a kind «Thêm khối» does not offer, so nothing is kept that could never be pasted', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        $c = espEditor($member, espPage($member, [espCta('A'), ['type' => 'richtext_html', 'props' => ['html' => '<p>Bài viết</p>']]], 'van-ban'));

        $c->call('copyBlock', 1)
            ->assertHasErrors(['blocks' => 'Chưa sao chép được khối «'.BlockKinds::of('richtext_html')['label'].'» vì «Thêm Khối» không có loại này. Hãy chép chữ trong khối rồi dán vào một khối mới.'])
            ->assertNotDispatched('bs-toast');
        expect($c->get('hasClip'))->toBeFalse()
            ->and(Cache::has('builder-clip:1:'.$member->id))->toBeFalse();
    });
});

it('pastes a copied block into a category\'s band at the end, its form open, for the band\'s save', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember(['entries.view', 'taxonomies.manage']);
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Kêu gọi', 'block' => espCta('Ứng tuyển ngay')], now()->addDay());
        $band = espBand($member, espCategory());
        $v = $band->get('layoutVersion');

        $band->call('pasteBlock')->assertHasNoErrors()->assertReturned(0)
            ->assertDispatched('bs-toast', text: 'Đã dán khối: Kêu gọi')
            ->assertSet('openBlock', 0);

        expect($band->get('blocks'))->toBe([espCta('Ứng tuyển ngay')])
            ->and($band->get('layoutVersion'))->toBe($v + 1);
        $band->call('save')->assertHasNoErrors();
    });
});

it('refuses a paste or a copy of a block when the whole page would be larger than a save takes', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember(['entries.view', 'entries.create', 'entries.edit.any', 'media.view', 'blocks.manage', 'taxonomies.manage']);
        // each block alone is well under the ceiling (256 KB); any two together are over it
        $big = fn (string $heading): array => espCta($heading.' '.str_repeat('x', 150_000));
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Khối lớn', 'block' => $big('Dán')], now()->addDay());

        $page = espEditor($member, espPage($member, [$big('Có sẵn')]));
        $v = $page->get('layoutVersion');
        $page->call('pasteBlock')->assertReturned(null)->assertHasErrors(['blocks' => espTooBig()]);
        $page->call('duplicateBlock', 0)->assertReturned(null)->assertHasErrors(['blocks' => espTooBig()]);
        expect($page->get('blocks'))->toHaveCount(1)
            ->and($page->get('layoutVersion'))->toBe($v);

        // a written body counts as the block it becomes
        $prose = espEditor($member, espPage($member, [['type' => 'richtext_html', 'props' => ['html' => '<p>'.str_repeat('ý', 99_000).'</p>']]], 'van-ban'));
        $prose->call('pasteBlock')->assertReturned(null)->assertHasErrors(['blocks' => espTooBig()]);
        expect($prose->get('prose'))->toBeTrue();

        // in a shared block's own layout and in a band: the first goes in, the second is refused
        $shared = Livewire::actingAs($member)->test(BlockEditor::class, ['ulid' => espShared('Chung')->ulid]);
        $shared->call('pasteBlock')->assertReturned(1);
        $shared->call('pasteBlock')->assertReturned(null)->assertHasErrors(['blocks' => espTooBig()]);
        expect($shared->get('blocks'))->toHaveCount(2);
        $band = espBand($member, espCategory());
        $band->call('pasteBlock')->assertReturned(0);
        $band->call('pasteBlock')->assertReturned(null)->assertHasErrors(['blocks' => espTooBig()]);
        expect($band->get('blocks'))->toHaveCount(1);

        // under the ceiling a copy still goes in
        $small = espEditor($member, espPage($member, [espCta('Nhỏ')], 'nho'));
        $small->call('pasteBlock')->assertHasNoErrors()->assertReturned(1);
        $small->call('duplicateBlock', 0)->assertHasNoErrors()->assertReturned(1);
    });
});

it('copies nothing a save would refuse as it is, and says why', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = espMember();
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Trước', 'block' => espCta('Trước')], now()->addDay());
        $c = espEditor($member, espPage($member, [espCta('A'), ['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ</p>']]]));
        $c->set('blocks.1.props.html', '<p>Chữ</p><img src="https://anh-ngoai.test/a.png" alt="Ngoài">');

        $c->call('copyBlock', 1)
            ->assertHasErrors(['blocks' => 'Có 1 ảnh không nằm trong thư viện ảnh của website nên không lưu được. Xoá ảnh đó rồi chèn lại bằng nút Chèn ảnh (chọn từ thư viện, hoặc dán đường dẫn để lưu một bản vào thư viện).'])
            ->assertNotDispatched('bs-toast');

        // what was copied before is kept
        expect(Cache::get('builder-clip:1:'.$member->id))->toBe(['name' => 'Trước', 'block' => espCta('Trước')]);
    });
});

it('lets no member without the right to edit a shared block or a category sort, copy or paste there', function (string $screen, string $method, array $args): void {
    app(Tenancy::class)->enter(1, function () use ($screen, $method, $args): void {
        $rights = $screen === 'shared block' ? ['entries.view', 'blocks.manage'] : ['entries.view', 'taxonomies.manage'];
        $member = espMember($rights);
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Khối', 'block' => espCta('C')], now()->addDay());
        Cache::put('builder-style-clip:1:'.$member->id, ['scheme' => 'dark'], now()->addDay());
        if ($screen === 'shared block') {
            $c = Livewire::actingAs($member)->test(BlockEditor::class, ['ulid' => espShared('Chung')->ulid]);
            // the right to edit shared blocks taken away while the screen is open
            Role::findByName('esp-'.md5(implode(',', $rights)))->syncPermissions(['entries.view']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        } else {
            $c = espBand($member, espCategory());
            // still a manager of categories, now only of another one: this category is no longer theirs
            $other = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Khác']));
            MemberCategoryScope::query()->create(['user_id' => $member->id, 'taxonomy_id' => $other->id]);
            app(CategoryScopes::class)->forget();
        }

        $c->call($method, ...$args)->assertForbidden();

        expect(Cache::get('builder-clip:1:'.$member->id))->toBe(['name' => 'Khối', 'block' => espCta('C')])
            ->and(Cache::get('builder-style-clip:1:'.$member->id))->toBe(['scheme' => 'dark']);
    });
})->with(['shared block', 'category band'])->with([
    'sortBlocks' => ['sortBlocks', [0, 1]],
    'copyBlock' => ['copyBlock', [0]],
    'pasteBlock' => ['pasteBlock', []],
    'copyLook' => ['copyLook', [0]],
    'pasteLook' => ['pasteLook', [0]],
]);
