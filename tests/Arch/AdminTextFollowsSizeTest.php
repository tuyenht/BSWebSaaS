<?php

declare(strict_types=1);

/*
 * Admin texts follow the member's text size: they take a text role (text-caption, text-small,
 * text-body, text-lead, text-heading, text-title in app.css), which adds --user-text-boost. A size
 * written by hand (text-[13px], style="font-size:13px") and Tailwind's own steps (text-xs, text-sm, text-base)
 * stay the same for everyone.
 */

/**
 * Fixed text sizes that stay, per view, each with its reason. The counts must match exactly: a new
 * one fails, and a removed one is taken off this list.
 */
const ADMIN_FIXED_TEXT_SIZES = [
    // the signed-out pages have their own text size, which zooms the whole card, these sizes included
    'livewire/accept-invitation.blade.php' => 6,
    'livewire/platform/staff/accept.blade.php' => 2,
    'partials/invitation-account-form.blade.php' => 2,
    'livewire/forgot-password.blade.php' => 2,
    'livewire/reset-password.blade.php' => 1,
    // the root size of a signed-out page, not of a text
    'layouts/auth.blade.php' => 1,
    'platform-intro.blade.php' => 1,
    // one or two initials in a round of fixed size: a mark, not a text to read; the full
    // name is beside it or on the button or link around it (the logo in the loading ring has none)
    'components/avatar.blade.php' => 3,
    'components/brand-logo.blade.php' => 1,
    'partials/topbar-user.blade.php' => 1,
    // the variable chip is sized in em, so it grows with the text it sits in
    'livewire/email-settings-sign.blade.php' => 1,
    'livewire/email-templates.blade.php' => 2,
    // a drawing of the public button's mark in a fixed disc; the button's own name says the channel
    'livewire/floating-contact-settings.blade.php' => 1,
    // the box around a network's icon, which has its own size; it holds no text
    'livewire/social-settings.blade.php' => 1,
];

/** How many fixed text sizes a source writes: in a class (any variant), or in px, rem or pt in a style. */
function adminFixedTextSizes(string $blade): int
{
    $classes = (int) preg_match_all('/(?<![\w-])text-(?:\[(?:length:)?(?:\d*\.)?\d+(?:px|rem|em|pt)\]|(?:xs|sm|base|lg|\d?xl)(?![\w-]))/', $blade);

    // a size that is its own words, not one inside calc(… + var(--user-text-boost))
    return $classes + (int) preg_match_all('/font-size:\s*(?:\d*\.)?\d+(?:px|rem|pt)/', $blade);
}

it('counts a fixed text size however it is written', function (): void {
    expect(adminFixedTextSizes('<p class="text-[13px]">'))->toBe(1)
        ->and(adminFixedTextSizes('<p class="sm:text-[1rem] !text-[10.5px] [&_b]:text-[.92em]">'))->toBe(3)
        ->and(adminFixedTextSizes('<p class="text-xs md:text-sm text-2xl">'))->toBe(3)
        ->and(adminFixedTextSizes('<p style="margin:0;font-size: 12px">'))->toBe(1)
        ->and(adminFixedTextSizes("<p style='font-size:.8rem'>"))->toBe(1)
        ->and(adminFixedTextSizes('<p class="text-caption text-[calc(1rem+var(--user-text-boost))] max-w-[13px] max-w-sm" style="font-size: {{ $size }}">'))->toBe(0);
});

it('writes no fixed text size in an admin view beyond the listed ones', function (): void {
    $root = app_path('Modules/Admin/resources/views');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $found = [];
    $scanned = 0;

    foreach ($files as $file) {
        if (! str_ends_with((string) $file, '.blade.php')) {
            continue;
        }
        $scanned++;
        $count = adminFixedTextSizes((string) file_get_contents((string) $file));
        if ($count > 0) {
            $found[str_replace($root.'/', '', (string) $file)] = $count;
        }
    }

    $listed = ADMIN_FIXED_TEXT_SIZES;
    ksort($found);
    ksort($listed);

    // the scan must see the views it guards
    expect($scanned)->toBeGreaterThan(50)
        ->and($found)->toBe($listed);
});

