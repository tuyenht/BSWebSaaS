<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

/** Why a figure is to be read again by a person. */
enum FigureDoubt: string
{
    /** The customer's texts do not hold it: the answer is worth one repair without it. */
    case Invented = 'invented';
    /** A certificate or standard the customer's texts do name, held or only wished for: a person says which, never a repair. */
    case ToCheck = 'to_check';
}
