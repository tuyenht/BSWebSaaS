<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use RuntimeException;

/**
 * A file the website's profile names as a brand image was about to go to the Trash or be deleted
 * for good, past the roads that leave such files out (MediaObserver's last check). Nothing changed.
 */
final class BrandImageNotDeletable extends RuntimeException
{
    public static function for(int $mediaId): self
    {
        return new self("Media {$mediaId} is one of the website's brand images: replace it before deleting it.");
    }
}
