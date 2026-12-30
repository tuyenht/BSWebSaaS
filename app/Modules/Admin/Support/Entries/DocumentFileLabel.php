<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Shared\Support\Bytes;

/** The kind and the size of a post's document file, written the same on its card in the editor and in the list. */
final class DocumentFileLabel
{
    /** The kind a visitor may open (LegalDocumentFiles::MIMES), or '' for any other. */
    public static function kind(?string $mime): string
    {
        return match ($mime) {
            'application/pdf' => 'PDF', 'image/jpeg' => 'JPG', 'image/png' => 'PNG', 'image/webp' => 'WebP', default => '',
        };
    }

    /** «PDF · 8,4 MB», the number written as in the admin's language. */
    public static function kindAndSize(string $mime, int $size): string
    {
        return implode(' · ', array_filter([self::kind($mime), Bytes::size($size)]));
    }
}
