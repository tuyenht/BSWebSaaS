<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\Locales;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Theme\Components\BlockReference;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\StorefrontCards;

/*
 * «Trình dựng» (board 27) puts blocks where they are chosen on the page: «Chèn khối vào đây» between
 * two blocks and «Thêm khối vào cuối trang» open «Chọn khối để chèn», whose empty blocks, shared
 * blocks and ready-made blocks go at that place; «Nhân bản» puts a copy right after a block. A page
 * holds at most ValidPageJson::MAX_BLOCKS blocks and BlockReference::LIST_MAX shared ones; every one
 * of these calls needs the right to edit. Nothing is saved until the page is.
 */

const EBB_EDITOR = ['entries.view', 'entries.create', 'entries.edit.any', 'blocks.manage', 'media.view', 'media.upload'];

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    config(['media.storage_enforce' => false]);
    StorefrontCards::pinMediaConfig();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        'site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
});

/** A member of site 1 with the page editor's rights (role `ebb-editor`); call inside site 1's tenancy. */
function ebbMember(): User
{
    $user = User::factory()->create();
    grantRole($user, 'ebb-editor', EBB_EDITOR);

    return $user->fresh() ?? $user;
}

/** A draft page of site 1 with $blocks. */
function ebbPage(User $by, array $blocks): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $entry->fresh() ?? $entry;
}

function ebbCta(string $heading): array
{
    return ['type' => 'cta', 'props' => ['heading' => $heading]];
}

/** The headings of the layout being edited, in order (null for a block without one). */
function ebbHeadings(Testable $c): array
{
    return array_map(fn (array $b): mixed => $b['props']['heading'] ?? null, $c->get('blocks'));
}

/** A published shared block of site 1. */
function ebbShared(string $key, string $name): ContentBlock
{
    $block = ContentBlock::query()->create(['key' => $key, 'name' => $name, 'region' => 'inline', 'status' => 'published']);
    ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [ebbCta('Gọi ngay')]]]);

    return $block;
}

/** The first ready-made block whose blocks need no picture, and the first that needs some. */
function ebbPresets(): array
{
    $library = app(PageTemplateLibrary::class);
    $plain = $pictured = null;
    foreach ($library->presets() as $card) {
        $preset = $library->preset($card['key']);
        $needs = TemplateMedia::slotsIn($preset['blocks'] ?? []) !== [];
        $plain ??= $needs ? null : $preset;
        $pictured ??= $needs ? $preset : null;
    }
    expect($plain)->not->toBeNull('no ready-made block without pictures')
        ->and($pictured)->not->toBeNull('no ready-made block with pictures');

    return [$plain, $pictured];
}

it('adds a block at the place chosen on the page, or at the end for anything else', function (mixed $at, array $expected, int $open): void {
    app(Tenancy::class)->enter(1, function () use ($at, $expected, $open): void {
        $member = ebbMember();
        $page = ebbPage($member, [ebbCta('A'), ebbCta('B')]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('addBlock', 'hero', $at)
            ->assertHasNoErrors()
            ->assertReturned($open)
            ->assertSet('openBlock', $open);

        expect(array_map(fn (array $b): string => $b['type'] === 'hero' ? 'hero' : $b['props']['heading'], $c->get('blocks')))->toBe($expected);
    });
})->with([
    'the start' => [0, ['hero', 'A', 'B'], 0],
    'between two blocks' => [1, ['A', 'hero', 'B'], 1],
    'the end' => [2, ['A', 'B', 'hero'], 2],
    'no place' => [null, ['A', 'B', 'hero'], 2],
    'past the end' => [7, ['A', 'B', 'hero'], 2],
    'before the start' => [-1, ['A', 'B', 'hero'], 2],
    'not a whole number' => ['1', ['A', 'B', 'hero'], 2],
]);

it('moves the «Trình bày» split state with the blocks after an inserted one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $page = ebbPage($member, [ebbCta('A'), ebbCta('B')]);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->set('lookSplit', [0 => true, 1 => true])
            ->call('addBlock', 'cta', 1)
            ->assertSet('lookSplit', [0 => true, 2 => true]);
    });
});

