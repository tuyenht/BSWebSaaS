<?php

use Illuminate\Support\Facades\File;

/*
 * An admin screen draws its dialogs, its messages and its buttons with the shared components
 * (<x-bs-admin::modal>, <x-bs-admin::confirm-dialog>, <x-bs-admin::toast>, <x-bs-admin::button>):
 * those carry the focus trap and the way back, the timing and the "Hoàn tác" offer, the sizes and
 * every state, and change in one place. A Livewire view that builds its own copy keeps the old
 * look and behaviour when the shared part moves on. This test counts, per view under
 * app/Modules/Admin/resources/views/livewire/ (plus the few components and partials listed in
 * ADMIN_SCANNED_COMPONENTS, which hold a part that moved out of a Livewire view), the hand-built ones:
 *  - dialogs: an element with role="dialog" / role="alertdialog" or aria-modal;
 *  - message boxes: an element with role="status", role="alert" or aria-live (a plain live line
 *    and an error line count too: <x-bs-admin::alert> draws the box, the shared toast the message);
 *    aria-live="off" is not one: it keeps a part inside a live box (a countdown) from being read out;
 *  - buttons: a raw <button> or <a> carrying one of the button component's fill colours.
 *
 * The views below already had some when this test was written. It is a ratchet: a count may only
 * go down. A view not listed may have none; a listed view may not gain one; and when a view loses
 * one, its line here must be lowered (or removed) in the same change, so it cannot creep back. A
 * line's comment names what the shared parts do not draw there (an error line under a field, a
 * screen's error state as its board draws it).
 */

