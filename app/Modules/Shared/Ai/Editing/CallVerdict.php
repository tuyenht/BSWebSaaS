<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/** What the model makes of a text's call to action. */
enum CallVerdict: string
{
    /** It names a service or product the business really has. */
    case Real = 'real';

    /** It could stand on any website. */
    case General = 'general';

    /** The text has none. */
    case None = 'none';
}