it('refuses a block past the most a page holds, and changes nothing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $page = ebbPage($member, array_fill(0, ValidPageJson::MAX_BLOCKS, ebbCta('Đủ')));

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('addBlock', 'cta', 3)
            ->assertHasErrors('blocks')
            ->assertReturned(null);

        expect($c->get('blocks'))->toHaveCount(ValidPageJson::MAX_BLOCKS);
    });
});

it('draws the reason anew for each refusal, so the same reason closed once shows again', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $page = ebbPage($member, array_fill(0, ValidPageJson::MAX_BLOCKS, ebbCta('Đủ')));
        $note = function (Testable $c): string {
            expect(preg_match('/<div class="pb-note" wire:key="([^"]+)"/', $c->html(), $m))->toBe(1, 'the reason is shown over the page');

            return $m[1];
        };

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('duplicateBlock', 0)
            ->assertHasErrors('blocks');
        $first = $note($c);
        // the member closes it (in the browser) and presses «Nhân bản» again: the same words, a new note
        $c->call('duplicateBlock', 0)->assertHasErrors('blocks');
        $second = $note($c);
        $c->call('addBlock', 'cta')->assertHasErrors('blocks');

        expect($second)->not->toBe($first)
            ->and($note($c))->not->toBe($second);
        // an update that refuses nothing keeps the note as it is (closed stays closed)
        $kept = $note($c);
        $c->set('title', 'Giới thiệu công ty');
        expect($note($c))->toBe($kept);
    });
});

it('takes the reason away once a move or a removal goes through', function (string $method, int $index): void {
    app(Tenancy::class)->enter(1, function () use ($method, $index): void {
        $member = ebbMember();
        $page = ebbPage($member, [ebbCta('A'), ...array_fill(0, ValidPageJson::MAX_BLOCKS - 1, ebbCta('Đủ'))]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('addBlock', 'cta')
            ->assertHasErrors('blocks')
            ->call($method, $index)
            ->assertHasNoErrors('blocks');

        expect($c->html())->not->toContain('data-pb-note');
    });
})->with([
    'down' => ['moveDown', 0],
    'up' => ['moveUp', 1],
    'removed: the page has room again' => ['removeBlock', 0],
]);

it('puts a copy right after the block, chosen, and says so', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $page = ebbPage($member, [ebbCta('A'), ebbCta('B'), ebbCta('C')]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('duplicateBlock', 1)
            ->assertHasNoErrors()
            ->assertReturned(2)
            ->assertSet('openBlock', 2)
            ->assertDispatched('bs-toast', text: __('entries.pb.duplicated'));

        expect(ebbHeadings($c))->toBe(['A', 'B', 'B', 'C']);
        $c->call('duplicateBlock', 9)->assertReturned(null);
        expect($c->get('blocks'))->toHaveCount(4);
    });
});

it('refuses a copy past the most blocks, or past the most shared blocks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $full = ebbPage($member, array_fill(0, ValidPageJson::MAX_BLOCKS, ebbCta('Đủ')));
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $full->ulid])
            ->call('duplicateBlock', 0)
            ->assertHasErrors('blocks')
            ->assertReturned(null);

        $shared = ebbShared('goi-ngay', 'Gọi ngay');
        $ref = ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => strtoupper($shared->ulid)]];
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Nhiều khối', 'slug' => 'nhieu-khoi', 'status' => 'draft', 'body' => ['blocks' => [ebbCta('A'), ...array_fill(0, BlockReference::LIST_MAX, $ref)]]]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('duplicateBlock', 1)
            ->assertHasErrors('blocks')
            ->assertReturned(null);
        expect($c->get('blocks'))->toHaveCount(BlockReference::LIST_MAX + 1);

        // a block that is not shared is still copied
        $c->call('duplicateBlock', 0)->assertReturned(1);
    });
});

