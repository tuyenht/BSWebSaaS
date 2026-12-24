<?php

use Illuminate\Support\Facades\File;

/*
 * A part that is loading is drawn with <x-bs-admin::skeleton>: the pulse, its stop under reduced motion
 * and its silence to a screen reader then change in one place. This test counts, per admin view, the
 * blocks written by hand. It is a ratchet: a view not listed may have none, a listed view may not gain
 * one, and when a view loses one its line is lowered (or removed) in the same change.
 */

/** View (relative to the admin views folder) => hand-written pulsing blocks. */
const ADMIN_HAND_BUILT_SKELETONS = [
    'livewire/entries/review-inbox.blade.php' => 7,
    'livewire/media/library.blade.php' => 3,
    'livewire/notifications.blade.php' => 3,
];

it('writes no loading block by hand beyond what the views already had', function (): void {
    $found = [];
    foreach (File::allFiles(base_path('app/Modules/Admin/resources/views')) as $file) {
        $view = str_replace('\\', '/', $file->getRelativePathname());
        if ($view === 'components/skeleton.blade.php') {
            continue;
        }
        $count = substr_count((string) preg_replace('/\{\{--.*?--\}\}/s', '', $file->getContents()), 'animate-pulse');
        if ($count > 0) {
            $found[$view] = $count;
        }
    }
    ksort($found);

    // Equal, not "at most": a count that went down must be written down, so it cannot creep back.
    expect($found)->toBe(ADMIN_HAND_BUILT_SKELETONS);
});
