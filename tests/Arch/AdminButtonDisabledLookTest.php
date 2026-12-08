<?php

/*
 * The shared button (components/button.blade.php) already dims itself and shows the not-allowed
 * cursor when it is aria-disabled. A view that adds `aria-disabled:opacity-60` on an
 * <x-bs-admin::button> only repeats that look and drifts when the component changes. A raw
 * <button> has no such default and may carry it.
 */

it('never repeats the disabled look on the shared admin button', function () {
    $offenders = [];
    $roots = array_merge(glob(app_path('Modules/*/resources/views'), GLOB_ONLYDIR) ?: [], [resource_path('views')]);

    foreach ($roots as $root) {
        if (! is_dir($root)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! str_ends_with((string) $file, '.blade.php')) {
                continue;
            }
            $source = (string) file_get_contents((string) $file);
            // The opening tag, quote-aware: an attribute may hold ">" inside a string or "=>" in PHP.
            preg_match_all('/<x-bs-admin::button\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $source, $tags, PREG_OFFSET_CAPTURE);

            foreach ($tags[0] as [$tag, $offset]) {
                if (preg_match('/(?<![\w-])(?:[\w-]+:)*aria-disabled:opacity-60(?![\w-])/', $tag)) {
                    $line = substr_count($source, "\n", 0, $offset) + 1;
                    $offenders[] = str_replace(base_path().'/', '', (string) $file).':'.$line;
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
