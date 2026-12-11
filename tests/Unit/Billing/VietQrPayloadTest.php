<?php

use App\Modules\Billing\Gateways\VietQrPayload;
use App\Modules\Shared\Billing\TransferInstructions;

/*
 * The VietQR text of a bank transfer (an EMVCo merchant-presented payload, NAPAS's account template). The
 * CRC is checked against two published values, and the whole payload against VietQR strings published by
 * others, each quoted below with its source: never a sample recalled or made up here.
 */

/**
 * The data objects of an EMVCo payload, read back (ID => value, in order). Templates 38 and 62, and the
 * beneficiary inside 38 (sub-ID 01), are read into nested lists.
 *
 * @return list<array{0: string, 1: string|list<mixed>}>
 */
function vietQrFields(string $payload, string $path = ''): array
{
    $fields = [];
    for ($at = 0; $at < strlen($payload);) {
        $id = substr($payload, $at, 2);
        $length = substr($payload, $at + 2, 2);
        expect($length)->toMatch('/\A[0-9]{2}\z/');
        $value = substr($payload, $at + 4, (int) $length);
        expect(strlen($value))->toBe((int) $length);
        $at += 4 + (int) $length;
        $nested = in_array($path.$id, ['38', '62', '38/01'], true);
        $fields[] = [$id, $nested ? vietQrFields($value, $path.$id.'/') : $value];
    }

    return $fields;
}

/**
 * The IDs only, nested the same way: the layout of a payload without its values.
 *
 * @param  list<array{0: string, 1: string|list<mixed>}>  $fields
 * @return list<string|array<string, mixed>>
 */
function vietQrLayout(array $fields): array
{
    return array_map(static fn (array $field): string|array => is_array($field[1]) ? [$field[0] => vietQrLayout($field[1])] : $field[0], $fields);
}

it('computes CRC-16/CCITT-FALSE: the catalogue check value', function (): void {
    // RevEng «Catalogue of parametrised CRC algorithms», CRC-16/IBM-3740 (alias CRC-16/CCITT-FALSE):
    // width=16 poly=0x1021 init=0xffff refin=false refout=false xorout=0x0000 check=0x29b1
    // (https://reveng.sourceforge.io/crc-catalogue/16.htm; the check is the CRC of the ASCII "123456789").
    expect(VietQrPayload::crc16('123456789'))->toBe('29B1')
        ->and(VietQrPayload::crc16(''))->toBe('FFFF');
});

it('computes the CRC of the EMVCo specification\'s own example', function (): void {
    // EMV QR Code Specification for Payment Systems, Merchant-Presented Mode v1.1 (EMVCo, November 2020),
    // Annex B.7 «Representation»: the example QR code in its hexadecimal form, ending in "6304A13A". §4.7.3.1:
    // the CRC covers every data object and the ID and length of the CRC itself ("6304"), not its value.
    $hex = '303030323031303130323132323933303030313244313536303030303030303030353130413933464F33323330513331323830303132443135363030303030303031303330383132333435363738353230343431313135383032434E3539313442455354205452414E53504F5254363030374245494A494E4736343230303030325A4830313034E69C80E4BDB3E8BF90E8BE9330323032E58C97E4BAAC3534303532332E373235333033313536353530323031363233333033303431323334303630332A2A2A303730384136303038363637303930324D453931333230303136413031313232333334343939383837373037303831323334353637383633303441313341';
    $bytes = (string) hex2bin($hex);

    expect(substr($bytes, -8))->toBe('6304A13A')
        ->and(VietQrPayload::crc16(substr($bytes, 0, -4)))->toBe('A13A');
});

it('writes the transfer field by field, the CRC last', function (): void {
    $payload = VietQrPayload::forTransfer(new TransferInstructions('970436', '0123456789', 'CONG TY THU NGHIEM', 359_996, 'AB12CD34'));

    $beneficiary = '0006970436'.'01100123456789';                                  // 00 BIN, 01 account number
    $account = '0010A000000727'.'0124'.$beneficiary.'0208QRIBFTTA';                 // NAPAS, beneficiary, service
    $expected = '000201'                                                            // payload format "01"
        .'010212'                                                                   // one QR per checkout
        .'3854'.$account                                                            // the receiving account
        .'5303704'                                                                  // VND
        .'5406359996'                                                               // the amount, whole VND
        .'5802VN'
        .'6212'.'0808AB12CD34'                                                      // purpose = the transfer content
        .'6304';

    expect(strlen($account))->toBe(54)
        ->and(substr($payload, 0, -4))->toBe($expected)
        ->and(substr($payload, -4))->toBe(VietQrPayload::crc16($expected))
        ->and($payload)->not->toContain('CONG TY');                                // the name is not in the QR
});

