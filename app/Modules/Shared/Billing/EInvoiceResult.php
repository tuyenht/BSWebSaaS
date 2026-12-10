<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What an e-invoice issuer answers (einvoices, migration 2123). Phase 1's manual issuer answers Requested:
 * staff issue the invoice by hand on the provider's site and type its series, number and lookup code. An
 * API issuer (phase 2) answers Issued, with the series, number and issue time, or Failed with its error
 * code. A lookup code or link may be missing from an issued answer: it is filled in once later, on our
 * row. Corrections of what staff typed are made on our row too, never by the issuer.
 *
 * The constructor refuses what the table refuses: an issued answer without series, number or issue time,
 * an issue time more than 5 minutes ahead of now (2123's guard, for a provider's clock that runs fast: an
 * issue time read in the wrong time zone is refused here, before it reaches the row), an issue time on an
 * answer that is not issued, and a reference, series, number, lookup code or link of the wrong shape; and
 * an error code on an answer that has not failed. The table has no column for the error code: the Billing
 * Actions keep it in a log (the Audit log or the app log, PR 5 chooses) when they mark the row failed.
 */
final readonly class EInvoiceResult
{
    /** How far ahead of the database's clock an issue time may be (2123's billing_einvoice_guard). */
    private const int ISSUED_AHEAD_MINUTES = 5;

    public function __construct(
        public EInvoiceStatus $status,
        public ?string $providerRef = null,
        public ?string $series = null,
        public ?int $number = null,
        public ?string $lookupCode = null,
        public ?string $lookupUrl = null,
        public ?CarbonImmutable $issuedAt = null,
        public ?string $errorCode = null,
    ) {
        if ($status === EInvoiceStatus::Issued && ($series === null || $number === null || $issuedAt === null)) {
            throw new InvalidArgumentException('An issued invoice has its series, number and issue time.');
        }
        if ($issuedAt !== null && $issuedAt->greaterThan(CarbonImmutable::now()->addMinutes(self::ISSUED_AHEAD_MINUTES))) {
            throw new InvalidArgumentException(
                "An issue time is at most 5 minutes ahead of now, got {$issuedAt->toIso8601String()}: is the provider's time read in the wrong time zone?"
            );
        }
        if ($status !== EInvoiceStatus::Issued && $issuedAt !== null) {
            throw new InvalidArgumentException("A {$status->value} invoice has no issue time.");
        }
        if ($providerRef !== null) {
            Checks::ascii($providerRef, 'The provider reference', 80);
        }
        if ($series !== null) {
            Checks::series($series, 'The series');
        }
        if ($number !== null) {
            Checks::invoiceNumber($number, 'The number');
        }
        if ($lookupCode !== null) {
            Checks::ascii($lookupCode, 'The lookup code', 40);
        }
        if ($lookupUrl !== null) {
            Checks::https($lookupUrl, 'The lookup link', 500);
        }
        if ($errorCode !== null) {
            if ($status !== EInvoiceStatus::Failed) {
                throw new InvalidArgumentException('Only a failed answer has an error code.');
            }
            Checks::text($errorCode, 'The error code', 255);
        }
    }
}
