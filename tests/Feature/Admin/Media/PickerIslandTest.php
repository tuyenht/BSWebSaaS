<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\Entries\Editor as EntryEditor;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The shared «Chọn ảnh» dialog draws on its own (a Livewire island named mediaPicker): opening it
 * from a button marked wire:island, and every action inside it (tabs, view, pages, choosing),
 * sends back the dialog's drawing only, never the whole host page. A pick or an insert changes the
 * host, so it redraws the host too. ✕, «Hủy», Escape and the backdrop hide it in the browser, and
 * the server's close draws nothing; the next drawing has no dialog. Each open is keyed afresh.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** One call as the browser sends it from inside the picker (or from an opener marked wire:island="mediaPicker"). */
function inPickerIsland(Testable $component, string $method, mixed ...$params): Testable
{
    return $component->update(calls: [[
        'method' => $method,
        'params' => $params,
        'path' => '',
        'metadata' => ['island' => ['name' => 'mediaPicker', 'mode' => 'morph']],
    ]]);
}

/** A live library picture of the CURRENT site (the caller is inside Tenancy::enter). */
function islandPickerMedia(string $suffix): Media
{
    return Media::query()->create([
        'collection' => 'library',
        'slug' => 'anh-'.$suffix,
        'hash' => str_repeat($suffix, 64),
        'storage_key' => 'a/library/anh-'.$suffix.'.png',
        'disk' => 'r2',
        'mime' => 'image/png',
        'size' => 1024,
    ]);
}

/** @return array{0: bool, 1: list<string>} whether the answer carries a host drawing, and its island drawings */
function pickerAnswer(Testable $component): array
{
    $effects = $component->effects;
    $fragments = $effects['islandFragments'] ?? [];

    return [array_key_exists('html', $effects), is_array($fragments) ? array_values($fragments) : []];
}

it('opens, browses and closes the picker without drawing the entry editor again', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any', 'media.view']);
        $media = islandPickerMedia('a');
        islandPickerMedia('b');

        $page = Livewire::actingAs($editor->fresh())->test(EntryEditor::class);
        $full = strlen($page->html());

        inPickerIsland($page, 'openCoverPicker')->assertSet('showImagePicker', true);
        [$host, $fragments] = pickerAnswer($page);
        expect($host)->toBeFalse()
            ->and($fragments)->toHaveCount(1)
            ->and($fragments[0])->toContain(__('media.picker_title'), 'wire:key="media-picker-1"')
            ->and(strlen($fragments[0]))->toBeLessThan($full);

        foreach ([['setPickerTab', ['library']], ['setPickerView', ['list']], ['pickerNext', []], ['togglePickerItem', [$media->id]]] as [$method, $params]) {
            inPickerIsland($page, $method, ...$params);
            [$host, $fragments] = pickerAnswer($page);
            expect($host)->toBeFalse("{$method} drew the whole page")
                ->and($fragments)->toHaveCount(1);
        }
        $page->assertSet('pickerSelected', [$media->id]);

        // ✕ / «Hủy» / Escape / the backdrop: hidden in the browser; the server only drops its state
        inPickerIsland($page, 'closeImagePicker')->assertSet('showImagePicker', false);
        [$host, $fragments] = pickerAnswer($page);
        expect($host)->toBeFalse()->and($fragments)->toBe([]);

        // the next drawing of the page has no dialog
        $page->call('$refresh')->assertDontSeeHtml('data-picker-root');
    });
});

it('draws the entry editor again when the picked picture becomes the cover', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any', 'media.view']);
        $media = islandPickerMedia('c');

        $page = Livewire::actingAs($editor->fresh())->test(EntryEditor::class);
        inPickerIsland($page, 'openCoverPicker');
        inPickerIsland($page, 'togglePickerItem', $media->id);
        inPickerIsland($page, 'insertPicked')
            ->assertSet('coverUlid', $media->ulid)
            ->assertSet('showImagePicker', false);

        [$host] = pickerAnswer($page);
        expect($host)->toBeTrue();
        $page->assertDontSeeHtml('data-picker-root');
    });
});

it('adds the picked pictures to the product strip, draws the product again, and marks them on the next open', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        $first = islandPickerMedia('d');
        $second = islandPickerMedia('e');

        $product = Livewire::actingAs($editor->fresh())->test(ProductEditor::class);
        inPickerIsland($product, 'openImagePicker');
        [$host, $fragments] = pickerAnswer($product);
        expect($host)->toBeFalse()->and($fragments)->toHaveCount(1);

        inPickerIsland($product, 'togglePickerItem', $first->id);
        inPickerIsland($product, 'insertPicked')->assertSet('imageMediaIds', [$first->id]);
        [$host] = pickerAnswer($product);
        expect($host)->toBeTrue();

        // reopened: the picture already in the strip is marked (and cannot be added twice); the other is free
        inPickerIsland($product, 'openImagePicker');
        [, $fragments] = pickerAnswer($product);
        expect($fragments[0])->toContain('wire:key="media-picker-2"')
            ->and($fragments[0])->toMatch('/<div wire:key="mp-item-'.$first->id.'" class="[^"]*pointer-events-none opacity-60/')
            ->and($fragments[0])->not->toMatch('/<div wire:key="mp-item-'.$second->id.'" class="[^"]*pointer-events-none/');
    });
});

it('closes in the browser first: every close control hides the dialog there and keeps the focus way back', function (): void {
    $source = (string) file_get_contents(app_path('Modules/Admin/resources/views/partials/media-picker-modal.blade.php'));

    expect($source)->toContain("@island(name: 'mediaPicker', always: true)", '@endisland', 'x-show="! shut"', 'x-trap="! shut"',
        'x-on:keydown.escape.window="close()"', 'x-on:click.self="close()"', 'wire:key="media-picker-{{ $pickerOpens }}"')
        ->and(substr_count($source, 'x-on:click="close()"'))->toBe(3)
        ->and($source)->not->toContain('wire:click="closeImagePicker"', 'wire:click.self="closeImagePicker"');
});

it('keeps the picker\'s busy frame on the page, hidden, for the browser to show the moment an opener is clicked', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any', 'media.view']);

        $page = Livewire::actingAs($editor->fresh())->test(EntryEditor::class);
        $frame = '/<div data-picker-wait hidden wire:key="media-picker-wait"[^>]*role="dialog" aria-modal="true" aria-busy="true" aria-label="'.preg_quote(e(__('media.picker_title')), '/').'"/';
        expect($page->html())->toMatch($frame)->not->toContain('data-picker-root');

        // the island's answer draws the picker and puts the frame back to hidden under it
        inPickerIsland($page, 'openCoverPicker');
        [, $fragments] = pickerAnswer($page);
        expect($fragments[0])->toMatch($frame)->toContain('data-picker-root');
    });

    expect((string) file_get_contents(resource_path('js/app.js')))->toContain("import './admin-picker-wait.js';");
});

it('opens the picker from the hosts\' buttons as an island call', function (string $view, int $count): void {
    $source = (string) file_get_contents(app_path('Modules/Admin/resources/views/'.$view));

    expect(substr_count($source, 'wire:island="mediaPicker" wire:click="open'))->toBe($count);
})->with([
    'entry cover' => ['livewire/entries/editor.blade.php', 2],
    'block picture' => ['livewire/entries/partials/prop-input.blade.php', 1],
    'block background' => ['livewire/entries/partials/block-look.blade.php', 2],
    'product pictures' => ['livewire/catalog/editor.blade.php', 3],
    'share picture' => ['livewire/seo-settings.blade.php', 2],
    'rich editor picture' => ['components/rich-editor.blade.php', 1],
]);