it('carries a transfer content of 25 characters and refuses a longer one', function (): void {
    $content = 'ABCDEFGH '.'0123456789ABCDEF';    // the longest prefix, a space, the longest order code
    $payload = VietQrPayload::forTransfer(new TransferInstructions('970436', '1', 'A', 1, $content));

    expect(strlen($content))->toBe(25)
        ->and($payload)->toContain('6229'.'0825'.$content.'6304')
        ->and(fn () => VietQrPayload::forTransfer(new TransferInstructions('970436', '1', 'A', 1, $content.'G')))
        ->toThrow(InvalidArgumentException::class, 'at most 25');
});

it('carries an amount of 13 digits and refuses a longer one', function (): void {
    expect(VietQrPayload::forTransfer(new TransferInstructions('970436', '1', 'A', 9_999_999_999_999, 'AB12CD34')))->toContain('54139999999999999')
        ->and(fn () => VietQrPayload::forTransfer(new TransferInstructions('970436', '1', 'A', 10_000_000_000_000, 'AB12CD34')))
        ->toThrow(InvalidArgumentException::class, 'at most 13 digits');
});

it('refuses a content EMVCo cannot carry', function (string $content): void {
    expect(fn () => VietQrPayload::forTransfer(new TransferInstructions('970436', '1', 'A', 1, $content)))
        ->toThrow(InvalidArgumentException::class, 'printable ASCII');
})->with(['Vietnamese letters' => 'ĐƠN AB12CD34', 'a no-break space' => "AB12\u{00A0}CD34"]);

it('writes, byte for byte, the dynamic VietQR a published VietQR service answers for the same transfer', function (): void {
    // VietQR Kit by Casso, «API tạo mã QR» (https://www.vietqr.io/danh-sach-api/link-tao-ma-nhanh/api-tao-ma-qr,
    // fetched 11/12/2026): the example request of POST https://api.vietqr.io/v2/generate is acqId 970415,
    // accountNo 113366668888, amount 79000, addInfo "Ung Ho Quy Vac Xin", and its example response carries
    // "qrCode": "00020101021238560010A0000007270126000697041501121133666688880208QRIBFTTA53037045405790005802VN62220818Ung Ho Quy Vac Xin63043ACF"
    $published = '00020101021238560010A0000007270126000697041501121133666688880208QRIBFTTA53037045405790005802VN62220818Ung Ho Quy Vac Xin63043ACF';

    $ours = VietQrPayload::forTransfer(new TransferInstructions('970415', '113366668888', 'QUY VAC XIN PHONG CHONG COVID 19', 79_000, 'Ung Ho Quy Vac Xin'));

    expect(VietQrPayload::crc16(substr($published, 0, -4)))->toBe('3ACF')            // its CRC is ours
        ->and(vietQrLayout(vietQrFields($published)))->toBe([
            '00', '01', ['38' => ['00', ['01' => ['00', '01']], '02']], '53', '54', '58', ['62' => ['08']], '63',
        ])                                                                          // no 52, 59 or 60
        ->and(vietQrFields($ours))->toBe(vietQrFields($published))
        ->and($ours)->toBe($published);
});

it('lays out the receiving account as a bank app does in its own VietQR', function (): void {
    // An MBBank QR kept as a test of vietnam-qr-pay (MIT, https://github.com/xuannghia/vietnam-qr-pay,
    // test/test-vietqr.spec.ts at e90c90b5f359c3582e87cde2c0ec63547145e178, «MBBank QR with lowercase CRC»):
    // "00020101021138540010A00000072701240006970422011003523509170208QRIBFTTA53037045802VN630479db"
    // A static QR (01 = 11: no amount, no content); its CRC is written in lower case.
    $bank = '00020101021138540010A00000072701240006970422011003523509170208QRIBFTTA53037045802VN630479db';

    $ours = vietQrFields(VietQrPayload::forTransfer(new TransferInstructions('970422', '0352350917', 'A', 1, 'AB12CD34')));
    $fields = vietQrFields($bank);
    $byId = static fn (array $fields): array => array_combine(array_column($fields, 0), array_column($fields, 1));

    expect(VietQrPayload::crc16(substr($bank, 0, -4)))->toBe(strtoupper(substr($bank, -4)))
        ->and(vietQrLayout($fields))->toBe(['00', '01', ['38' => ['00', ['01' => ['00', '01']], '02']], '53', '58', '63'])
        ->and($byId($ours)['38'])->toBe($byId($fields)['38'])                       // the same account, the same template
        ->and([$byId($ours)['00'], $byId($ours)['53'], $byId($ours)['58']])->toBe([$byId($fields)['00'], $byId($fields)['53'], $byId($fields)['58']]);
});
