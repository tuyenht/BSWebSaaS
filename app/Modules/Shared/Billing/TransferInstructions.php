<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use InvalidArgumentException;

/**
 * How the customer pays a checkout by bank transfer (VietQR, phase 1's gateway `self`): the receiving
 * bank's BIN (6 digits), account number and name, the amount due and the transfer content (the order
 * code). A checkout of 0 ₫ has none: VietQR cannot carry 0, so the amount is at least 1 ₫.
 */
final readonly class TransferInstructions
{
    public function __construct(
        public string $bankBin,
        public string $accountNumber,
        public string $accountName,
        public int $amountVnd,
        public string $content,
    ) {
        if (preg_match('/\A[0-9]{6}\z/', $bankBin) !== 1) {
            throw new InvalidArgumentException('A bank BIN is 6 digits.');
        }
        Checks::text($accountNumber, 'The account number', 19);
        Checks::text($accountName, 'The account name', 255);
        if ($amountVnd < 1) {
            throw new InvalidArgumentException("A transfer is for at least 1 VND, got {$amountVnd}.");
        }
        Checks::text($content, 'The transfer content', 255);
    }
}
