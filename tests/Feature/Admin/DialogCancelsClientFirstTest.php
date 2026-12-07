<?php

use App\Modules\Admin\Livewire\Blocks\Library as BlockLibrary;
use App\Modules\Admin\Livewire\Entries\ReviewInbox;
use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Admin\Livewire\Roles\Index as RolesIndex;
use App\Modules\Admin\Livewire\Settings\Domains;
use App\Modules\Admin\Livewire\Settings\Redirects;
use App\Modules\Admin\Livewire\Users\Index as UsersIndex;
use Livewire\Attributes\Renderless;

/*
 * A dialog's own footer button closes it in the browser first (the modal's hide()), and the host's
 * reset runs after that without drawing the page again when nothing outside the dialog shows it.
 */

function cancelView(string $path): string
{
    return (string) file_get_contents(app_path('Modules/Admin/resources/views/'.$path));
}

it('draws nothing again when these dialogs are closed', function (string $class, string $method): void {
    expect((new ReflectionMethod($class, $method))->getAttributes(Renderless::class))->toHaveCount(1);
})->with([
    'domains: add' => [Domains::class, 'closeAdd'],
    'redirects: editor' => [Redirects::class, 'closeEditor'],
    'members: role explanation' => [UsersIndex::class, 'closeExplain'],
    'blocks: form' => [BlockLibrary::class, 'closeForm'],
    'blocks: usage' => [BlockLibrary::class, 'closeUsage'],
    'inbox: retention' => [Inbox::class, 'cancelRetention'],
    'inbox: export' => [Inbox::class, 'cancelExport'],
    'review inbox: failed list' => [ReviewInbox::class, 'dismissBulk'],
]);

it('keeps the full call where something outside the dialog or a secret-free drawer is drawn from it', function (string $class, string $method): void {
    expect((new ReflectionMethod($class, $method))->getAttributes(Renderless::class))->toHaveCount(0);
})->with([
    'review inbox: reason dialog (error alert beside it)' => [ReviewInbox::class, 'closeNote'],
    'members: invite (leave guard counts it)' => [UsersIndex::class, 'closeInvite'],
    'members: panel is a drawer drawn by the server' => [UsersIndex::class, 'closePanel'],
    'roles: explain is a drawer drawn by the server' => [RolesIndex::class, 'closeExplain'],
]);

it('closes these dialogs from the footer in the browser, through the modal\'s dismiss', function (string $view, string $model, string $method): void {
    $html = cancelView($view);

    expect($html)->toContain('model="'.$model.'" dismiss="'.$method.'"')
        ->not->toContain('wire:click="'.$method.'"');
})->with([
    ['livewire/settings/domains-body.blade.php', 'addOpen', 'closeAdd'],
    ['livewire/settings/redirects.blade.php', 'edOpen', 'closeEditor'],
    ['livewire/users/index.blade.php', 'explainOpen', 'closeExplain'],
    ['livewire/blocks/library.blade.php', 'formOpen', 'closeForm'],
    ['livewire/blocks/library.blade.php', 'usageOpen', 'closeUsage'],
    ['livewire/forms/partials/retention-dialog.blade.php', 'retentionOpen', 'cancelRetention'],
    ['livewire/forms/partials/export-dialog.blade.php', 'exportOpen', 'cancelExport'],
]);

it('hides the dialog first and then makes the full call for the reason and invite dialogs', function (): void {
    expect(cancelView('livewire/entries/review-inbox.blade.php'))->toContain('@click="hide(); $wire.closeNote()"')->not->toContain('wire:click="closeNote"')
        ->and(cancelView('livewire/users/index.blade.php'))->toContain('@click="hide(); $wire.closeInvite()"')->not->toContain('wire:click="closeInvite"');
});

it('hides the failed-list band in the browser and keys it by run, so the next run shows again', function (): void {
    $html = cancelView('livewire/entries/review-inbox.blade.php');

    expect($html)->toContain('x-on:click="gone = true; $wire.dismissBulk()"', 'wire:key="bulk-failed-{{ $bulkRun }}"')
        ->not->toContain('wire:click="dismissBulk"')
        ->and($html)->toContain('data-repeat wire:click="step(-1)"', 'data-repeat wire:click="step(1)"');
});

it('keeps the role checkboxes and scope pickers live because the summary and the scope rows draw from them', function (): void {
    $users = cancelView('livewire/users/index.blade.php');
    $axis = cancelView('livewire/users/scope-axis.blade.php');

    expect($users)->toContain('wire:model.live="panelRoles"', 'wire:model.live="inviteRoles"')
        ->and($axis)->toContain('wire:model.live="{{ $prefix }}Scope.{{ $ax }}"', 'wire:model.live="{{ $prefix }}Categories.{{ $ax }}"');
});
