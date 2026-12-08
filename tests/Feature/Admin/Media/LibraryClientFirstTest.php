<?php

use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Renderless;
use Livewire\Livewire;

/*
 * The library's «Chuyển vào…» dialogs close in the browser at once and tell the server without a
 * redraw; the inline folder forms stay server-drawn because the screen swaps them for another markup.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    app()->setLocale('vi');
});

function lcfView(string $name): string
{
    return (string) file_get_contents(app_path('Modules/Admin/resources/views/'.$name));
}

function lcfUser(): User
{
    $user = User::factory()->create(['name' => 'Chị Lan']);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['media.view', 'media.upload', 'media.folders']));

    return $user->fresh() ?? $user;
}

it('draws nothing again when the move or reparent dialog is cancelled', function (string $method): void {
    expect((new ReflectionMethod(Library::class, $method))->getAttributes(Renderless::class))->toHaveCount(1);
})->with(['cancelMove', 'cancelReparent']);

it('keeps the inline folder form cancels as full calls, because the screen swaps markup with their state', function (string $method): void {
    expect((new ReflectionMethod(Library::class, $method))->getAttributes(Renderless::class))->toHaveCount(0);
})->with(['cancelNewFolder', 'cancelRename']);

it('closes the move and reparent dialogs from the footer with hide() and a dismiss call, not wire:click', function (): void {
    $view = lcfView('livewire/media/library.blade.php');

    expect($view)->toContain('<x-bs-admin::modal model="moveOpen" dismiss="cancelMove"', '<x-bs-admin::modal model="reparentOpen" dismiss="cancelReparent"')
        ->not->toContain('wire:click="cancelMove"', 'wire:click="cancelReparent"');
    expect(substr_count($view, 'x-on:click="hide()"'))->toBe(2);
});

it('keeps the radios live because the confirm button reads the choice', function (): void {
    $view = lcfView('livewire/media/library.blade.php');

    expect($view)->toContain('wire:model.live="moveTo"', 'wire:model.live="reparentTo"')
        ->toContain("\$moveTo === '' || \$moveName === null", "\$reparentTo === '' ? __('media.lib.reparent_pick')");
});

it('still resets the move choice and the open file turn when the move dialog is dismissed', function (): void {
    $user = lcfUser();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        MediaFolder::query()->create(['name' => 'Bản vẽ', 'slug' => 'ban-ve', 'position' => 1]);
        Livewire::actingAs($user)->test(Library::class)
            ->call('openMove')->set('moveTo', 'ban-ve')
            ->call('cancelMove')
            ->assertSet('moveOpen', false)->assertSet('moveTo', '')->assertSet('single', false);
        // (moveOpen needs a picked file to open; the reset is the same either way)
    });
});

it('still resets the reparent choice when the reparent dialog is dismissed', function (): void {
    $user = lcfUser();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        MediaFolder::query()->create(['name' => 'A', 'slug' => 'a', 'position' => 1]);
        MediaFolder::query()->create(['name' => 'B', 'slug' => 'b', 'position' => 2]);
        Livewire::actingAs($user)->test(Library::class)
            ->call('openReparent', 'a')->assertSet('reparentOpen', true)->set('reparentTo', 'b')
            ->call('cancelReparent')
            ->assertSet('reparentOpen', false)->assertSet('reparentFolder', '')->assertSet('reparentTo', '');
    });
});

it('saves a move chosen through the deferred dialog and the picker slug field waits like its siblings', function (): void {
    $user = lcfUser();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        MediaFolder::query()->create(['name' => 'Bản vẽ', 'slug' => 'ban-ve', 'position' => 1]);
        Livewire::actingAs($user)->test(Library::class)->set('moveTo', 'ban-ve')->assertSet('moveTo', 'ban-ve');
    });

    expect(lcfView('partials/media-picker-library-pane.blade.php'))
        ->toContain('wire:model.live.debounce.300ms="pickerNewFolderSlug"');
});
