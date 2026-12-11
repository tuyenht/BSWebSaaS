<?php

declare(strict_types=1);

namespace App\Modules\Billing\Gateways;

use App\Modules\Shared\Billing\TransferInstructions;
use InvalidArgumentException;

/**
 * The VietQR text of a bank transfer: the string a QR code image carries, built by hand (no image, no
 * outside service). It is an EMVCo merchant-presented payload (EMV QRCPS Merchant-Presented Mode v1.1,
 * November 2020): data objects of a 2-digit ID, a 2-digit length and the value, the CRC last.
 *
 *  - 00 payload format "01"; 01 point of initiation "12" (one QR per checkout: it carries the amount);
 *  - 38 the receiving account, NAPAS's template: 00 its identifier A000000727, 01 the beneficiary
 *    (00 the bank BIN, 01 the account number), 02 the service «transfer to an account» QRIBFTTA;
 *  - 53 currency 704 (VND), 54 the amount in whole VND (digits only, at most 13: EMVCo §4.7.4.1, Table 3.6),
 *    58 country VN;
 *  - 62 the additional data, 08 «purpose of transaction» = the transfer content (ans, at most 25
 *    characters: EMVCo Table 3.7);
 *  - 63 the CRC: CRC-16 with polynomial 1021 and initial value FFFF over the whole payload up to and with
 *    "6304", as four upper-case hex characters (EMVCo §4.7.3), i.e. CRC-16/CCITT-FALSE.
 *
 * The account holder's name is not in the payload (the bank app reads it from the account), nor are a
 * merchant category, name or city (52, 59, 60: EMVCo asks them of a merchant; transfers to an account
 * leave them out, as the published VietQR strings in VietQrPayloadTest do, one of them byte for byte
 * the same as this class writes).
 */
final class VietQrPayload
{
    /** NAPAS's identifier in the merchant account template (ID 38, sub-ID 00). */
    public const string NAPAS_GUID = 'A000000727';

    /** The NAPAS service «fast transfer to an account». */
    public const string SERVICE_TO_ACCOUNT = 'QRIBFTTA';

    /** The longest «purpose of transaction» (ID 62, sub-ID 08): EMVCo Table 3.7. */
    public const int PURPOSE_MAX = 25;

    /** The longest amount (ID 54): EMVCo Table 3.6. */
    private const int AMOUNT_MAX = 13;

    /** The longest account number in the beneficiary template. */
    private const int ACCOUNT_MAX = 19;

    /** EMVCo's «Alphanumeric Special» (ans): the Common Character Set, printable ASCII with the space. */
    private const string ANS = '/\A[\x20-\x7E]+\z/';

    public static function forTransfer(TransferInstructions $transfer): string
    {
        $amount = (string) $transfer->amountVnd;
        if (strlen($amount) > self::AMOUNT_MAX) {
            throw new InvalidArgumentException("A VietQR amount has at most 13 digits, got {$amount}.");
        }
        if (strlen($transfer->accountNumber) > self::ACCOUNT_MAX) {
            throw new InvalidArgumentException('A VietQR account number has at most 19 characters.');
        }
        if (strlen($transfer->content) > self::PURPOSE_MAX) {
            throw new InvalidArgumentException("A VietQR transfer content has at most 25 characters, got «{$transfer->content}».");
        }

        $beneficiary = self::field('00', $transfer->bankBin).self::field('01', $transfer->accountNumber);
        $account = self::field('00', self::NAPAS_GUID).self::field('01', $beneficiary).self::field('02', self::SERVICE_TO_ACCOUNT);

        $payload = self::field('00', '01')
            .self::field('01', '12')
            .self::field('38', $account)
            .self::field('53', '704')
            .self::field('54', $amount)
            .self::field('58', 'VN')
            .self::field('62', self::field('08', $transfer->content))
            .'6304';

        return $payload.self::crc16($payload);
    }

    /** CRC-16/CCITT-FALSE (polynomial 0x1021, initial value 0xFFFF, no reflection, no final XOR) of $bytes, as 4 upper-case hex characters. */
    public static function crc16(string $bytes): string
    {
        $crc = 0xFFFF;
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $crc ^= ord($bytes[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) !== 0 ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return sprintf('%04X', $crc);
    }

    /** One data object: ID, 2-digit length, value (ans, 1 to 99 characters). */
    private static function field(string $id, string $value): string
    {
        if (preg_match(self::ANS, $value) !== 1 || strlen($value) > 99) {
            throw new InvalidArgumentException("VietQR field {$id} must be 1 to 99 printable ASCII characters.");
        }

        return $id.sprintf('%02d', strlen($value)).$value;
    }
}
