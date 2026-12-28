<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;

/*
 * The topbar of the tenant admin sizes its controls by the shared tokens: each icon button is a
 * main control (40 at the default text size, 44 from the next size up) and 44 on touch; each row of
 * the language and account menus is a menu row (40 / 44 / 48 / 48, 48 on touch) at the user's text
 * size, never a fixed 14px.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/**
 * The rendered tenant admin shell, as an editor.
 */
function topbarShell(): HTMLDocument
{
    return HTMLDocument::createFromString(topbarHtml(), LIBXML_NOERROR);
}

/**
 * The rendered tenant admin shell's HTML, as an editor.
 */
function topbarHtml(): string
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    return (string) test()->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent();
}

it('sizes every topbar icon button as a main control, 44 on touch', function (): void {
    // The bell's panel hangs under the topbar: its own buttons are the panel's, not the bar's.
    $buttons = array_filter(
        iterator_to_array(topbarShell()->querySelectorAll('header.admin-topbar button[aria-label]')),
        fn (Element $button): bool => $button->closest('[role=dialog]') === null,
    );

    // menu (phone) · collapse (desktop) · phone search (the magnifier) · language · fullscreen · light/dark ·
    // notifications. The user block is its own slab (a 40/44 tile below 1024px). The magnifier opens the
    // board's full-screen search, which has its own ← (checked below), so no ✕ sits in the bar.
    $buttons = array_filter($buttons, fn (Element $button): bool => $button->getAttribute('aria-haspopup') !== 'true');
    expect($buttons)->toHaveCount(7);
    foreach ($buttons as $button) {
        $classes = explode(' ', (string) $button->getAttribute('class'));
        // The language button is the board's wide one (.tb-lb): a main control high, at least as wide, 44 on touch.
        $button->getAttribute('aria-label') === __('admin.language')
            ? expect($classes)->toContain('h-control', 'min-w-control', 'any-pointer-coarse:h-hit', 'any-pointer-coarse:min-w-hit')
            : expect($classes)->toContain('size-control', 'any-pointer-coarse:size-hit');
        expect($classes)->not->toContain('size-10');
    }
});

it('sizes the phone search dialog\'s buttons and field as 44px touch targets', function (): void {
    // The dialog is put at the end of the page (<template x-teleport>), so its markup is read from the
    // template's source: the DOM keeps a template's content out of querySelector's reach.
    $html = topbarHtml();
    $at = strpos($html, '<template x-teleport="body">');
    expect($at)->toBeInt();
    $dialog = HTMLDocument::createFromString('<!doctype html><body>'.substr($html, (int) $at + strlen('<template x-teleport="body">')), LIBXML_NOERROR)
        ->querySelector('[role=dialog]');
    expect($dialog)->toBeInstanceOf(Element::class);
    assert($dialog instanceof Element);

    // Board 01's phone search: ← «Đóng tìm kiếm» 44×44 and the field box 44 high; it only shows below 640px.
    // Its only other button is the lost answer's «Thử lại», the shared button: 44 on touch through its hit area.
    $buttons = iterator_to_array($dialog->querySelectorAll('button'));
    expect($buttons)->toHaveCount(2)
        ->and($buttons[0]->getAttribute('aria-label'))->toBe(__('admin.search_close'))
        ->and(explode(' ', (string) $buttons[0]->getAttribute('class')))->toContain('size-hit')->not->toContain('size-10')
        ->and(trim((string) $buttons[1]->textContent))->toBe(__('admin.search_page.retry'))
        ->and(explode(' ', (string) $buttons[1]->getAttribute('class')))->toContain('hit-area', 'min-h-control')->not->toContain('size-10');
    $field = $dialog->querySelector('input[type=search]')?->closest('label');
    expect($field)->toBeInstanceOf(Element::class);
    assert($field instanceof Element);
    expect(explode(' ', (string) $field->getAttribute('class')))->toContain('h-hit', 'text-lead');
});

it('sizes the language and account menu rows as menu rows at the user text size', function (): void {
    $rows = topbarShell()->querySelectorAll('header.admin-topbar [role=menu] [role=menuitem]');

    expect($rows->length)->toBeGreaterThanOrEqual(2);
    foreach ($rows as $row) {
        expect(explode(' ', (string) $row->getAttribute('class')))
            ->toContain('min-h-menu-row', 'any-pointer-coarse:min-h-menu-row-touch', 'text-body')
            ->not->toContain('text-sm');
    }
});
