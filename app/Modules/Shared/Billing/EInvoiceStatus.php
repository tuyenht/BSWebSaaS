<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

/**
 * Where an e-invoice stands (einvoices.status): asked for (phase 1: waiting for staff to issue it by hand
 * on the provider's site), issued (final), or failed (asked again on the same row, or left so).
 */
enum EInvoiceStatus: string
{
    case Requested = 'requested';
    case Issued = 'issued';
    case Failed = 'failed';
}