it('copies a block without its anchor, which names one place on the page', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $page = ebbPage($member, [['type' => 'cta', 'props' => ['heading' => 'A', 'anchor_id' => 'lien-he', 'scheme' => 'dark']]]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->call('duplicateBlock', 0)->assertReturned(1);

        expect($c->get('blocks')[0]['props'])->toEqual(['heading' => 'A', 'anchor_id' => 'lien-he', 'scheme' => 'dark'])
            ->and($c->get('blocks')[1]['props'])->toEqual(['heading' => 'A', 'scheme' => 'dark']);
    });
});

it('copies a shared block only where shared blocks may be placed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $shared = ebbShared('goi-ngay', 'Gọi ngay');
        $page = ebbPage($member, [ebbCta('A'), ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => strtoupper($shared->ulid)]]]);
        DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->where('module_key', 'blocks')->update(['enabled' => false]);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->call('duplicateBlock', 1)->assertForbidden();
        // a block of the page's own is still copied
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->call('duplicateBlock', 0)->assertReturned(1);
    });
});

it('turns a written body into the first block when a block goes in at a place', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Văn bản', 'slug' => 'van-ban', 'status' => 'draft',
            'body' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Mở đầu</p>']]]]]);
        $shared = ebbShared('goi-ngay', 'Gọi ngay');

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', true)
            ->call('addBlock', 'cta', 0)
            ->assertReturned(0)
            ->assertSet('prose', false);
        expect(array_column($c->get('blocks'), 'type'))->toBe(['cta', 'richtext_html']);

        $c2 = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid])->call('insertSharedBlock', $shared->ulid, 5)->assertReturned(1);
        expect(array_column($c2->get('blocks'), 'type'))->toBe(['richtext_html', BlockReference::TYPE]);
    });
});

it('places a shared block at the place chosen on the page', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $shared = ebbShared('goi-ngay', 'Gọi ngay');
        $page = ebbPage($member, [ebbCta('A'), ebbCta('B')]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('insertSharedBlock', $shared->ulid, 1)
            ->assertHasNoErrors()
            ->assertReturned(1)
            ->assertSet('openBlock', 1);

        // a placed block is a block of its own: a new block id (BlockIds)
        expect(array_diff_key($c->get('blocks')[1], ['id' => true]))->toBe(['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => strtoupper($shared->ulid)]])
            ->and($c->get('blocks')[1]['id'])->toMatch(BlockIds::PATTERN)
            ->and(ebbHeadings($c))->toBe(['A', null, 'B']);

        // no place: the end, as before
        $c->call('insertSharedBlock', $shared->ulid)->assertReturned(3);
    });
});

it('refuses a shared block on a page that holds the most blocks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        $shared = ebbShared('goi-ngay', 'Gọi ngay');
        $page = ebbPage($member, array_fill(0, ValidPageJson::MAX_BLOCKS, ebbCta('Đủ')));

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('insertSharedBlock', $shared->ulid, 0)
            ->assertHasErrors('blocks')
            ->assertReturned(null);
    });
});

it('inserts a ready-made block at the place chosen, keeping the order around it, and says what to replace', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        [$plain] = ebbPresets();
        $page = ebbPage($member, [ebbCta('A'), ebbCta('B')]);
        $n = count($plain['blocks']);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('insertBlockPreset', $plain['key'], 1)
            ->assertHasNoErrors()
            ->assertReturned(['at' => 1])
            ->assertSet('openBlock', 1)
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_starts_with($params['text'], __('entries.pb.preset_in', ['name' => $plain['label']])));

        $blocks = $c->get('blocks');
        expect($blocks)->toHaveCount(2 + $n)
            ->and($blocks[0]['props']['heading'])->toBe('A')
            ->and($blocks[1 + $n]['props']['heading'])->toBe('B')
            ->and(array_column(array_slice($blocks, 1, $n), 'type'))->toBe(array_column($plain['blocks'], 'type'));
    });
});

