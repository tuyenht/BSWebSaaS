<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

/** Why a figure is to be read again by a person. */
enum FigureDoubt: string
{
    /** Certainly not the customer's: the answer is worth one repair without it. */
    case Invented = 'invented';
    /** Any doubt, such as a certificate the customer's texts name, held or only wished for: a person decides, never a repair. */
    case ToCheck = 'to_check';
}
