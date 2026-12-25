<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/** Why a change was not made. The text it was for stays as it is. */
enum PassageRefusal: string
{
    /** No passage stands at the place named. */
    case Missing = 'missing';

    /** The passage no longer holds what was read there. */
    case Changed = 'changed';

    /** Another change of the same call replaces this passage already. */
    case Twice = 'twice';

    /** A picture, a table or an unknown element: kept as it is. */
    case Fixed = 'fixed';

    /** The new text shows nothing. */
    case Blank = 'blank';

    /** A link of the passage would be lost or changed, or a new one would come in. */
    case Links = 'links';

    /** The new text is not text of this kind of passage: a picture, a table, another element, broken markup. */
    case NotText = 'not_text';

    /** The text around the place has an element that is never closed: nothing can safely be put behind it. */
    case Malformed = 'malformed';

    /** The text would be longer than may be stored. */
    case TooLarge = 'too_large';
}
