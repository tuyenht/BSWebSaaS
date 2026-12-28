<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/** What a passage of a text is, as far as an edit has to know. */
enum PassageKind: string
{
    case Heading = 'heading';

    /** A paragraph, a list, a table or any other running text. */
    case Text = 'text';

    /** A short text of a layout block, such as the words of a button. */
    case Label = 'label';

    /** Whether it is held to the length of a heading. */
    public function isShort(): bool
    {
        return $this !== self::Text;
    }
}
