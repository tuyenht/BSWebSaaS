<?php

use App\Modules\Admin\Livewire\Blocks\Library as BlockLibrary;
use App\Modules\Admin\Livewire\Concerns\EditsButtonActions;
use App\Modules\Admin\Livewire\Concerns\EditsPendingChange;
use App\Modules\Admin\Livewire\Concerns\WithMediaLibraryPicker;
use App\Modules\Admin\Livewire\EmailTemplates;
use App\Modules\Admin\Livewire\Entries\Editor as EntryEditor;
use App\Modules\Admin\Livewire\Entries\ReviewChanges;
use App\Modules\Admin\Livewire\Forms\FormList;
use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Admin\Livewire\LanguageSettings;
use App\Modules\Admin\Livewire\Media\Library as MediaLibrary;
use App\Modules\Admin\Livewire\Platform\Support\Index as SupportIndex;
use App\Modules\Admin\Livewire\Roles\Index as RolesIndex;
use App\Modules\Admin\Livewire\SeoSettings;
use App\Modules\Admin\Livewire\Settings\Domains;
use App\Modules\Admin\Livewire\Settings\Permalinks;
use App\Modules\Admin\Livewire\Settings\Redirects;
use App\Modules\Admin\Livewire\SocialSettings;
use App\Modules\Admin\Livewire\Users\Concerns\ManagesInvitations;
use App\Modules\Admin\Livewire\Users\Index as UsersIndex;
use App\Modules\Admin\Support\DialogLock;
use Illuminate\Support\Facades\Blade;
use Livewire\Attributes\Renderless;

/*
 * Closing a dialog never waits for the server. A form dialog (<x-bs-admin::modal model=…>) hides at
 * once and sets its flag back without a request of its own (the server reads it with the next one);
 * a host that must act on the close at once names a `dismiss` method, called after the dialog is
 * hidden. A question (<x-bs-admin::confirm-dialog model=…>) hides at once on «Hủy», Escape or the
 * backdrop, then calls the host's cancel, which draws nothing because it only resets the question.
 */

