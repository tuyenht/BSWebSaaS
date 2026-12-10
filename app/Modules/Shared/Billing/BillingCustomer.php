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
 * Built from a billing_accounts row (when a payment is applied) or from a stored snapshot (when the
 * invoice is issued), it puts the text in one spelling instead of refusing it: each run of control
 * characters (a line break, a tab) becomes one space, spaces at either end go, and a blank tax code or
 * address becomes null. It then refuses only what an invoice cannot be made out to, the rules of the
 * buyer_snapshot CHECK (2123), the looser of the two tables, so no stored account and no stored snapshot
 * fails to load: a blank name or invoice e-mail, a company without a tax code and an address, and buyer
 * data that toSnapshot() would write in more than the 4 096 bytes the column keeps. The shape of a tax code
 * and the column lengths of billing_accounts are that table's CHECKs and its writer's; a snapshot is
 * written only from toSnapshot().
 */
final readonly class BillingCustomer
{
    /** The most octet_length(buyer_snapshot::text) the einvoices CHECK keeps. */
    private const int SNAPSHOT_BYTES = 4096;

    /** json_encode's form of a snapshot that is jsonb's text form but for the ": " and ", " jsonb puts between entries. */
    private const int JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    public string $tenantUlid;

    public BuyerKind $buyerKind;

    public string $buyerName;

    public ?string $taxCode;

    public ?string $address;

    public string $invoiceEmail;

    public function __construct(
        string $tenantUlid,
        BuyerKind $buyerKind,
        string $buyerName,
        ?string $taxCode,
        ?string $address,
        string $invoiceEmail,
    ) {
        Checks::text($tenantUlid, 'The customer reference', 64);
        $this->tenantUlid = $tenantUlid;
        $this->buyerKind = $buyerKind;
        $this->buyerName = self::tidy($buyerName, 'The buyer name') ?? '';
        $this->taxCode = self::tidy($taxCode, 'The tax code');
        $this->address = self::tidy($address, 'The address');
        $this->invoiceEmail = self::tidy($invoiceEmail, 'The invoice e-mail') ?? '';

        Checks::text($this->buyerName, 'The buyer name', self::SNAPSHOT_BYTES);
        Checks::text($this->invoiceEmail, 'The invoice e-mail', self::SNAPSHOT_BYTES);
        if ($buyerKind === BuyerKind::Company && ($this->taxCode === null || $this->address === null)) {
            throw new InvalidArgumentException('A company buyer has a tax code and an address.');
        }

        $snapshot = $this->toSnapshot();
        $bytes = strlen(json_encode($snapshot, self::JSON)) + 2 * count($snapshot) - 1;
        if ($bytes > self::SNAPSHOT_BYTES) {
            throw new InvalidArgumentException("The buyer data takes {$bytes} bytes, more than the 4096 an invoice keeps.");
        }
    }

    /**
     * The buyer data an invoice keeps (einvoices.buyer_snapshot), under the keys of billing_accounts; a
     * tax code or address the buyer does not have is left out.
     *
     * @return array{buyer_kind: string, buyer_name: string, tax_code?: string, address?: string, invoice_email: string}
     */
    public function toSnapshot(): array
    {
        $snapshot = ['buyer_kind' => $this->buyerKind->value, 'buyer_name' => $this->buyerName];
        if ($this->taxCode !== null) {
            $snapshot['tax_code'] = $this->taxCode;
        }
        if ($this->address !== null) {
            $snapshot['address'] = $this->address;
        }
        $snapshot['invoice_email'] = $this->invoiceEmail;

        return $snapshot;
    }

    /**
     * The buyer an invoice was made out to, from its snapshot and the customer's ulid, which the snapshot
     * does not hold. A tax code or address that is missing, null or not text (the CHECK lets a person's be
     * anything) is null; other keys are ignored. Every snapshot the CHECK keeps loads, put in one spelling
     * as the constructor does, and none grows by it: it fits the 4 096 bytes it came in.
     *
     * @param  array<array-key, mixed>  $snapshot
     */
    public static function fromSnapshot(string $tenantUlid, array $snapshot): self
    {
        $kind = BuyerKind::tryFrom(self::snapshotText($snapshot, 'buyer_kind') ?? '');
        if ($kind === null) {
            throw new InvalidArgumentException('The buyer snapshot has no buyer kind (person or company).');
        }

        $optional = fn (string $key): ?string => is_string($snapshot[$key] ?? null) ? $snapshot[$key] : null;

        return new self(
            $tenantUlid,
            $kind,
            self::snapshotText($snapshot, 'buyer_name') ?? '',
            $optional('tax_code'),
            $optional('address'),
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

    /** $value in one spelling: each run of control characters one space, no space at either end; blank is null. */
    private static function tidy(?string $value, string $what): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = preg_replace(['/\p{Cc}+/u', '/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u'], [' ', ''], $value);
        if ($value === null) {
            throw new InvalidArgumentException("{$what} is not UTF-8 text.");
        }

        return $value === '' ? null : $value;
    }
}
