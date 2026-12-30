<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use RuntimeException;

/**
 * The file of a published library document was about to go to the Trash or be deleted for good, past the
 * roads that leave such files out (MediaObserver's last check). Nothing changed.
 */
final class PublishedFileNotDeletable extends RuntimeException
{
    public static function for(int $mediaId): self
    {
        return new self("Media {$mediaId} is the file of a published document: replace it, or take the document off the website first.");
    }
}
