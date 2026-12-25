<?php

use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The items of a block are always a list (BlockLists: the keys 0..n-1), and so are the blocks: what
 * the browser sends is numbered as it enters, a body stored with other keys opens numbered and is
 * stored so by its next save, and so is a version that is restored. The values printed into the
 * expressions of a block's form are encoded (Js::from).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    config(['media.storage_enforce' => false]);
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        'site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
});

/** A member of site 1 with the page editor's rights; call inside site 1's tenancy. */
function eblMember(): User
{
    $user = User::factory()->create();
    grantRole($user, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'blocks.manage', 'media.view']);

    return $user->fresh() ?? $user;
}

/** A partners block with a logo per name, under $keys (0..n-1 when none are given). */
function eblPartners(array $names, ?array $keys = null): array
{
    $logos = array_map(static fn (string $name): array => ['name' => $name, 'image_url' => null], $names);

    return ['type' => 'partners', 'props' => ['heading' => 'Đối tác', 'logos' => $keys === null ? $logos : array_combine($keys, $logos)]];
}

/** A draft page of site 1 whose stored body is exactly $blocks, as an older row may hold them. */
function eblStoredPage(User $by, array $blocks): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => []]]);
    DB::table('entry_translations')->where('entry_id', $entry->id)->update(['body' => json_encode(['blocks' => $blocks])]);

    return $entry->fresh() ?? $entry;
}

/** The blocks stored for a page, read past the model. */
function eblStoredBlocks(Entry $entry): mixed
{
    $body = DB::table('entry_translations')->where('entry_id', $entry->id)->value('body');

    return json_decode((string) $body, true)['blocks'] ?? null;
}

/** The names of a partners block's logos under the keys they have. */
function eblNames(mixed $block): array
{
    return array_map(static fn (array $logo): mixed => $logo['name'] ?? null, $block['props']['logos'] ?? []);
}

/** The calls of $methods in the page's $on expressions, as the browser reads them. */
function eblCalls(string $html, array $methods, string $on = 'wire:click'): array
{
    preg_match_all('/'.preg_quote($on, '/').'="([^"]*)"/', $html, $m);
    $calls = array_map(static fn (string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5), $m[1]);

    return array_values(array_unique(array_filter($calls, static fn (string $call): bool => in_array(strstr($call, '(', true), $methods, true))));
}

it('numbers the items the browser sends under other keys, and saves them so', function (string $path, mixed $value, array $names): void {
    app(Tenancy::class)->enter(1, function () use ($path, $value, $names): void {
        $member = eblMember();
        $page = eblStoredPage($member, [eblPartners(['A'])]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->set($path, $value);
        expect(eblNames($c->get('blocks')[0]))->toBe($names);

        $c->call('save')->assertHasNoErrors();
        expect(eblNames(eblStoredBlocks($page)[0]))->toBe($names);
    });
})->with([
    'one item' => ['blocks.0.props.logos.k', ['name' => 'B', 'image_url' => null], ['A', 'B']],
    'a list' => ['blocks.0.props.logos', ['x' => ['name' => 'B', 'image_url' => null], 'y' => ['name' => 'C', 'image_url' => null]], ['B', 'C']],
    'every block' => ['blocks', ['x' => ['type' => 'partners', 'props' => ['logos' => [5 => ['name' => 'B', 'image_url' => null]]]]], ['B']],
]);

it('opens a stored body whose lists have other keys, and stores lists at the next save', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = eblMember();
        $page = eblStoredPage($member, [eblPartners(['A', 'B'], ['a', 'b'])]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->assertOk();
        expect(eblNames($c->get('blocks')[0]))->toBe(['A', 'B']);

        $c->set('blocks.0.props.heading', 'Bạn hàng')->call('save')->assertHasNoErrors();
        expect(eblNames(eblStoredBlocks($page)[0]))->toBe(['A', 'B']);
    });
});

it('goes back and forward over a layout opened from other keys, and numbers a step that holds them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = eblMember();
        $page = eblStoredPage($member, [eblPartners(['A', 'B'], ['a', 'b']), ['type' => 'cta', 'props' => ['heading' => 'Liên hệ']]]);
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $snap = static fn (): string => (string) json_encode($c->get('blocks'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $opened = $snap();
        $c->call('removeItem', 0, 'logos', 0);
        $changed = $snap();
        expect(eblNames($c->get('blocks')[0]))->toBe(['B']);

        $v = $c->get('layoutVersion');
        $c->call('restoreLayout', $opened, $v)->assertReturned($v + 1);
        expect(eblNames($c->get('blocks')[0]))->toBe(['A', 'B']);
        $c->call('restoreLayout', $changed, $v + 1)->assertReturned($v + 2);
        expect(eblNames($c->get('blocks')[0]))->toBe(['B']);

        $other = (string) json_encode([eblPartners(['X', 'Y'], ['x', 'y']), ['type' => 'cta', 'props' => ['heading' => 'Liên hệ']]]);
        $c->call('restoreLayout', $other, $v + 2)->assertReturned($v + 3);
        expect(eblNames($c->get('blocks')[0]))->toBe(['X', 'Y']);
    });
});

