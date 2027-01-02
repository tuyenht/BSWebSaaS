<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use RuntimeException;
use Throwable;

/** An export that cannot go on, for a reason its screen has a sentence for (`$reason`, site_exports.error_code). */
final class SiteExportStopped extends RuntimeException
{
    /** The server's disk is too full to write the file. */
    public const string DISK = 'disk';

    /** The website holds more than one file may. */
    public const string SIZE = 'size';

    /** It took longer than one job may. */
    public const string TIME = 'time';

    /** The file could not be written, or not be put in the private store. */
    public const string STORAGE = 'storage';

    /** The store does not give the library's pictures, or an export of the library alone would hold none of them. */
    public const string READING = 'reading';

    /** The library needs more files than one export may be. */
    public const string TOO_MANY = 'too_many';

    public function __construct(public readonly string $reason, string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message === '' ? 'The export stopped: '.$reason : $message, 0, $previous);
    }
}
