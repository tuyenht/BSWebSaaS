<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Billing\EInvoiceRequest;
use App\Modules\Shared\Billing\EInvoiceResult;

/**
 * Who issues the e-invoices of paid checkouts (billing-pricing-spec §13.3; design.md §27, ADR-24). Phase 1
 * issues by hand on Bkav from the app's queue: the issuer answers Requested and staff type the series,
 * number and lookup code on our row. Phase 2 issues through the provider's API and answers Issued or
 * Failed.
 */
interface EInvoiceIssuer
{
    /** 'bkav': the value stored in einvoices.provider. */
    public function provider(): string;

    /**
     * Issues the invoice, idempotent by its ulid: once an answer is Requested or Issued, the same ulid
     * gets that answer back. A Failed answer is not final: the same invoice may be asked again (a failed
     * invoice moves back to requested on the same row).
     *
     * There is no passing failure: an issuer that cannot tell whether the provider issued the invoice
     * (an API call that timed out) first looks it up at the provider by its ulid and answers Issued if it
     * was, never issuing it a second time: a legal invoice cannot be taken back.
     */
    public function issue(EInvoiceRequest $request): EInvoiceResult;
}
