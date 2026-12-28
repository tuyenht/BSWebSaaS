<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use RuntimeException;

/** A TextEditor gave nothing back: the reason, and for a refused request what is wrong with it. Carries no text. */
final class TextEditorException extends RuntimeException
{
    public function __construct(public readonly TextEditorFailure $failure, public readonly ?EditRequestFault $fault = null)
    {
        parent::__construct('The text editor gave nothing back: '.$failure->value.($fault === null ? '' : ' ('.$fault->value.')'));
    }
}
