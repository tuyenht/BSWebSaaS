<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/**
 * The name customers know a bank by, for the BIN a receiving account is set with (TransferAccount keeps the
 * BIN alone). Checked against VietQR's public bank list (api.vietqr.io/v2/banks).
 * A BIN that is not listed has no name here: the page then gives the BIN itself.
 */
final class BankName
{
    private const array NAMES = [
        '970403' => 'Sacombank (STB)',
        '970405' => 'Agribank (VBA)',
        '970407' => 'Techcombank (TCB)',
        '970415' => 'VietinBank (ICB)',
        '970416' => 'ACB',
        '970418' => 'BIDV',
        '970422' => 'MB Bank (MB)',
        '970423' => 'TPBank (TPB)',
        '970426' => 'MSB',
        '970431' => 'Eximbank (EIB)',
        '970432' => 'VPBank (VPB)',
        '970436' => 'Vietcombank (VCB)',
        '970437' => 'HDBank (HDB)',
        '970440' => 'SeABank (SEAB)',
        '970441' => 'VIB',
        '970443' => 'SHB',
        '970448' => 'OCB',
        '970449' => 'LPBank (LPB)',
    ];

    public static function of(string $bin): ?string
    {
        return self::NAMES[$bin] ?? null;
    }
}
