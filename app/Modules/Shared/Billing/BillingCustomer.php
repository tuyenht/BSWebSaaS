<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use InvalidArgumentException;

/**
 * A customer as a payment gateway and an e-invoice see them: the customer's ulid (how a gateway finds
 * its client again) and the buyer data an invoice carries — the columns of billing_accounts (migration
 * 2121), and, frozen on each invoice, its buyer_snapshot (migration 2123) under the same keys. Only what
 * an invoice requires (spec §2.2 e, §13.3).
 *
 * The constructor refuses what those tables refuse: a blank name or invoice e-mail, a company without a
 * tax code and an address, a tax code that is not 10 digits, 10-3 (a branch) or 12 digits, and text
 * longer than its column.
 */
final readonly class BillingCustomer
{
    /** The tax code (mã số thuế) shapes billing_accounts accepts. */
    private const string TAX_CODE = '/\A(?:[0-9]{10}(?:-[0-9]{3})?|[0-9]{12})\z/';

    public function __construct(
        public string $tenantUlid,
        public BuyerKind $buyerKind,
        public string $buyerName,
        public ?string $taxCode,
        public ?string $address,
        public string $invoiceEmail,
    ) {
        Checks::text($tenantUlid, 'The customer reference', 64);
        Checks::text($buyerName, 'The buyer name', 255);
        Checks::text($invoiceEmail, 'The invoice e-mail', 254);
        if ($taxCode !== null && preg_match(self::TAX_CODE, $taxCode) !== 1) {
            throw new InvalidArgumentException('A tax code is 10 digits, 10 digits-3 digits for a branch, or 12 digits.');
        }
        if ($address !== null) {
            Checks::text($address, 'The address', 400);
        }
        if ($buyerKind === BuyerKind::Company && ($taxCode === null || $address === null)) {
            throw new InvalidArgumentException('A company buyer has a tax code and an address.');
        }
    }

    /**
     * The buyer data an invoice keeps (einvoices.buyer_snapshot), under the keys of billing_accounts.
     *
     * @return array{buyer_kind: string, buyer_name: string, tax_code: string|null, address: string|null, invoice_email: string}
     */
    public function toSnapshot(): array
    {
        return [
            'buyer_kind' => $this->buyerKind->value,
            'buyer_name' => $this->buyerName,
            'tax_code' => $this->taxCode,
            'address' => $this->address,
            'invoice_email' => $this->invoiceEmail,
        ];
    }

    /**
     * The buyer an invoice was made out to, from its snapshot (toSnapshot's keys; a missing tax code or
     * address is null) and the customer's ulid, which the snapshot does not hold.
     *
     * @param  array<array-key, mixed>  $snapshot
     */
    public static function fromSnapshot(string $tenantUlid, array $snapshot): self
    {
        $kind = BuyerKind::tryFrom(self::snapshotText($snapshot, 'buyer_kind') ?? '');
        if ($kind === null) {
            throw new InvalidArgumentException('The buyer snapshot has no buyer kind (person or company).');
        }

        return new self(
            $tenantUlid,
            $kind,
            self::snapshotText($snapshot, 'buyer_name') ?? '',
            self::snapshotText($snapshot, 'tax_code'),
            self::snapshotText($snapshot, 'address'),
            self::snapshotText($snapshot, 'invoice_email') ?? '',
        );
    }

    /** @param  array<array-key, mixed>  $snapshot */
    private static function snapshotText(array $snapshot, string $key): ?string
    {
        $value = $snapshot[$key] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException("The buyer snapshot's {$key} is not text.");
        }

        return $value;
    }
}
