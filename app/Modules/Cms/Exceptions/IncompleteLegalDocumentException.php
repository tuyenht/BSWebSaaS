<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Shared\Support\Cast;
use Illuminate\Validation\ValidationException;

/**
 * A post of the «Văn bản» section that may not be on the website because some of its document's facts are
 * missing, or a post of the document library without its file (LegalDocumentPublication). A validation refusal, so a screen that does not catch it still
 * says why: Livewire puts the sentence under `workflow`, the error the post editor shows beside its
 * publish buttons. $missing names the parts for a screen that marks the fields itself.
 */
final class IncompleteLegalDocumentException extends ValidationException
{
    /** @var list<string> LegalDocumentPublication::PARTS left blank, in that order, or its FILE alone */
    public array $missing = [];

    /** @param  list<string>  $missing */
    public static function for(array $missing): self
    {
        if ($missing === [LegalDocumentPublication::FILE]) {
            $refused = self::withMessages(['workflow' => Cast::string(__('document_library.no_file'))]);
            $refused->missing = $missing;

            return $refused;
        }
        $names = array_map(static fn (string $part): string => Cast::string(__('legal_documents.part_'.$part)), $missing);
        $refused = self::withMessages(['workflow' => Cast::string(__('legal_documents.incomplete', ['missing' => implode(', ', $names)]))]);
        $refused->missing = $missing;

        return $refused;
    }

    /** Whether it is a post of the document library without its file, not an official document. */
    public function lacksFile(): bool
    {
        return $this->missing === [LegalDocumentPublication::FILE];
    }
}