it('copies a ready-made block\'s pictures into the library and points the blocks at them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        [, $pictured] = ebbPresets();
        $page = ebbPage($member, [ebbCta('A')]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('insertBlockPreset', $pictured['key'], 0)
            ->assertHasNoErrors()
            ->assertReturned(['at' => 0]);

        $placed = array_slice($c->get('blocks'), 0, count($pictured['blocks']));
        expect(json_encode($placed))->not->toContain(PageTemplateLibrary::BRAND)
            ->and(TemplateMedia::slotsIn($placed))->toBe([]);
    });
});

it('inserts a ready-made block in another language, saying the text is Vietnamese', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        [$plain] = ebbPresets();
        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => false, 'is_default' => false]);
        $page = ebbPage($member, []);
        $page->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::withQueryParams(['locale' => 'en'])->actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('insertBlockPreset', $plain['key'])
            ->assertHasNoErrors()
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains($params['text'], __('entries.tpl.translate', ['lang' => Locales::label('en')])));
    });
});

it('refuses a key that is not a ready-made block, and a page without room for it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebbMember();
        [$plain] = ebbPresets();
        $page = ebbPage($member, [ebbCta('A')]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('insertBlockPreset', 'preset:khong-co', 0)
            ->assertHasErrors('blocks')
            ->assertReturned(['error' => __('entries.pb.preset_gone')])
            ->call('insertBlockPreset', ['preset:x'])
            ->assertReturned(['error' => __('entries.pb.preset_gone')])
            // a template's key is not a ready-made block's
            ->call('insertBlockPreset', app(PageTemplateLibrary::class)->templates()[0]['key'])
            ->assertReturned(['error' => __('entries.pb.preset_gone')]);
        expect($c->get('blocks'))->toHaveCount(1);

        $full = ebbPage($member, array_fill(0, ValidPageJson::MAX_BLOCKS - count($plain['blocks']) + 1, ebbCta('Gần đủ')));
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $full->ulid])
            ->call('insertBlockPreset', $plain['key'], 0)
            ->assertHasErrors('blocks')
            ->assertReturned(['error' => __('entries.pb.preset_full', ['n' => count($plain['blocks']), 'max' => ValidPageJson::MAX_BLOCKS])]);
    });
});

it('lets no member without the right to edit add, copy or insert a block', function (string $method, array $args): void {
    app(Tenancy::class)->enter(1, function () use ($method, $args): void {
        $member = ebbMember();
        $shared = ebbShared('goi-ngay', 'Gọi ngay');
        [$plain] = ebbPresets();
        $page = ebbPage($member, [ebbCta('A')]);
        $args = array_map(fn (mixed $a): mixed => match ($a) {
            ':shared' => $shared->ulid,
            ':preset' => $plain['key'],
            default => $a,
        }, $args);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        Role::findByName('ebb-editor')->syncPermissions(['entries.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $c->call($method, ...$args)->assertForbidden();
    });
})->with([
    'addBlock' => ['addBlock', ['cta', 0]],
    'duplicateBlock' => ['duplicateBlock', [0]],
    'insertSharedBlock' => ['insertSharedBlock', [':shared', 0]],
    'insertBlockPreset' => ['insertBlockPreset', [':preset', 0]],
]);

it('draws every ready-made block of «Chọn khối để chèn» with an icon of its own, never the stand-in', function (): void {
    $standIn = Blade::render('<x-bs-admin::icon name="khong-co" />');
    $presets = app(PageTemplateLibrary::class)->presets();

    expect($presets)->toHaveCount(28);
    foreach ($presets as $preset) {
        expect(Blade::render('<x-bs-admin::icon :name="$n" />', ['n' => Str::beforeLast($preset['icon'], '-line')]))->not->toBe($standIn, $preset['key']);
    }
});
