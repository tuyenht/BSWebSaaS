<?php

declare(strict_types=1);

use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\SoftPasskey;

/*
 * A member may keep passkeys of every kind side by side on one host: a phone or computer's own
 * (Windows Hello, iCloud Keychain, Google), a password manager (1Password, Kaspersky…) or a USB
 * security key. The server asks for no attestation and names no kind of authenticator, so none is
 * turned away for what it is; only the same authenticator twice is (excludeCredentials).
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    app()->instance('request', Request::create('https://site-a.test/admin/account'));
});

it('asks for no attestation and no kind of authenticator when a passkey is made', function (): void {
    $options = json_decode(app(PasskeyService::class)->registrationOptions(User::factory()->create(), 'site-a.test'), true);

    expect($options['attestation'] ?? 'none')->toBe('none')
        ->and($options['authenticatorSelection'] ?? [])->not->toHaveKey('authenticatorAttachment');
});

it('keeps passkeys from different providers and an unknown one side by side on one host', function (): void {
    $user = User::factory()->create();
    $service = app(PasskeyService::class);
    $kinds = [
        new SoftPasskey('site-a.test', 'ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4', true),  // Google Password Manager, synced
        new SoftPasskey('site-a.test', '08987058-cadc-4b81-b6e1-30de50dcbe96'),        // Windows Hello, this device only
        new SoftPasskey('site-a.test', 'd7781e5d-e353-46aa-afe2-3ca49f13332a'),        // YubiKey 5 NFC
        new SoftPasskey('site-a.test', '11111111-2222-3333-4444-555555555555', true),  // a manager that publishes no AAGUID
    ];

    foreach ($kinds as $key) {
        expect($service->register($user, 'site-a.test', $key->create($service->registrationOptions($user, 'site-a.test'))))
            ->toBeInstanceOf(Passkey::class);
    }

    $rows = Passkey::query()->where('user_id', $user->id)->orderBy('id')->get();
    expect($rows)->toHaveCount(4)
        ->and($rows->map(fn (Passkey $p): string => $p->providerIcon())->all())
        ->toBe(['ri-google-line', 'ri-windows-line', 'ri-usb-line', 'ri-fingerprint-line'])
        ->and($rows->map(fn (Passkey $p): bool => $p->synced())->all())->toBe([true, false, false, true]);
});
