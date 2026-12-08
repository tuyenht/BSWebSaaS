<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Livewire\Livewire;

/*
 * The shared «Chọn ảnh» dialog on a phone (design 13, below 600px): it fills the screen; the sort,
 * type and format choices leave the toolbar for a «Lọc» button (with how many of them differ from
 * how the dialog opened) and its «Lọc ảnh» sheet, with «Bỏ lọc» and «Xong · N ảnh». With nothing
 * chosen the main button stays a button: a tap says «Chọn một ảnh trước» instead of doing nothing.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    Livewire::flushState();
});

/** A picture of the current site's library (the caller is inside Tenancy::enter). */
function ppMedia(string $slug, string $hash, string $mime = 'image/png'): Media
{
    $ext = $mime === 'image/png' ? 'png' : 'jpg';

    return Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => str_repeat($hash, 64),
        'storage_key' => "a/library/{$slug}-".str_repeat($hash, 12).".{$ext}", 'disk' => 'r2', 'mime' => $mime, 'size' => 1024,
    ]);
}

/** The cover picker of a new page, open, as $user sees it (inside Tenancy::enter). */
function ppOpen(User $user): mixed
{
    return Livewire::actingAs($user->fresh())->test(Editor::class)->call('openCoverPicker')->assertSet('showImagePicker', true);
}

function ppDom(mixed $page): HTMLDocument
{
    return HTMLDocument::createFromString('<!doctype html><html><body>'.$page->html().'</body></html>', LIBXML_NOERROR);
}

function ppText(?Element $el): string
{
    return trim((string) preg_replace('/\s+/u', ' ', (string) $el?->textContent));
}

it('fills a phone’s screen, and keeps its own size on a wider one', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any', 'media.view']);
        ppMedia('anh', 'a');

        $dom = ppDom(ppOpen($editor));
        $box = $dom->querySelector('[role="dialog"][aria-label="'.__('media.picker_title').'"] > [x-trap]');
        $classes = explode(' ', (string) $box?->getAttribute('class'));

        expect($classes)->toContain('w-[min(1040px,calc(100vw-2rem))]', 'max-[599.98px]:h-dvh', 'max-[599.98px]:w-full', 'max-[599.98px]:rounded-none', 'max-[599.98px]:border-0')
            ->and(explode(' ', (string) $box?->parentElement?->getAttribute('class')))->toContain('max-[599.98px]:p-0');
    });
});

it('keeps the pick button a button with nothing chosen, saying «Chọn một ảnh trước» when tapped', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any', 'media.view']);
        $photo = ppMedia('anh', 'a');
        $page = ppOpen($editor);

        $dom = ppDom($page);
        $insert = null;
        foreach ($dom->querySelectorAll('button') as $b) {
            if (ppText($b) === __('media.picker_insert_one')) {
                $insert = $b;
            }
        }
        $hint = $dom->getElementById('mp-ihint');

        expect($insert)->not->toBeNull()
            ->and($insert->hasAttribute('disabled'))->toBeFalse()
            ->and($insert->hasAttribute('aria-disabled'))->toBeFalse()
            ->and($insert->getAttribute('x-on:click'))->toBe('hint = true')
            ->and($insert->hasAttribute('wire:click'))->toBeFalse()
            ->and($insert->getAttribute('class'))->not->toContain('cursor-not-allowed')
            ->and($hint?->getAttribute('role'))->toBe('status')
            ->and(ppText($hint))->toBe(__('media.picker_pick_first'));

        // one picture chosen: the button inserts it and the reminder is gone
        $dom = ppDom($page->call('togglePickerItem', $photo->id));
        $wired = $dom->querySelector('button[wire\\:click="insertPicked"]');

        expect($wired)->not->toBeNull()->and($dom->getElementById('mp-ihint'))->toBeNull();
    });
});

it('moves sort, type and format into the «Lọc ảnh» sheet on a phone, counting what is changed', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.create', 'entries.edit.any', 'media.view']);
        ppMedia('anh', 'a');
        ppMedia('khac', 'b', 'image/jpeg');
        $page = ppOpen($editor);

        $dom = ppDom($page);
        $button = $dom->querySelector('[data-mp-filter]');
        $sheet = $dom->querySelector('[data-mp-sheet]');

        // the toolbar's own three choices hide below 600px; the «Lọc» button shows there only
        foreach (['pickerSort', 'pickerType', 'pickerFormat'] as $model) {
            $inBar = array_filter(iterator_to_array($dom->querySelectorAll('select[wire\\:model\\.live="'.$model.'"]')), fn ($s) => $s->closest('[data-mp-sheet]') === null);
            expect($inBar)->toHaveCount(1)->and(explode(' ', (string) array_values($inBar)[0]->getAttribute('class')))->toContain('max-[599.98px]:hidden')
                ->and($sheet?->querySelector('select[wire\\:model\\.live="'.$model.'"]'))->not->toBeNull();
        }
        expect(explode(' ', (string) $button?->getAttribute('class')))->toContain('hidden', 'max-[599.98px]:inline-flex')
            ->and(ppText($button))->toBe(__('media.picker_filter'))
            ->and($button?->getAttribute('aria-label'))->toBe(__('media.picker_filter_aria'))
            ->and($sheet?->getAttribute('role'))->toBe('dialog')
            ->and(ppText($sheet?->querySelector('h2')))->toBe(__('media.picker_filter_title'))
            ->and(ppText($sheet))->toContain(__('media.picker_filter_clear'))
            ->toContain(__('media.picker_filter_done', ['count' => 2]));

        // the cover picker opens on pictures: that is no filter; a sort and a format are two
        $dom = ppDom($page->set('pickerSort', 'oldest')->set('pickerFormat', 'png'));
        $button = $dom->querySelector('[data-mp-filter]');

        expect($button?->getAttribute('aria-label'))->toBe(__('media.picker_filter_aria_on', ['count' => 2]))
            ->and(ppText($button))->toBe(__('media.picker_filter').' 2')
            ->and(ppText($dom->querySelector('[data-mp-sheet]')))->toContain(__('media.picker_filter_done', ['count' => 1]));
    });
});
