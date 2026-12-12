<?php

declare(strict_types=1);

namespace App\Modules\Billing\Issuers;

use App\Modules\Shared\Billing\EInvoiceRequest;
use App\Modules\Shared\Billing\EInvoiceResult;
use App\Modules\Shared\Billing\EInvoiceStatus;
use App\Modules\Shared\Contracts\ManualEInvoiceIssuer;

/**
 * Phase 1's e-invoice issuer (billing-pricing-spec §13.3): staff issue every invoice by hand on Bkav's
 * site from the app's queue and type its series, number and lookup code on our row. Asking for an
 * invoice therefore sends nothing anywhere: the answer is always Requested, the same for the same ulid
 * however often it is asked, and it can neither time out nor half-succeed. Being a ManualEInvoiceIssuer,
 * it is not asked again by the sweep.
 */
final readonly class ManualBkavIssuer implements ManualEInvoiceIssuer
{
    #[\Override]
    public function provider(): string
    {
        return 'bkav';
    }

    #[\Override]
    public function issue(EInvoiceRequest $request): EInvoiceResult
    {
        return new EInvoiceResult(EInvoiceStatus::Requested);
    }
}
