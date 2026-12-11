<?php

use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The Trash is a place of the media library, not a filter (design board 12): its own item at the foot
 * of the «Thư mục» column, under a line, after «Thư mục mới»; below the column's width the last choice
 * of the Filter sheet's «Thư mục». Both only for someone with a delete right, and with media.delete.own
 * its count and list hold only that person's own files. The «Trạng thái» filter is gone.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    app()->setLocale('vi');
});

/** @param  list<string>  $rights */
function trcUser(array $rights): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', $rights));

    return $user->fresh() ?? $user;
}

function trcFile(string $name, ?User $by = null, bool $trashed = false): Media
{
    return app(Tenancy::class)->enter(1, function () use ($name, $by, $trashed): Media {
        $file = Media::query()->create([
            'collection' => 'library',
            'slug' => pathinfo($name, PATHINFO_FILENAME),
            'hash' => hash('sha256', $name),
            'storage_key' => "s1/library/{$name}",
            'original_filename' => $name,
            'mime' => 'image/png',
            'size' => 2048,
            'width' => 800,
            'height' => 600,
            'created_by' => $by?->id,
        ]);
        if ($trashed) {
            $file->delete();
        }

        return $file;
    });
}

/** The folder column's «Thùng rác» button, or null. */
function trcTrashItem(HTMLDocument $dom): ?Element
{
    $nav = $dom->querySelector('nav[aria-label="'.__('media.lib.folders').'"]');
    foreach ($nav?->querySelectorAll('button') ?? [] as $button) {
        if ($button->getAttribute('wire:click') === 'openTrash') {
            return $button;
        }
    }

    return null;
}

/** @return list<string> the values of the Filter sheet's «Thư mục» choices, in order */
function trcFolderChoices(HTMLDocument $dom): array
{
    $values = [];
    foreach ($dom->querySelectorAll('[data-fsheet="folder"] input[type="radio"]') as $input) {
        $values[] = (string) $input->getAttribute('value');
    }

    return $values;
}

/** An item's name and count, as «Thùng rác 2» (its own spans, the icon left out). */
function trcText(?Element $el): string
{
    $parts = [];
    foreach ($el?->children ?? [] as $child) {
        if ($child->tagName === 'SPAN') {
            $parts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $child->textContent));
        }
    }

    return implode(' ', array_filter($parts, fn (string $p): bool => $p !== ''));
}

it('puts «Thùng rác» at the foot of the folder column, after «Thư mục mới», for someone who may delete', function (): void {
    $user = trcUser(['media.view', 'media.upload', 'media.folders', 'media.delete.any']);
    trcFile('con-song.png');
    trcFile('da-xoa-1.png', trashed: true);
    trcFile('da-xoa-2.png', trashed: true);

    $html = $this->actingAs($user)->get('http://a.test/admin/media')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $item = trcTrashItem($dom);

    expect($item)->not->toBeNull()
        ->and(trcText($item))->toBe('Thùng rác 2')
        ->and($item?->getAttribute('aria-current'))->toBe('false')
        // its own place under a line, outside the folder list that scrolls
        ->and($item?->parentElement?->getAttribute('class'))->toContain('border-t')
        ->and($item?->closest('[data-fc-list]'))->toBeNull()
        ->and($item?->closest('[data-fc-in]'))->not->toBeNull();

    // after «Thư mục mới» and the folder list, inside the block that stays in view
    $block = $dom->querySelector('[data-fc-in]');
    $order = [];
    foreach ($block?->querySelectorAll('[data-fc-list], button[wire\:click="openNewFolder"], button[wire\:click="openTrash"]') ?? [] as $el) {
        $order[] = $el->hasAttribute('data-fc-list') ? 'list' : $el->getAttribute('wire:click');
    }
    expect($order)->toBe(['list', 'openNewFolder', 'openTrash'])
        ->and($html)->toContain('x-data="bsMediaFolders"');
});

