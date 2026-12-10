<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

/**
 * What an e-invoice is (einvoices.kind): the first invoice of a paid checkout, or a replacement or an
 * adjustment of an issued original or replacement of the same checkout.
 */
enum EInvoiceKind: string
{
    case Original = 'original';
    case Replacement = 'replacement';
    case Adjustment = 'adjustment';
}
