<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\VatLine;
use App\Modules\Shared\Billing\VatMath;
use Carbon\CarbonImmutable;

/**
 * A price the server worked out from the catalog (QuoteSiteComposition, QuoteOrder): the bill lines, the
 * tax once per (tax code, rate) and the totals (VatMath), the catalog version the prices were read at, the
 * instant they were in force, and the snapshot of what was asked for (billing_checkouts.composition: no
 * cost or floor figure, at most 16 KB as JSON). Nothing is written: a checkout opened from it records it.
 */
final readonly class Quote
{
    /** What a checkout's composition holds at most, as JSON (2122's CHECK). */
    public const int SNAPSHOT_MAX_BYTES = 16_384;

    /** @var list<VatLine> */
    public array $vat;

    /** @var array{net: int, vat: int, amount: int} */
    public array $totals;

    /**
     * @param  list<QuoteLine>  $lines
     * @param  array<string, mixed>|null  $composition  null for a ready plan (its code is on its line)
     */
    public function __construct(
        public array $lines,
        public int $pricingVersion,
        public CarbonImmutable $at,
        public ?array $composition,
    ) {
        $checkout = $this->checkoutLines();
        $this->vat = VatMath::vatLines($checkout);
        $this->totals = VatMath::totals($checkout);
    }

    /** @return list<CheckoutLine> */
    public function checkoutLines(): array
    {
        return array_map(static fn (QuoteLine $line): CheckoutLine => $line->line, $this->lines);
    }
}
