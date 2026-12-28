<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use App\Modules\Shared\Support\Cast;
use Illuminate\Validation\ValidationException;

/**
 * A post of the «Văn bản» section that may not be on the website because some of its document's facts are
 * missing (LegalDocumentPublication). A validation refusal, so a screen that does not catch it still
 * says why: Livewire puts the sentence under `workflow`, the error the post editor shows beside its
 * publish buttons. $missing names the parts for a screen that marks the fields itself.
 */
final class IncompleteLegalDocumentException extends ValidationException
{
    /** @var list<string> LegalDocumentPublication::PARTS left blank, in that order */
    public array $missing = [];

    /** @param  list<string>  $missing */
    public static function for(array $missing): self
    {
        $names = array_map(static fn (string $part): string => Cast::string(__('legal_documents.part_'.$part)), $missing);
        $refused = self::withMessages(['workflow' => Cast::string(__('legal_documents.incomplete', ['missing' => implode(', ', $names)]))]);
        $refused->missing = $missing;

        return $refused;
    }
}
