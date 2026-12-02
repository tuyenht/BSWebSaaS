<?php

use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\BuilderClipboard;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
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
    $foreign = app(Tenancy::class)->enter(2, fn (): int => StorefrontCards::media('anh-site-hai')->id);
    app(Tenancy::class)->enter(1, function () use ($case, $foreign): void {
        $member = espMember();
        $kept = StorefrontCards::media('anh-con');
        $gone = StorefrontCards::media('anh-se-xoa');
        $deletedPage = espPage($member, [espCta('Trang cũ')], 'trang-cu');
        $block = match ($case) {
            'deleted picture' => ['type' => 'partners', 'props' => ['heading' => 'Đối tác', 'logos' => [['image_url' => $kept->id, 'name' => 'Còn'], ['image_url' => $gone->id, 'name' => 'Đã xóa']]]],
            'another website\'s picture' => ['type' => 'hero', 'props' => ['heading' => 'Bìa', 'image_url' => $foreign]],
            'a page deleted for good' => espCta('Liên hệ', ['button_label' => 'Xem', 'button_url_do' => ['k' => 'page', 'page' => $deletedPage->ulid]]),
        };
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Khối', 'block' => $block], now()->addDay());
        $gone->delete();
        $deletedPage->forceDelete();

        $c = espEditor($member, espPage($member, [espCta('A')], 'dich'));
        $c->call('pasteBlock')->assertHasNoErrors()->assertReturned(1)
            ->assertDispatched('bs-toast', text: 'Đã dán khối: Khối. Đã bỏ 1 ảnh, tệp hoặc liên kết trang không còn trên website.');

        $pasted = $c->get('blocks.1.props');
        match ($case) {
            'deleted picture' => expect(array_column($pasted['logos'], 'image_url'))->toBe([$kept->id, null]),
            'another website\'s picture' => expect($pasted['image_url'])->toBeNull(),
            'a page deleted for good' => expect($pasted['button_url_do'])->toBe(['k' => 'page']),
        };
        $c->call('save')->assertHasNoErrors();
    });
})->with(['deleted picture', 'another website\'s picture', 'a page deleted for good']);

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