/** View (relative to the livewire folder) => [dialogs, message boxes, buttons]. */
const ADMIN_HAND_BUILT_PARTS = [
    // the sign-in surface's own error box (.auth-alert of the sign-in board), outside the admin frame
    'accept-invitation.blade.php' => [0, 3, 0],
    // two muted lines under the AI button, as the board draws them: «đang dịch…» while it works, and
    // what it answered (the block's message boxes are the shared alert)
    'consent-notice-settings.blade.php' => [0, 2, 0],
    // error lines under the inline name and slug fields
    'catalog/index.blade.php' => [0, 2, 0],
    // error lines under the panel's fields, the tree's error state and lines read out inside a shared alert
    // (its «+N» language panel moved into components/lang-panel.blade.php, counted on its own line below)
    'categories/index.blade.php' => [0, 5, 0],
    // a dashboard card's error line above its "Thử lại"
    'dashboard/card-error.blade.php' => [0, 1, 0],
    // «Lượt xem website»: its «Chọn ngày» box (a popover under its button, neither the modal nor the
    // drawer), the box's hint line and the card's own error line above its "Thử lại"
    'dashboard/views-chart.blade.php' => [1, 2, 0],
    // the error line under the signature's link address field (inside its small link box)
    'email-settings-sign.blade.php' => [0, 1, 0],
    // the template editor's question before another language or the list (the shared unsaved dialog's
    // look, .sx-ud): the draft lives in the browser, which the shared dialog (it counts wire:model
    // fields and calls the page's own save) does not read
    'email-templates.blade.php' => [1, 0, 0],
    // the page builder (board 27): the frame's scale line «Đang xem khung … ở tỷ lệ …%», its loading veil
    // and the frame's error read out, all drawn on the frame as the board draws them
    'entries/partials/builder/frame.blade.php' => [0, 3, 0],
    // «Nội dung lấy tự động» (board 27): a small box at the card clicked on the page, which stays usable
    // around it: neither the shared modal (dims the page, holds the focus) nor the drawer draws it
    'entries/partials/builder/bound-pop.blade.php' => [1, 0, 0],
    // «Mã trang» (board 27): a drawer over the full-screen builder, which the shared drawer (a layer under the
    // builder) cannot draw; its loading line, its error line and the paste report tinted as the board draws it
    'entries/partials/builder/code.blade.php' => [1, 3, 0],
    // «Trang này»: the red line under the counts when the page is past what a save accepts (board 27:819)
    'entries/partials/builder/page-card.blade.php' => [0, 1, 0],
    // the block library's «no block matches» line under the search, read out as the list empties
    'entries/partials/builder/rail.blade.php' => [0, 1, 0],
    // the builder itself: a full-screen layer over the editor with its own top bar and three columns,
    // which neither the modal (a dimmed, centred dialog) nor the drawer (a side panel) draws
    'entries/partials/builder/shell.blade.php' => [1, 0, 0],
    // the top bar's save state read out («Đã lưu …»), a live line beside the save button as the board draws it
    'entries/partials/builder/toolbar.blade.php' => [0, 1, 0],
    // error lines under the button editor's fields
    'entries/partials/button-action-error.blade.php' => [0, 1, 0],
    'entries/partials/workflow-status.blade.php' => [1, 0, 0],
    // the review inbox's reader: a pane beside the list on a wide screen that turns modal only while it
    // covers the whole screen below the two-pane width (design 17 .sp-detail), which neither the modal
    // (a dimmed, centred dialog) nor the drawer (a side panel) draws
    'entries/review-inbox.blade.php' => [1, 0, 0],
    // the line only a screen reader hears after a field moved: the place it stands at now
    'forms/editor.blade.php' => [0, 1, 0],
    // The floating contact screen is being redesigned; its channel error box moves to the shared alert with that work.
    'floating-contact-settings.blade.php' => [0, 1, 0],
    'login.blade.php' => [0, 1, 0],
    // the polite line under the button saying the account is being taken back (a hint, not a box)
    'not-me.blade.php' => [0, 1, 0],
    // the line under one invitation of the «Không phải tôi» result: withdrawn, or not (each inside its row)
    'partials/sent-invitations.blade.php' => [0, 2, 0],
    // the library's error state and its loading line, as board 12 draws them
    'media/library.blade.php' => [0, 2, 0],
    // the error line under the new folder's name field
    'media/library-new-folder.blade.php' => [0, 1, 0],
    // + the screen's error state (heading, words, "Thử lại", as its board draws it, not a tinted alert)
    'menus/index.blade.php' => [0, 5, 0],
    // the loading line and the error state, as the board draws them
    'platform/ai/index.blade.php' => [0, 2, 0],
    // the list's two loading lines (the first rows, older ones) and its error state, as the board draws them
    'platform/ai/requests.blade.php' => [0, 3, 0],
    'platform/audit/cleanup-dialog.blade.php' => [0, 2, 0],
    // + the list's error state
    'platform/audit/index.blade.php' => [0, 2, 0],
    // the screen's error state (heading, words, "Thử lại", as its board draws it, not a tinted alert)
    'platform/overview.blade.php' => [0, 1, 0],
    // the lists' error states
    'platform/plans/index.blade.php' => [0, 2, 0],
    // the same sign-in surface: the closed link, a refusal, and «signed in with another address»
    'platform/staff/accept.blade.php' => [0, 3, 0],
    // the filter line, the list's loading line and its error state
    'platform/staff/index.blade.php' => [0, 3, 0],
    // the line under the customer search saying there are more, or none, as its board draws it: plain small text
    'platform/promotions/partials/customers.blade.php' => [0, 1, 0],
    // the list's loading line, read out while it loads, as board 20 draws it
    'platform/support/index.blade.php' => [0, 1, 0],
    // the list's loading line and its error state, as board 04 draws them
    'platform/sites/index.blade.php' => [0, 2, 0],
    // the sign-in box's «Đang mở…» line, read out while the link is made, as board 20 draws it
    'platform/support/start-dialog.blade.php' => [0, 1, 0],
    // + the list's error state
    'platform/tenants/index.blade.php' => [0, 3, 0],
    // the role editor's three live lines its board draws inline: the note under a permission row, the
    // «Xem trước khi lưu» summary and the save bar's change count (each re-read as the draft changes)
    'roles/index.blade.php' => [0, 3, 0],
    // the live box around the shared alert: it stays while the alert in it changes, so each change is read out
    'settings/ai-voice.blade.php' => [0, 1, 0],
    // + the screen's error state
    'settings/domains-body.blade.php' => [0, 3, 0],
    // «Gói & mức dùng»: the skeleton card while the 30 days are read, and the board's one-line card with a
    // coloured edge (why a block is missing, or what holds for this website), which the shared alert does not draw
    'settings/plan-usage.blade.php' => [0, 1, 0],
    'settings/partials/plan-usage-notice.blade.php' => [0, 1, 0],
    // the line a screen reader hears when the address becomes the head office's: unseen, the note below it says the same to the eye
    'settings/place-row.blade.php' => [0, 1, 0],
    // «Không có nơi nào khớp» under the search of the places, plain small text read out as the list empties
    'settings/places.blade.php' => [0, 1, 0],
    // the line saying which role the clean-up list is kept to, with «Xem tất cả» in it that wraps under the
    // words on a phone (its board's .tv-clfl: plain text on a pale band, which the shared alert does not draw)
    'users/clean-up.blade.php' => [0, 1, 0],
    // the list's error state (its error lines are the shared field-error)
    'users/index.blade.php' => [0, 1, 0],
    // the invitations list's error state (heading, words, "Thử lại", as its board draws it)
    'users/invitations.blade.php' => [0, 1, 0],
    // + the screen's error state
    'workflow-settings.blade.php' => [4, 2, 0],
    // the top bar bell's panel (moved out of notification-bell.blade.php into the frame both planes
    // share): a popover under the bell (design 01 .ntf-pop) that turns modal only as a full screen
    // below 600px, which neither the modal (a dimmed, centred dialog) nor the drawer (a side panel)
    // draws; and its polite line saying the list has arrived (the admin has no page-wide polite
    // region, and a toast on every first opening would be noise)
    'partials/bell-frame.blade.php' => [1, 1, 0],
    // the «+N» language panel of the shared language bar and of the categories drawer: a popover on
    // each caller's own Alpine state (neither the modal nor the drawer), with its «no result» line
    'components/lang-panel.blade.php' => [1, 1, 0],
];

