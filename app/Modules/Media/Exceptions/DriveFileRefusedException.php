<?php

declare(strict_types=1);

namespace App\Modules\Media\Exceptions;

use App\Modules\Tenancy\Context\CurrentSite;
use DomainException;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;

/**
 * A file chosen in Google Drive that did not come, for a reason only this way into the library has; one the
 * library refuses like any other file is a MediaRejectedException. The message IS the reason key, one of the
 * constants: it never names the file, its id, an address or the access token.
 */
final class DriveFileRefusedException extends DomainException
{
    /** Google no longer takes the access token: the files have to be chosen again. */
    public const string PICK_EXPIRED = 'pick_expired';

    /** The person may see the file and not download it. */
    public const string NO_DOWNLOAD = 'no_download';

    public const string NOT_FOUND = 'not_found';

    /** Google or the way there failed: the same file may come at a second try. */
    public const string FETCH_FAILED = 'fetch_failed';

    /** Too many files are being fetched at this moment. */
    public const string BUSY = 'busy';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    /**
     * The person can only try again, so the operator gets a line in the app log.
     *
     * @param  int|string  $why  the answer's status, or why there was none; no words of Google's
     */
    public static function fetchFailed(int|string $why): self
    {
        $current = app(CurrentSite::class);
        Log::warning('A file chosen in Google Drive could not be fetched', ['why' => $why, 'site_id' => $current->hasId() ? $current->id() : null]);

        return new self(self::FETCH_FAILED);
    }

    /** The sentence `media.drive_err_{reason}` in the current locale, or the plain «try again» while there is none. */
    public function userMessage(): string
    {
        $key = 'media.drive_err_'.$this->reason;

        return __(Lang::has($key) ? $key : 'media.err_unexpected');
    }
}
