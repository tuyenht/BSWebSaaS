<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/** What a passage is for the checks: which rules read it. */
enum PassageKind: string
{
    case Heading = 'heading';
    case Paragraph = 'paragraph';

    /** Lines of their own: the entries of a list, the questions and answers of a block. */
    case List = 'list';

    /** A short text of a layout that is no sentence: a button, a unit, a name. */
    case Label = 'label';

    case Table = 'table';
    case Picture = 'picture';
    case Other = 'other';
}