/**
 * Components and partials (relative to the admin views folder) scanned with the Livewire views: each
 * holds a part a Livewire view used to draw itself, so moving it there must not drop it from the count.
 */
const ADMIN_SCANNED_COMPONENTS = ['components/lang-panel.blade.php', 'partials/bell-frame.blade.php'];

/** The fill colours of components/button.blade.php (its solid tones; the soft and outline tones fill with them on hover). */
const ADMIN_BUTTON_FILLS = '/(?<![\w-])bg-admin-(?:primary|secondary-solid|success-solid|info-solid|warning|danger-solid|dark|light)(?![\w\/-])/';

/**
 * [dialogs, message boxes, buttons] hand-built in one view. Blade comments are left out; a tag is
 * read whole even when an attribute value holds a ">" (an Alpine expression); a component tag
 * (<x-…>) is the shared part, not a copy of it.
 *
 * @return array{0: int, 1: int, 2: int}
 */
function adminHandBuiltParts(string $source): array
{
    $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
    preg_match_all('/<([a-zA-Z][\w:.-]*)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/s', $source, $tags, PREG_SET_ORDER);

    $counts = [0, 0, 0];
    foreach ($tags as [, $name, $attributes]) {
        if (str_starts_with($name, 'x-')) {
            continue;   // a component tag: the shared part itself
        }
        if (preg_match('/\brole\s*=\s*["\'](?:alert)?dialog["\']|\baria-modal\b/', $attributes) === 1) {
            $counts[0]++;
        }
        if (preg_match('/\brole\s*=\s*["\'](?:status|alert)["\']|\baria-live\b(?!\s*=\s*["\']off["\'])/', $attributes) === 1) {
            $counts[1]++;
        }
        if (in_array(strtolower($name), ['button', 'a'], true) && preg_match(ADMIN_BUTTON_FILLS, $attributes) === 1) {
            $counts[2]++;
        }
    }

    return $counts;
}

it('reads hand-built dialogs, message boxes and buttons, and only those', function (): void {
    expect(adminHandBuiltParts(<<<'BLADE'
        {{-- <div role="dialog"> in a comment --}}
        <div x-show="open && n > 1" role="dialog" aria-modal="true"></div>
        <div role="alertdialog"></div>
        <p role="status">Đang tải</p><span aria-live="polite"></span><div role="alert">Lỗi</div>
        <span aria-live="off" x-text="left"></span>
        <button type="button" class="rounded bg-admin-danger-solid px-3 text-white">Xóa</button>
        <a href="/" class="hover:bg-admin-primary text-accent">Mở</a>
        <span class="bg-admin-primary text-white">Nhãn</span>
        <button class="bg-admin-primary/10 bg-admin-primary-soft">Mềm</button>
        <x-bs-admin::modal role="dialog" />
        <x-bs-admin::alert color="danger">Lỗi</x-bs-admin::alert>
        BLADE))->toBe([2, 3, 2]);
});

it('builds no more dialogs, message boxes or buttons by hand than the views already had', function (): void {
    $root = base_path('app/Modules/Admin/resources/views/livewire');
    $found = [];
    foreach (File::allFiles($root) as $file) {
        if (str_ends_with($file->getFilename(), '.blade.php')) {
            $counts = adminHandBuiltParts($file->getContents());
            if ($counts !== [0, 0, 0]) {
                $found[str_replace('\\', '/', $file->getRelativePathname())] = $counts;
            }
        }
    }
    foreach (ADMIN_SCANNED_COMPONENTS as $component) {
        $counts = adminHandBuiltParts(File::get(base_path('app/Modules/Admin/resources/views/'.$component)));
        if ($counts !== [0, 0, 0]) {
            $found[$component] = $counts;
        }
    }
    $problems = [];
    foreach (array_keys($found + ADMIN_HAND_BUILT_PARTS) as $view) {
        $now = $found[$view] ?? [0, 0, 0];
        $allowed = ADMIN_HAND_BUILT_PARTS[$view] ?? [0, 0, 0];
        foreach (['dialogs', 'message boxes', 'buttons'] as $i => $what) {
            if ($now[$i] > $allowed[$i]) {
                $problems[] = "{$view}: {$now[$i]} hand-built {$what}, {$allowed[$i]} allowed — use the shared component";
            } elseif ($now[$i] < $allowed[$i]) {
                $problems[] = "{$view}: {$what} went down to {$now[$i]} — lower its line in ADMIN_HAND_BUILT_PARTS";
            }
        }
    }

    expect($problems)->toBe([]);
});

it('sends a field when it is left, not with the next click', function (): void {
    $silent = [];
    foreach (File::allFiles(base_path('app/Modules')) as $file) {
        // `wire:model.blur` alone keeps the text in the browser: the field's check would wait for another request
        if (str_ends_with($file->getFilename(), '.blade.php') && preg_match('/wire:model(?![^\s=]*\.live\b)[^\s=]*\.blur\b/', $file->getContents()) === 1) {
            $silent[] = str_replace('\\', '/', $file->getRelativePathname());
        }
    }

    expect($silent)->toBe([]);
});
