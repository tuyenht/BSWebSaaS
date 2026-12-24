<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * One short value for the code running: a hash of the application's own files (its classes and views, the
 * language files, the locked packages). For the key of anything drawn by that code and kept: a release that
 * changes a sentence, a view or a figure's format, or a rollback, then never meets what the other one kept.
 * Worked out once in the life of a process (some tens of milliseconds): a release reloads the workers.
 */
final class ReleaseStamp
{
    /** Of the files on disk, never of a request: the same for every website and visitor. */
    private static ?string $current = null;

    public static function current(): string
    {
        return self::$current ??= self::of([app_path(), lang_path(), base_path('composer.lock')]);
    }

    /** @param  list<string>  $paths  files and directories; one that does not exist counts for nothing */
    public static function of(array $paths): string
    {
        $files = [];
        foreach ($paths as $path) {
            if (is_file($path)) {
                $files[] = $path;
            } elseif (is_dir($path)) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file instanceof SplFileInfo && $file->isFile()) {
                        $files[] = $file->getPathname();
                    }
                }
            }
        }
        sort($files, SORT_STRING);

        $hash = hash_init('xxh128');
        foreach ($files as $file) {
            hash_update($hash, $file."\0".hash_file('xxh128', $file)."\0");
        }

        return hash_final($hash);
    }
}
