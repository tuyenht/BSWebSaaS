<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Media\Exceptions\MediaRejectedException;

/**
 * Why a picture was not brought in, as the import tells it. What the connection met (a private address, a
 * name without an answer, a status) is not repeated: the member can act on no more than the sentence says.
 * A private address answers as a website that cannot be reached, so nobody learns which inner names exist.
 */
final class PictureRefusal
{
    /** Statuses by which a website says that it has no such file. */
    private const array GONE = [404, 410];

    /** Statuses by which it says that this address is not for everyone: one it signed, without the signed part. */
    private const array DENIED = [401, 403];

    public static function of(MediaRejectedException $refused): DraftRefusal
    {
        return match ($refused->reason) {
            'not_an_image', 'unsupported_type' => new DraftRefusal(ImportProblem::TypeRefused, (string) __('import.picture_type')),
            'too_large', 'image_too_large' => new DraftRefusal(ImportProblem::TooLarge, (string) __('import.picture_too_large')),
            'url_invalid' => new DraftRefusal(ImportProblem::FieldsInvalid, (string) __('import.picture_address_refused')),
            // a picture larger than the room left does not mean that nothing is left
            'storage_full' => ($room = $refused->room()) === null
                ? self::storageFull()
                : new DraftRefusal(ImportProblem::StorageFull, (string) __('import.storage_left', $room)),
            'storage_failed' => new DraftRefusal(ImportProblem::Fault, (string) __('import.fault')),
            default => in_array($refused->status(), self::GONE, true)
                ? new DraftRefusal(ImportProblem::NotFound, (string) __('import.picture_not_found'))
                : new DraftRefusal(ImportProblem::FetchFailed, (string) __('import.picture_fetch_failed')),
        };
    }

    /** Whether the old website keeps this address from who asked, so that a fuller one may be let through. */
    public static function denied(MediaRejectedException $refused): bool
    {
        return in_array($refused->status(), self::DENIED, true);
    }

    public static function storageFull(): DraftRefusal
    {
        return new DraftRefusal(ImportProblem::StorageFull, (string) __('import.storage_full'));
    }
}
