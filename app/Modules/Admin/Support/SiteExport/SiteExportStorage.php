<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

/**
 * Where a website's exports are kept for their KEEP_HOURS: the private disk `exports` (filesystems.php,
 * never served by the public media Worker), under `exports/{site ulid}/{export ulid}`, and `-{n}` after it for
 * the second file of an export and each further one. The key names nothing of the website, and the object
 * is written as a download, never a page.
 */
final class SiteExportStorage
{
    public const string DISK = 'exports';

    /** How long a file is offered after it was made. */
    public const int KEEP_HOURS = 24;

    /** How long a download link opens the file: the store reads it when the download starts. */
    public const int LINK_SECONDS = 60;

    /** Written with every object, as LeadFileStorage does. */
    private const array OBJECT_OPTIONS = [
        'mimetype' => 'application/octet-stream',
        'ContentType' => 'application/octet-stream',
        'ContentDisposition' => 'attachment',
        'visibility' => 'private',
    ];

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /** @param  int  $file  which file of the export, from 1 */
    public static function key(string $siteUlid, string $exportUlid, int $file = 1): string
    {
        if (preg_match('/\A[0-9A-Za-z]{26}\z/', $siteUlid) !== 1 || preg_match('/\A[0-9A-Za-z]{26}\z/', $exportUlid) !== 1) {
            throw new LogicException('An export key is made of two ulids.');
        }

        return self::ofFile('exports/'.$siteUlid.'/'.$exportUlid, $file);
    }

    /** The key of file $file of the export whose first file is under $first (site_exports.storage_key). */
    public static function ofFile(string $first, int $file): string
    {
        if ($file < 1) {
            throw new LogicException('The files of an export are numbered from 1.');
        }

        return $file === 1 ? $first : $first.'-'.$file;
    }

    /** Delete files 1 to $last of the export whose first file is under $first; whether all of them are gone now. */
    public static function deleteFiles(string $first, int $last): bool
    {
        $gone = true;
        foreach (range(1, max(1, $last)) as $file) {
            $gone = self::delete(self::ofFile($first, $file)) && $gone;
        }

        return $gone;
    }

    /** Put the file at $path under $key, read as a stream, never whole into memory. */
    public static function put(string $key, string $path): void
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'The packed export cannot be read.');
        }
        try {
            $stored = self::disk()->put($key, $file, self::OBJECT_OPTIONS);
        } catch (Throwable $e) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'The private store refused the export.', $e);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
        if ($stored === false) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'The private store did not take the export.');
        }
    }

    /** A link to the object under $key, valid LINK_SECONDS, that the store answers as a download saved as $name (ASCII). */
    public static function link(string $key, string $name): string
    {
        $disk = self::disk();
        if (! $disk instanceof FilesystemAdapter) {
            throw new LogicException('The exports disk cannot sign a link.');
        }

        return $disk->temporaryUrl($key, now()->addSeconds(self::LINK_SECONDS), [
            'ResponseContentType' => 'application/octet-stream',
            'ResponseContentDisposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name),
            'ResponseCacheControl' => 'no-store, private',
        ]);
    }

    /** Whether the object under $key is gone now; one that was gone already counts. */
    public static function delete(string $key): bool
    {
        try {
            return self::disk()->delete($key);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
