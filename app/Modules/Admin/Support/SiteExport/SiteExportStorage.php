<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Throwable;

/**
 * Where a website's exports are kept for their KEEP_HOURS: the private disk `exports` (filesystems.php,
 * never served by the public media Worker), under `exports/{site ulid}/{export ulid}`. The key names
 * nothing of the website, and the object is written as a download, never a page.
 */
final class SiteExportStorage
{
    public const string DISK = 'exports';

    /** How long a file is offered after it was made. */
    public const int KEEP_HOURS = 24;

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

    public static function key(string $siteUlid, string $exportUlid): string
    {
        if (preg_match('/\A[0-9A-Za-z]{26}\z/', $siteUlid) !== 1 || preg_match('/\A[0-9A-Za-z]{26}\z/', $exportUlid) !== 1) {
            throw new LogicException('An export key is made of two ulids.');
        }

        return 'exports/'.$siteUlid.'/'.$exportUlid;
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
