<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/*
 * The stylesheet of the sign-in pages is a plain file, kept by browsers under its address: the number after
 * `?v=` is what makes them fetch a changed one. A page left on an older number is drawn with the old rules.
 */
it('asks for the sign-in stylesheet under one number on every page that uses it', function (): void {
    $asked = [];
    foreach ([app_path(), resource_path('views')] as $folder) {
        foreach (File::allFiles($folder) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')
                && preg_match_all('/<link\b.*?assets\/css\/auth\.css(.*?)"/s', $file->getContents(), $links) > 0) {
                foreach ($links[1] as $rest) {
                    $asked[$file->getRelativePathname()] = preg_match('/\?v=(\d+)$/', $rest, $number) === 1 ? $number[1] : 'no number';
                }
            }
        }
    }

    // the layout of the sign-in pages, the page before them, and the screens an outside application opens
    expect(count($asked))->toBeGreaterThanOrEqual(3)
        ->and(array_unique(array_values($asked)))->toHaveCount(1, json_encode($asked, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))
        ->and($asked)->not->toContain('no number');
});
