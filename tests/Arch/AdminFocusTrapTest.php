<?php

use Illuminate\Support\Facades\File;

/*
 * A dialog's box is drawn at the next animation frame after its flag turns true, and x-trap tries to
 * take the focus on its own clock: when the frame is late the focus is lost, and Enter presses what is
 * behind the dialog. So a trap that takes the focus waits for the box: x-trap="$drawn(…)"
 * (resources/js/admin-drawn-trap.js). A trap with .noautofocus moves no focus, its screen does that.
 */

it('starts every focus-taking trap of the admin once its box is drawn', function (): void {
    $seen = 0;
    $violations = [];
    foreach (File::allFiles(app_path('Modules')) as $file) {
        if (! str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }
        preg_match_all('/(?<![\w-])x-trap((?:\.[a-z]+)*)\s*=\s*(["\'])(.*?)\2/s', File::get($file->getPathname()), $traps, PREG_SET_ORDER);
        foreach ($traps as [$attribute, $modifiers, , $expression]) {
            $seen++;
            if (! in_array('noautofocus', explode('.', $modifiers), true) && ! str_starts_with($expression, '$drawn(')) {
                $violations[] = $file->getRelativePathname().': '.$attribute;
            }
        }
    }

    expect($violations)->toBe([])->and($seen)->toBeGreaterThan(10);
});

it('gives the focus to a box only once it is drawn where a screen moves it itself', function (): void {
    $editor = File::get(app_path('Modules/Admin/resources/views/livewire/entries/editor.blade.php'));
    $drawn = 'requestAnimationFrame(() => requestAnimationFrame(() => ';

    // «Thêm danh mục»: its field on the way in, its button on the way out
    expect($editor)->toContain($drawn.'(this.phone() ? this.$refs.casX : this.$refs.casIn)?.focus()))')
        ->toContain($drawn.'this.$refs.casOpen?.focus()))')
        // the page preview's «Đóng» is the trap's first pick
        ->and(File::get(app_path('Modules/Admin/resources/views/components/preview-dialog.blade.php')))->toMatch('/data-site-preview-close autofocus\b/');
});
