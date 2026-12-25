<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

/** What a figure found by PostFigures is, so a screen can say what to check. */
enum FigureKind: string
{
    case Price = 'price';
    case Percentage = 'percentage';
    case Amount = 'amount';
    case Standard = 'standard';
    case Certificate = 'certificate';
    case Year = 'year';
    case Phone = 'phone';
    /** An e-mail address or a website's name. */
    case Contact = 'contact';
    case Number = 'number';
}
