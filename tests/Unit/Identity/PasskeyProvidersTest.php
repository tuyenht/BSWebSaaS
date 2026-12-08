<?php

declare(strict_types=1);

use App\Modules\Identity\Passkeys\PasskeyProviders;

it('names the provider of each vendor-published AAGUID, whatever its letter case', function (string $aaguid, string $family, string $icon): void {
    expect(PasskeyProviders::family($aaguid))->toBe($family)
        ->and(PasskeyProviders::family(strtoupper($aaguid)))->toBe($family)
        ->and(PasskeyProviders::icon($aaguid))->toBe($icon);
})->with([
    'Google Password Manager' => ['ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4', 'google_password_manager', 'ri-google-line'],
    'Windows Hello hardware' => ['08987058-cadc-4b81-b6e1-30de50dcbe96', 'windows_hello', 'ri-windows-line'],
    'Windows Hello VBS' => ['9ddd1817-af5a-4672-a2b9-3e3dd95000a9', 'windows_hello', 'ri-windows-line'],
    'Windows Hello software' => ['6028b017-b1d4-4c02-b4b3-afcdafc96bb2', 'windows_hello', 'ri-windows-line'],
    'YubiKey 5 NFC' => ['d7781e5d-e353-46aa-afe2-3ca49f13332a', 'yubikey', 'ri-usb-line'],
]);

it('reads an unknown or all-zero AAGUID as no provider, with the generic icon', function (?string $aaguid): void {
    expect(PasskeyProviders::family($aaguid))->toBeNull()
        ->and(PasskeyProviders::icon($aaguid))->toBe(PasskeyProviders::GENERIC_ICON);
})->with([
    'all zeros' => ['00000000-0000-0000-0000-000000000000'],
    'unknown' => ['11111111-2222-3333-4444-555555555555'],
    'none' => [null],
]);
