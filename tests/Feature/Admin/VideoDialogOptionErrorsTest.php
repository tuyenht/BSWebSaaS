<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Livewire\Livewire;

/*
 * The video dialog names a frame shape it does not offer (only a tampered request sends one) in plain
 * words next to the options, in every language, and inserts nothing.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

it('shows a tampered frame shape in plain words, not the validator field name', function (string $locale): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor, $locale): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        app()->setLocale($locale);

        $dialog = Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->call('openVideoDialog')
            ->set('videoUrl', 'https://www.youtube.com/watch?v=SxwkhMy4Ywo')
            ->set('videoRatio', '9/1')
            ->call('insertVideo')
            ->assertHasErrors('videoRatio')
            ->assertNotDispatched('admin-editor-insert-html')
            ->assertSet('showVideoDialog', true);

        $words = __('catalog.video_ratio_invalid');
        expect($words)->not->toBe('catalog.video_ratio_invalid')->not->toContain('videoRatio');
        $dialog->assertSeeHtml(e($words));
    });
})->with(['vi', 'en', 'zh', 'ja']);

it('the dialog clears the option line when closed and opened again', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        app()->setLocale('vi');

        Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->call('openVideoDialog')
            ->set('videoUrl', 'https://www.youtube.com/watch?v=SxwkhMy4Ywo')
            ->set('videoRatio', '9/1')
            ->call('insertVideo')
            ->assertHasErrors('videoRatio')
            ->call('closeVideoDialog')
            ->call('openVideoDialog')
            ->assertHasNoErrors('videoRatio')
            ->assertDontSeeHtml(e(__('catalog.video_ratio_invalid')));
    });
});
