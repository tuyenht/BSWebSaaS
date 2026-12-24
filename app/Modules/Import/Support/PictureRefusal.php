<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Media\Exceptions\MediaRejectedException;

/**
 * Why a picture was not brought in, as the import tells it. What the connection met (a private address, a
 * name without an answer, a status) is not repeated: the member can act on no more than the sentence says.
 */
final class PictureRefusal
{
    /** Statuses by which a website says that it has no such file. */
    private const array GONE = [404, 410];

    public static function of(MediaRejectedException $refused): DraftRefusal
    {
        return match ($refused->reason) {
            'not_an_image', 'unsupported_type' => new DraftRefusal(ImportProblem::TypeRefused, (string) __('import.picture_type')),
            'too_large', 'image_too_large' => new DraftRefusal(ImportProblem::TooLarge, (string) __('import.picture_too_large')),
            'url_invalid', 'private_address' => new DraftRefusal(ImportProblem::FieldsInvalid, (string) __('import.picture_address_refused')),
            'storage_full' => self::storageFull(),
            'storage_failed' => new DraftRefusal(ImportProblem::Fault, (string) __('import.fault')),
            default => in_array($refused->status(), self::GONE, true)
                ? new DraftRefusal(ImportProblem::NotFound, (string) __('import.picture_not_found'))
                : new DraftRefusal(ImportProblem::FetchFailed, (string) __('import.picture_fetch_failed')),
        };
    }

    public static function storageFull(): DraftRefusal
    {
        return new DraftRefusal(ImportProblem::StorageFull, (string) __('import.storage_full'));
    }
}