it('opens a shared block whose lists have other keys', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = eblMember();
        $block = ContentBlock::query()->create(['key' => 'doi-tac', 'name' => 'Đối tác', 'region' => 'inline', 'status' => 'draft']);
        $body = ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => []]]);
        DB::table('content_block_translations')->where('id', $body->id)->update(['body' => json_encode(['blocks' => [eblPartners(['A', 'B'], ['a', 'b'])]])]);

        $c = Livewire::actingAs($member)->test(BlockEditor::class, ['ulid' => $block->ulid])->assertOk();
        expect(eblNames($c->get('blocks')[0]))->toBe(['A', 'B']);
    });
});

it('writes lists when a version whose lists have other keys is restored', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = eblMember();
        $page = eblStoredPage($member, [eblPartners(['Nay'])]);
        app(RecordEntryRevision::class)->forLocale($page, $page->translationFor('vi'), RevisionKind::Edit, $member);
        $revision = EntryRevision::query()->where('entry_id', $page->id)->latest('id')->firstOrFail();
        $snapshot = ['body' => ['blocks' => [eblPartners(['A', 'B'], ['a', 'b'])]]] + $revision->snapshot;
        DB::table('entry_revisions')->where('id', $revision->id)->update(['snapshot' => json_encode($snapshot)]);

        app(RestoreEntryRevision::class)->handle($revision->fresh(), $member);

        expect(eblNames(eblStoredBlocks($page)[0]))->toBe(['A', 'B']);
    });
});

it('stores the lists of a body numbered, whoever writes it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = eblStoredPage(eblMember(), []);
        $page->translationFor('vi')->update(['body' => ['blocks' => [3 => eblPartners(['A', 'B'], ['a', 'b'])]]]);

        $stored = eblStoredBlocks($page);
        expect(array_keys($stored))->toBe([0])
            ->and(eblNames($stored[0]))->toBe(['A', 'B']);
    });
});

it('moves, removes and gives a picture to the items of a list from the calls the form draws', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = eblMember();
        $page = eblStoredPage($member, [eblPartners(['A', 'B', 'C'], ['a', 'b', 'c'])]);
        $picture = Media::query()->create([
            'collection' => 'library', 'slug' => 'anh', 'hash' => str_repeat('a', 64),
            'storage_key' => 'a/library/logo-aaaaaaaaaaaa.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ]);

        // the form under a block's row, as the block library draws it
        $block = ContentBlock::query()->create(['key' => 'doi-tac', 'name' => 'Đối tác', 'region' => 'inline', 'status' => 'draft']);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [eblPartners(['A', 'B', 'C'])]]]);
        $row = Livewire::actingAs($member)->test(BlockEditor::class, ['ulid' => $block->ulid])->assertOk();
        expect(eblCalls($row->html(), ['moveItemUp', 'moveItemDown', 'removeItem', 'addItem', 'openBlockImagePicker']))->toEqualCanonicalizing([
            "moveItemUp(0, 'logos', 0)", "moveItemUp(0, 'logos', 1)", "moveItemUp(0, 'logos', 2)",
            "moveItemDown(0, 'logos', 0)", "moveItemDown(0, 'logos', 1)", "moveItemDown(0, 'logos', 2)",
            "removeItem(0, 'logos', 0)", "removeItem(0, 'logos', 1)", "removeItem(0, 'logos', 2)",
            "addItem(0, 'logos')",
            "openBlockImagePicker('0.props.logos.0.image_url')", "openBlockImagePicker('0.props.logos.1.image_url')", "openBlockImagePicker('0.props.logos.2.image_url')",
            "openBlockImagePicker('0.props.bg_image')", // the background picture of «Trình bày»
        ]);

        // the builder's panel asks for the same changes through its own calls, which keep the focus
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->call('openBuilder')->assertSet('builderOpen', true);
        $panel = $c->html();
        expect(eblCalls($panel, ['itemMove', 'itemDrop', 'itemAdd'], 'x-on:click'))->toEqualCanonicalizing([
            "itemMove(0, 'logos', 0, -1)", "itemMove(0, 'logos', 1, -1)", "itemMove(0, 'logos', 2, -1)",
            "itemMove(0, 'logos', 0, 1)", "itemMove(0, 'logos', 1, 1)", "itemMove(0, 'logos', 2, 1)",
            "itemDrop(0, 'logos', 0)", "itemDrop(0, 'logos', 1)", "itemDrop(0, 'logos', 2)",
            "itemAdd(0, 'logos')",
        ])->and(eblCalls($panel, ['openBlockImagePicker']))->toEqualCanonicalizing([
            "openBlockImagePicker('0.props.logos.0.image_url')", "openBlockImagePicker('0.props.logos.1.image_url')", "openBlockImagePicker('0.props.logos.2.image_url')",
            "openBlockImagePicker('0.props.bg_image')",
        ]);

        $c->call('moveItemUp', 0, 'logos', 1);
        expect(eblNames($c->get('blocks')[0]))->toBe(['B', 'A', 'C']);
        $c->call('moveItemDown', 0, 'logos', 1);
        expect(eblNames($c->get('blocks')[0]))->toBe(['B', 'C', 'A']);
        $c->call('removeItem', 0, 'logos', 0);
        expect(eblNames($c->get('blocks')[0]))->toBe(['C', 'A']);

        $c->call('openBlockImagePicker', '0.props.logos.1.image_url')->call('togglePickerItem', $picture->id)->call('insertPicked')
            ->assertSet('blocks.0.props.logos.1.image_url', $picture->id);
    });
});

