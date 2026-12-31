<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\VideoEmbed;
use App\Modules\Tenancy\Context\Tenancy;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The video dialog opened from a card in the writing area: the address and options are read on the
 * server from the frame's player address, and the answer names the card that was pressed.
 */
const EDIT_YT = 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo';
const EDIT_VIMEO = 'https://player.vimeo.com/video/123456789';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** A product editor of the first website, for a member with these permissions, inside its tenancy. */
function videoDialog(Closure $test, array $can = ['catalog.view', 'catalog.manage', 'media.view']): void
{
    $member = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($member, $can, $test): void {
        grantRole($member, 'cat-manager', $can);
        app()->setLocale('vi');
        $test(Livewire::actingAs($member->fresh())->test(Editor::class), $member);
    });
}

it('fills the dialog from the pressed frame’s address and shape', function (): void {
    videoDialog(function (Testable $dialog): void {
        $dialog
            ->call('openVideoEdit', 7, EDIT_YT.'?rel=0&autoplay=1&mute=1&loop=1&playlist=SxwkhMy4Ywo&start=42', 'video-embed video-embed--4x3')
            ->assertSet('showVideoDialog', true)
            ->assertSet('videoEditing', 7)
            ->assertSet('videoUrl', 'https://www.youtube.com/watch?v=SxwkhMy4Ywo&t=42s')
            ->assertSet('videoAutoplay', true)
            ->assertSet('videoLoop', true)
            ->assertSet('videoControls', true)
            ->assertSet('videoRatio', '4/3')
            ->assertSee(__('catalog.video_edit_title'))
            ->assertSeeHtml('wire:click="removeEmbeddedVideo"')
            ->assertSee(__('catalog.video_save'))
            ->assertSee(__('catalog.video_card_note'));
    });
});

it('keeps the start second and the private hash when only an option is changed', function (string $stored, string $expected): void {
    videoDialog(function (Testable $dialog) use ($stored, $expected): void {
        $dialog
            ->call('openVideoEdit', 3, $stored, 'video-embed')
            ->set('videoLoop', true)
            ->call('insertVideo')
            ->assertDispatched('admin-editor-replace-video', fn (string $name, array $params): bool => $params['edit'] === 3
                && str_contains($params['html'], 'src="'.e($expected).'"')
                // what the editor says when it is done, or when the card is no longer in the text
                && $params['saved'] === __('catalog.video_saved') && $params['gone'] === __('catalog.video_gone'))
            ->assertNotDispatched('admin-editor-insert-html')
            ->assertSet('showVideoDialog', false)
            ->assertSet('videoEditing', null);
    });
})->with([
    'youtube start' => [EDIT_YT.'?rel=0&start=42', EDIT_YT.'?rel=0&loop=1&playlist=SxwkhMy4Ywo&start=42'],
    'vimeo hash' => [EDIT_VIMEO.'?h=abc123def0', EDIT_VIMEO.'?loop=1&h=abc123def0'],
    'protocol-relative' => ['//player.vimeo.com/video/123456789?controls=0', EDIT_VIMEO.'?loop=1&controls=0'],
]);

it('opens an address it does not recognise with an empty field and a plain message', function (string $src): void {
    videoDialog(function (Testable $dialog) use ($src): void {
        $dialog
            ->call('openVideoEdit', 1, $src, 'video-embed')
            ->assertOk()
            ->assertSet('showVideoDialog', true)
            ->assertSet('videoUrl', '')
            ->assertHasErrors('videoUrl')
            ->assertSee(__('catalog.video_unsupported'));
    });
})->with(['', 'https://evil.example.com/embed/abcde', 'javascript:alert(1)']);

it('takes only the offered frame shapes and a plain call', function (): void {
    videoDialog(function (Testable $dialog): void {
        $dialog
            ->call('openVideoEdit', 1, EDIT_YT, 'video-embed video-embed--9x9')
            ->assertSet('videoRatio', '16/9')
            ->call('closeVideoDialog')
            ->assertDispatched('admin-editor-video-closed')
            ->call('openVideoEdit', 'one', EDIT_YT, 'video-embed')
            ->assertSet('showVideoDialog', false)
            ->call('openVideoEdit', 2, ['x'], 'video-embed')
            ->assertSet('showVideoDialog', false);
    });
});

it('tells the editor to take out the pressed video', function (): void {
    videoDialog(function (Testable $dialog): void {
        $dialog
            ->call('openVideoEdit', 9, EDIT_YT, 'video-embed')
            ->call('removeEmbeddedVideo')
            ->assertDispatched('admin-editor-replace-video', edit: 9, html: null, gone: __('catalog.video_gone'))
            ->assertSet('showVideoDialog', false);
    });
});

it('refuses a browser that sets which video is being edited', function (): void {
    videoDialog(function (Testable $dialog): void {
        $dialog->call('openVideoEdit', 5, EDIT_YT, 'video-embed');

        expect(fn () => $dialog->set('videoEditing', 6))->toThrow(CannotUpdateLockedPropertyException::class);
    });
});

it('removes nothing when no video is being edited, and a new insert is not an edit', function (): void {
    videoDialog(function (Testable $dialog): void {
        $dialog
            ->call('removeEmbeddedVideo')
            ->assertNotDispatched('admin-editor-replace-video')
            ->call('openVideoEdit', 4, EDIT_YT, 'video-embed')
            ->call('openVideoDialog')
            ->assertSet('videoEditing', null)
            ->assertSet('videoUrl', '')
            ->assertDontSeeHtml('wire:click="removeEmbeddedVideo"')
            ->set('videoUrl', 'https://youtu.be/SxwkhMy4Ywo?t=42')
            ->call('insertVideo')
            ->assertDispatched('admin-editor-insert-html', html: VideoEmbed::html('https://youtu.be/SxwkhMy4Ywo'));
    });
});

it('refuses who may not use the library', function (string $method, array $arguments): void {
    videoDialog(function (Testable $dialog) use ($method, $arguments): void {
        $dialog->call($method, ...$arguments)->assertForbidden();
    }, ['catalog.view', 'catalog.manage']);
})->with([
    'open for edit' => ['openVideoEdit', [1, EDIT_YT, 'video-embed']],
    'remove' => ['removeEmbeddedVideo', []],
]);
