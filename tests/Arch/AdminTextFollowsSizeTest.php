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
    'livewire/accept-invitation.blade.php' => 8,
    'livewire/forgot-password.blade.php' => 2,
    'livewire/reset-password.blade.php' => 1,
    // one or two initials in a round of fixed size; the full name or brand is written beside it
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

/** How many fixed text sizes a source writes: in a class (any variant), or in px in a style. */
function adminFixedTextSizes(string $blade): int
{
    $classes = (int) preg_match_all('/(?<![\w-])text-(?:\[(?:length:)?(?:\d*\.)?\d+(?:px|rem|em)\]|(?:xs|sm|base|lg|\d?xl)(?![\w-]))/', $blade);

    preg_match_all('/\sstyle="([^"]*)"/', $blade, $styles);

    return $classes + (int) preg_match_all('/font-size:\s*(?:\d*\.)?\d+px/', implode(';', $styles[1]));
}

it('counts a fixed text size however it is written', function (): void {
    expect(adminFixedTextSizes('<p class="text-[13px]">'))->toBe(1)
        ->and(adminFixedTextSizes('<p class="sm:text-[1rem] !text-[10.5px] [&_b]:text-[.92em]">'))->toBe(3)
        ->and(adminFixedTextSizes('<p class="text-xs md:text-sm text-2xl">'))->toBe(3)
        ->and(adminFixedTextSizes('<p style="margin:0;font-size: 12px">'))->toBe(1)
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

it('draws the waiting frame of the picture dialog in sizes that follow the member too', function (): void {
    $frame = (string) file_get_contents(resource_path('js/admin-picker-wait-frame.js'));

    expect($frame)->toContain('text-small')
        ->and(adminFixedTextSizes($frame))->toBe(0);
});