it('hides a form dialog in the browser and hands the closed flag to the next request', function (): void {
    $html = html_entity_decode(Blade::render('<x-bs-admin::modal model="editOpen" title="Sửa"><p>Nội dung</p></x-bs-admin::modal>'), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain("\$wire.entangle('editOpen')")
        ->not->toContain("\$wire.entangle('editOpen').live")
        ->toContain("hide() { if (this.\$root.getAttribute('aria-busy') !== 'true') { this.open = false; } }");
});

it('calls the host\'s dismiss method once the form dialog is hidden', function (): void {
    $html = html_entity_decode(Blade::render('<x-bs-admin::modal model="csvOpen" dismiss="closeCsv" title="Nhập"><p>Tệp</p></x-bs-admin::modal>'), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain('this.open = false; this.$wire.closeCsv(); }');

    $redirects = (string) file_get_contents(app_path('Modules/Admin/resources/views/livewire/settings/redirects.blade.php'));
    expect($redirects)->toContain('<x-bs-admin::modal model="csvOpen" dismiss="closeCsv"');
});

it('lets the page behind scroll again when the host takes an open dialog out of the page', function (): void {
    $form = html_entity_decode(Blade::render('<x-bs-admin::modal state="pick" close="pick = null" title="Chọn"><p>Nội dung</p></x-bs-admin::modal>'), ENT_QUOTES | ENT_HTML5);
    $question = html_entity_decode(Blade::render('<x-bs-admin::confirm-dialog model="asking" title="Xóa?" ok="Xóa" confirm="confirmAsk" cancel="cancelAsk"><p>Một dòng</p></x-bs-admin::confirm-dialog>'), ENT_QUOTES | ENT_HTML5);

    // one rule for both: a dialog closed, replaced or taken away under another one leaves the page locked.
    // The question counts among the open dialogs, and nothing else in either lets the page go
    foreach ([$form, $question] as $html) {
        expect($html)->toContain(DialogLock::RELEASE)
            ->toContain('data-bs-modal')
            ->toContain("x-effect=\"if (open) { document.body.style.overflow = 'hidden'; } else { unlock(); }\"")
            ->and(substr_count($html, 'document.body.style.overflow'))->toBe(2);
    }
});

it('takes the focus into a dialog only once its box is drawn', function (): void {
    $form = html_entity_decode(Blade::render('<x-bs-admin::modal model="editOpen" title="Sửa"><p>Nội dung</p></x-bs-admin::modal>'), ENT_QUOTES | ENT_HTML5);
    $question = html_entity_decode(Blade::render('<x-bs-admin::confirm-dialog state="ask" confirm="askOk()" cancel="askNo()"><p>Một dòng</p></x-bs-admin::confirm-dialog>'), ENT_QUOTES | ENT_HTML5);

    foreach ([$form, $question] as $html) {
        expect($html)->toContain('x-trap="$drawn(open)"');
    }
});

it('keeps the opener of a dialog the server opens, though its button was turned off meanwhile', function (): void {
    $form = html_entity_decode(Blade::render('<x-bs-admin::modal model="editOpen" title="Sửa"><p>Nội dung</p></x-bs-admin::modal>'), ENT_QUOTES | ENT_HTML5);
    $question = html_entity_decode(Blade::render('<x-bs-admin::confirm-dialog model="asking" title="Xóa?" ok="Xóa" confirm="confirmAsk" cancel="cancelAsk"><p>Một dòng</p></x-bs-admin::confirm-dialog>'), ENT_QUOTES | ENT_HTML5);

    foreach ([$form, $question] as $html) {
        expect($html)->toContain('this.opener = window.bsOpener?.(this.$root)')
            // and it is given the focus back when the dialog closes, once the focus trap has let go
            ->toContain('window.bsFocusBack?.(this.$root, () => back)');
    }
});

it('gives the focus back after the trap in every dialog that keeps its opener itself', function (): void {
    $stale = (string) file_get_contents(app_path('Modules/Admin/resources/views/partials/stale-question.blade.php'));

    foreach ([$stale, EntryEditor::REFUSAL_REFOCUS] as $data) {
        expect($data)->toContain('window.bsFocusBack?.(this.$root, () => ')
            ->not->toContain('.focus()'); // a focus of its own, while the trap is on, is pulled back into the dialog
    }
});

it('lets the page scroll after a drawer goes only when no dialog is open', function (): void {
    $html = html_entity_decode(Blade::render('<x-bs-admin::drawer title="Chi tiết" close="closeDrawer"><p>Nội dung</p></x-bs-admin::drawer>'), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain('destroy() { '.DialogLock::FREE)
        ->not->toContain("document.body.style.overflow = '';");
});

it('hides a question in the browser before its cancel reaches the server, and shows it again when the server asks again', function (): void {
    $html = html_entity_decode(Blade::render('<x-bs-admin::confirm-dialog model="asking" title="Xóa?" ok="Xóa" confirm="confirmAsk" cancel="cancelAsk"><p>Một dòng</p></x-bs-admin::confirm-dialog>'), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain("flag: \$wire.entangle('asking').live, shut: false, get open() { return !! this.flag && ! this.shut; }")
        ->toContain("this.\$watch('flag', (v) => { if (v) { this.shut = false; } })")
        ->toContain('dismiss() { this.shut = true; this.$wire.cancelAsk().catch(() => { this.shut = false; }); }')
        ->toContain('x-show="open"', 'x-trap="$drawn(open)"', '@keydown.escape.window="open && (dismiss())"', '@click="dismiss()"', 'x-on:click="dismiss()"')
        ->not->toContain('wire:click="cancelAsk"');
});

it('keeps a browser-state question as it was', function (): void {
    $html = html_entity_decode(Blade::render('<x-bs-admin::confirm-dialog state="ask" confirm="askOk()" cancel="askNo()"><p>Một dòng</p></x-bs-admin::confirm-dialog>'), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain('@keydown.escape.window="open && (askNo())"', '@click="askNo()"')
        ->not->toContain('dismiss()');
});

it('draws nothing again when a question is cancelled or the picker is closed', function (string $class, string $method): void {
    $attributes = (new ReflectionMethod($class, $method))->getAttributes(Renderless::class);

    expect($attributes)->toHaveCount(1);
})->with([
    'languages' => [LanguageSettings::class, 'cancelAsk'],
    'email templates' => [EmailTemplates::class, 'cancelReset'],
    'search engines' => [SeoSettings::class, 'cancelHide'],
    'social sign-in' => [SocialSettings::class, 'cancelAsk'],
    'pending change: apply / discard' => [EditsPendingChange::class, 'cancelChangeAsk'],
    'pending change: reload' => [EditsPendingChange::class, 'keepTypedText'],
    'redirects: purge' => [Redirects::class, 'cancelPurge'],
    'redirects: import' => [Redirects::class, 'closeCsv'],
    'permalinks' => [Permalinks::class, 'cancelConfirm'],
    'domains' => [Domains::class, 'cancelConfirm'],
    'roles' => [RolesIndex::class, 'cancelAsk'],
    'support sessions' => [SupportIndex::class, 'cancelEnd'],
    'members: remove' => [UsersIndex::class, 'cancelRemove'],
    'members: revoke' => [ManagesInvitations::class, 'cancelRevoke'],
    'media: folder' => [MediaLibrary::class, 'cancelDeleteFolder'],
    'media: trash' => [MediaLibrary::class, 'cancelTrash'],
    'media: purge' => [MediaLibrary::class, 'cancelPurge'],
    'forms' => [FormList::class, 'cancelDelete'],
    'shared blocks' => [BlockLibrary::class, 'cancelDelete'],
    'inbox' => [Inbox::class, 'cancelErase'],
    'review changes' => [ReviewChanges::class, 'closeChange'],
    'media picker' => [WithMediaLibraryPicker::class, 'closeImagePicker'],
    'entry editor: stale question' => [EntryEditor::class, 'closeStale'],
    'entry editor: refused change' => [EditsPendingChange::class, 'closeRefusal'],
    'block button: file dialog' => [EditsButtonActions::class, 'closeButtonFilePicker'],
]);
