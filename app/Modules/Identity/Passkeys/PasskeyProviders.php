<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passkeys;

/**
 * Who keeps a passkey (the provider), told by the authenticator's AAGUID, and the name a new
 * passkey gets when the member gives none.
 *
 * The AAGUID table holds only ids the vendor itself publishes, with where each was read: the
 * community list (passkeydeveloper/passkey-authenticator-aaguids) carries no licence, so nothing
 * is copied from it. A family with no published id yet keeps its words and icon, ready for the
 * day its vendor publishes one. An unknown id, or the all-zero one many providers send on
 * purpose, means "provider unknown": the default name then comes from the device the browser
 * says it runs on. Icon keys are Remix Icon names the owner's board uses.
 */
final class PasskeyProviders
{
    public const string GENERIC_ICON = 'ri-fingerprint-line';

    /** family => [lang key of its name, icon key] */
    private const array FAMILIES = [
        'windows_hello' => ['auth.passkey.provider.windows_hello', 'ri-windows-line'],
        'icloud_keychain' => ['auth.passkey.provider.icloud_keychain', 'ri-apple-line'],
        'google_password_manager' => ['auth.passkey.provider.google_password_manager', 'ri-google-line'],
        'onepassword' => ['auth.passkey.provider.onepassword', 'ri-key-2-line'],
        'microsoft_authenticator' => ['auth.passkey.provider.microsoft_authenticator', 'ri-key-2-line'],
        'yubikey' => ['auth.passkey.provider.yubikey', 'ri-usb-line'],
    ];

    /** AAGUID (lower case, with dashes) => family; each line names the vendor page it was read on. */
    private const array AAGUIDS = [
        // Google, web.dev/articles/webauthn-aaguid ("Google Password Manager … ea9b8d66-…")
        'ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4' => 'google_password_manager',
        // Microsoft Learn, entra/identity/authentication/how-to-enable-authenticator-passkey
        'de1e552d-db1d-4423-a619-566b625cdc84' => 'microsoft_authenticator', // Authenticator for Android
        '90a3ccdf-635c-4729-a248-9b709135078f' => 'microsoft_authenticator', // Authenticator for iOS
        // Microsoft Learn, entra/identity/authentication/how-to-authentication-entra-passkeys-on-windows
        // («Supported Windows Hello passkey AAGUIDs»)
        '08987058-cadc-4b81-b6e1-30de50dcbe96' => 'windows_hello', // Hardware Authenticator (TPM)
        '9ddd1817-af5a-4672-a2b9-3e3dd95000a9' => 'windows_hello', // VBS Hardware Authenticator
        '6028b017-b1d4-4c02-b4b3-afcdafc96bb2' => 'windows_hello', // Software Authenticator
        // Yubico, docs.yubico.com/hardware/yubikey-guidance/best-practices/glossary.html («the AAGUID for the YubiKey 5 NFC is …»)
        'd7781e5d-e353-46aa-afe2-3ca49f13332a' => 'yubikey',
    ];

    /** The provider family of an AAGUID, or null when it is unknown (all zeros included). */
    public static function family(?string $aaguid): ?string
    {
        return $aaguid === null ? null : (self::AAGUIDS[strtolower($aaguid)] ?? null);
    }

    /** The provider's name in the current language, or null when it is unknown. */
    public static function name(?string $aaguid): ?string
    {
        $family = self::family($aaguid);

        return $family === null ? null : (string) __(self::FAMILIES[$family][0]);
    }

    /** The provider's icon key, the generic fingerprint when it is unknown. */
    public static function icon(?string $aaguid): string
    {
        $family = self::family($aaguid);

        return $family === null ? self::GENERIC_ICON : self::FAMILIES[$family][1];
    }

    /** What a new passkey is called when the member gives no name: its provider, else the device. */
    public static function defaultName(?string $aaguid, string $userAgent): string
    {
        return self::name($aaguid) ?? self::deviceName($userAgent);
    }

    /**
     * The device the browser says it runs on, in plain words. iPhone and iPad first (their
     * browsers say "like Mac OS X"); an iPad asking for the desktop site says Macintosh and reads
     * as a Mac, which is close enough for a name the member can change.
     */
    public static function deviceName(string $userAgent): string
    {
        $device = match (true) {
            str_contains($userAgent, 'iPhone') => 'iphone',
            str_contains($userAgent, 'iPad') => 'ipad',
            str_contains($userAgent, 'Android') => 'android',
            str_contains($userAgent, 'Windows') => 'windows',
            str_contains($userAgent, 'Macintosh'), str_contains($userAgent, 'Mac OS X') => 'mac',
            default => 'other',
        };

        return (string) __('auth.passkey.device.'.$device);
    }
}