/**
 * Class lists where text-heading (a colour) stands beside another ink or twice: one was meant as the 18px size.
 *
 * @return list<string>
 */
function adminHeadingInkAsSize(string $blade): array
{
    preg_match_all('/class="([^"]*)"/s', (string) preg_replace('/\{\{.*?\}\}/s', '', $blade), $classes);
    $inks = '/(?<![\w:-])text-(?:heading|body-muted|body-text|primary-text|text-muted|text-strong|text|accent|white)(?![\w-])/';

    return array_values(array_filter(
        $classes[1],
        static fn (string $class): bool => preg_match('/(?<![\w:-])text-heading(?![\w-])/', $class) === 1 && preg_match_all($inks, $class) > 1,
    ));
}

it('never writes text-heading for a size: it is a colour', function (): void {
    expect(adminHeadingInkAsSize('<h1 class="text-heading font-semibold text-heading">'))->toHaveCount(1)
        ->and(adminHeadingInkAsSize("<i class=\"text-primary-text\n text-heading\">"))->toHaveCount(1)
        ->and(adminHeadingInkAsSize('<h2 class="text-lead text-heading">'))->toBe([])
        ->and(adminHeadingInkAsSize('<b class="{{ $on ? \'text-heading\' : \'text-body-muted\' }}">'))->toBe([]);

    $root = app_path('Modules/Admin/resources/views');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $wrong = [];

    foreach ($files as $file) {
        foreach (adminHeadingInkAsSize((string) file_get_contents((string) $file)) as $class) {
            $wrong[] = str_replace($root.'/', '', (string) $file).': '.$class;
        }
    }

    expect($wrong)->toBe([]);
});

it('keeps the admin scripts and styles on sizes that follow the member', function (): void {
    $found = [];
    $scripts = [...(array) glob(resource_path('js/admin-*.js')), ...(array) glob(resource_path('js/sweet-*.js'))];
    $styles = [...(array) glob(resource_path('css/admin-*.css')), resource_path('css/app.css')];

    foreach ([...$scripts, ...$styles] as $file) {
        // a comment may name a size; it follows a space, unlike a /* inside a path
        $count = adminFixedTextSizes((string) preg_replace('~(?:^|\s)/\*.*?\*/~ms', '', (string) file_get_contents((string) $file)));
        if ($count > 0) {
            $found[basename((string) $file)] = $count;
        }
    }

    expect(count($scripts))->toBeGreaterThan(10)
        ->and(count($styles))->toBeGreaterThan(10)
        // the sign on a square tool button of the editor, not a text
        ->and($found)->toBe(['admin-rich-editor.css' => 1]);
});

it('sizes the result message and the confirmation for every page that shows them', function (): void {
    $toast = (string) file_get_contents(resource_path('js/sweet-toast.js'));
    $styles = (string) file_get_contents(resource_path('css/admin-unsaved.css'));

    // in px: a rem would shrink on the signed-out pages, whose root size is 14px
    expect(str_contains($toast, 'font-size:calc(13px + var(--user-text-boost, 0px))'))->toBeTrue()
        ->and(preg_match('/\.swal2-popup:not\(\.swal2-toast\) \{[^}]*font-size: calc\(1rem \+ var\(--user-text-boost\)/', $styles))->toBe(1);
});

it('hangs the move menu of the picture dialog from the whole group on a phone', function (): void {
    $pane = (string) file_get_contents(app_path('Modules/Admin/resources/views/partials/media-picker-library-pane.blade.php'));

    expect(str_contains($pane, '<div class="relative ml-auto flex flex-wrap justify-end gap-1.5">'))->toBeTrue()
        ->and(str_contains($pane, '<div class="relative max-[639.98px]:static" x-data="{ open: false }"'))->toBeTrue();
});