it('ends the folder column with the «Chưa có thư mục…» hint, after «Thùng rác» and the storage block', function (): void {
    $user = trcUser(['media.view', 'media.upload', 'media.delete.any']);
    trcFile('con-song.png');

    $html = $this->actingAs($user)->get('http://a.test/admin/media')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $block = $dom->querySelector('[data-fc-in]');
    $hint = $block?->lastElementChild;

    expect($hint?->tagName)->toBe('P')
        ->and(trim((string) $hint?->textContent))->toBe(__('media.lib.no_folders'));

    // what stands before it, in order: the list, «Thùng rác» (and the storage block when it shows)
    $order = [];
    foreach ($block?->children ?? [] as $child) {
        $order[] = match (true) {
            $child->hasAttribute('data-fc-list') => 'list',
            $child->querySelector('button[wire\:click="openTrash"]') !== null => 'trash',
            $child->getAttribute('role') === 'group' => 'storage',
            $child === $hint => 'hint',
            default => null,
        };
    }
    expect(array_values(array_filter($order)))->toBeIn([['list', 'trash', 'hint'], ['list', 'trash', 'storage', 'hint']]);
});

it('shows no «Thùng rác» in the column or the Filter sheet to someone without a delete right', function (): void {
    $user = trcUser(['media.view', 'media.upload']);
    trcFile('con-song.png');
    trcFile('da-xoa.png', trashed: true);

    $html = $this->actingAs($user)->get('http://a.test/admin/media')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect(trcTrashItem($dom))->toBeNull()
        ->and(trcFolderChoices($dom))->toBe(['', '-'])
        ->and($html)->not->toContain('wire:click="openTrash"');
});

it('opens the Trash from the column with only their own files counted and listed for a delete.own member', function (): void {
    $me = trcUser(['media.view', 'media.upload', 'media.delete.own']);
    $other = trcUser(['media.view', 'media.upload', 'media.delete.own']);
    trcFile('cua-toi.png', $me, trashed: true);
    trcFile('cua-nguoi-khac.png', $other, trashed: true);
    trcFile('con-song.png', $me);

    app(Tenancy::class)->enter(1, function () use ($me): void {
        $page = Livewire::actingAs($me)->test(Library::class);
        $before = trcTrashItem(HTMLDocument::createFromString($page->html(), LIBXML_NOERROR));
        expect(trcText($before))->toBe('Thùng rác 1')
            ->and($before?->getAttribute('aria-current'))->toBe('false');

        $page->call('openTrash')
            ->assertSet('status', 'trash')
            ->assertSet('folder', '')
            ->assertSee('cua-toi.png')
            ->assertDontSee('cua-nguoi-khac.png')
            ->assertDontSee('con-song.png');
        $after = trcTrashItem(HTMLDocument::createFromString($page->html(), LIBXML_NOERROR));
        expect($after?->getAttribute('aria-current'))->toBe('true')
            ->and(trcText($after))->toBe('Thùng rác 1');
    });
});

it('refuses the Trash to someone without a delete right, whatever the page sends', function (): void {
    $user = trcUser(['media.view', 'media.upload']);
    trcFile('da-xoa.png', trashed: true);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(Library::class)->call('openTrash')->assertForbidden();
        Livewire::actingAs($user)->test(Library::class)->set('folderPick', '~trash')
            ->assertSet('status', 'live')->assertDontSee('da-xoa.png');
    });
});

it('has no «Trạng thái» filter: the Trash is the last «Thư mục» choice, and choosing it opens the Trash', function (): void {
    $user = trcUser(['media.view', 'media.upload', 'media.delete.any']);
    trcFile('con-song.png');
    trcFile('da-xoa.png', trashed: true);

    $html = $this->actingAs($user)->get('http://a.test/admin/media')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect($html)->not->toContain('data-fsheet="status"')
        ->and($html)->not->toContain('data-fsec="status"')
        ->and($html)->not->toContain('wire:model.live="status"')
        ->and(trcFolderChoices($dom))->toBe(['', '-', '~trash']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = Livewire::actingAs($user)->test(Library::class)->set('folderPick', '~trash')
            ->assertSet('status', 'trash')->assertSet('folderPick', '~trash')
            ->assertSee('da-xoa.png')->assertDontSee('con-song.png');
        // a place, not a chip: no «remove folder» chip for the Trash
        $page->assertDontSee(__('media.lib.chip_rm_folder', ['name' => __('media.lib.trash')]));
    });
});
