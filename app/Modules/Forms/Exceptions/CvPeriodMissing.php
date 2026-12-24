<?php

declare(strict_types=1);

namespace App\Modules\Forms\Exceptions;

use InvalidArgumentException;

/**
 * A CV field without one of the four keeping periods (CvKeepingPeriod), so its form is not saved. Its own
 * class, with the field's key, so the «Biểu mẫu» editor can say so on that field; still an
 * InvalidArgumentException, so a caller that catches that keeps working.
 */
final class CvPeriodMissing extends InvalidArgumentException
{
    public function __construct(public readonly string $field)
    {
        parent::__construct('A CV field needs a keeping period.');
    }
}