it('places no picture when the item it was chosen for is gone', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = eblMember();
        $page = eblStoredPage($member, [eblPartners(['A', 'B'])]);
        $picture = Media::query()->create([
            'collection' => 'library', 'slug' => 'anh', 'hash' => str_repeat('b', 64),
            'storage_key' => 'a/library/logo-bbbbbbbbbbbb.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ]);

        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('openBlockImagePicker', '0.props.logos.1.image_url')
            ->call('removeItem', 0, 'logos', 1)
            ->call('togglePickerItem', $picture->id)
            ->call('insertPicked');

        expect($c->get('blocks')[0]['props']['logos'])->toHaveCount(1)
            ->and($c->get('blocks')[0]['props']['logos'][0]['image_url'])->toBeNull();
    });
});

it('settles a typed anchor only on the block its path names', function (string $path): void {
    app(Tenancy::class)->enter(1, function () use ($path): void {
        $member = eblMember();
        $page = eblStoredPage($member, [eblPartners(['A'])]);

        // one request: the anchor's field, then a list without that block (every field is set before the anchor is settled)
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->update(updates: [$path => 'Liên hệ', 'blocks' => [eblPartners(['B'])]]);

        expect($c->get('blocks'))->toHaveCount(1)
            ->and($c->get('blocks')[0]['props'])->toEqual(eblPartners(['B'])['props']);
    });
})->with([
    'a block that is not there' => ['blocks.1.props.anchor_id'],
    'an index with a leading zero' => ['blocks.00.props.anchor_id'],
]);

it('prints a value into an expression of a block\'s form only encoded', function (): void {
    $html = view('admin::livewire.entries.partials.prop-input', [
        'fieldType' => 'image', 'model' => "blocks.0.props.logos.it's.image_url", 'fieldLabel' => 'Ảnh', 'value' => 5,
    ])->render();

    expect(eblCalls($html, ['openBlockImagePicker', 'clearBlockImage']))->toBe([
        'openBlockImagePicker(\'0.props.logos.it\u0027s.image_url\')',
        'clearBlockImage(\'0.props.logos.it\u0027s.image_url\')',
    ]);

    foreach (['prop-input', 'look-choice', 'builder/block-form'] as $view) {
        $source = (string) file_get_contents(app_path("Modules/Admin/resources/views/livewire/entries/partials/{$view}.blade.php"));
        preg_match_all('/\s(?:wire:click|x-on:[\w.-]+|x-data|x-show|x-bind:[\w-]+)="([^"]*)"/', $source, $m);
        $raw = array_filter($m[1], static fn (string $value): bool => str_contains((string) preg_replace('/\{\{ \\\\Illuminate\\\\Support\\\\Js::from\([^{}]*\) \}\}/', '', $value), '{{'));

        expect($m[1])->not->toBeEmpty()
            ->and(array_values($raw))->toBe([], $view.' prints a value into an expression without Js::from');
    }
});

it('encodes the key of a tag, an address, an anchor and a contact channel in the call that uses it', function (string $view, string $call): void {
    $source = (string) file_get_contents(app_path("Modules/Admin/resources/views/livewire/{$view}.blade.php"));
    preg_match_all('/'.preg_quote($call, '/').'\((.*?)\)"/', $source, $m);

    expect($m[1])->not->toBeEmpty();
    foreach ($m[1] as $values) {
        expect(preg_replace('/\{\{ \\\\Illuminate\\\\Support\\\\Js::from\([^{}]*\) \}\}/', '', $values))->not->toContain('{{');
    }
})->with([
    'tag' => ['entries/editor', 'removeTag'],
    'address' => ['forms/editor', 'removeEmail'],
    'anchor' => ['entries/partials/button-action', 'pickButtonAnchor'],
    'channel' => ['floating-contact-settings', 'getElementById'],
]);
