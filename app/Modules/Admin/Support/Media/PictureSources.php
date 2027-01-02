<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Media;

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;

/**
 * The platform's Google app for picking pictures (platform_settings, group `picture_sources`, key `google`):
 * {client_id, client_secret (SecretCipher), drive (the switch of Google Drive)}, set by staff with
 * `media:google-picture-keys`.
 *
 * It is a client of its own in the same Google project as the one people sign in with (SocialAuth, group
 * `oauth_social`): neither ever stands in for the other. A source is ready only with both keys filled and its own switch on.
 */
final readonly class PictureSources
{
    public const string GROUP = 'picture_sources';

    public const string KEY = 'google';

    /** The provider of config/oauth.php, and its purpose for a pick from Google Drive. */
    public const string PROVIDER = 'google';

    public const string DRIVE_PURPOSE = 'drive_pick';

    /** Google Drive as a ticket names its source (PickTicket). */
    public const string DRIVE = 'drive';

    public function __construct(private PlatformSettings $platform) {}

    public function driveReady(): bool
    {
        return $this->drive() !== null;
    }

    /**
     * The client id and secret a pick from Google Drive uses, or null while the source is not ready.
     *
     * @return array{0: string, 1: string}|null
     */
    public function drive(): ?array
    {
        $row = $this->platform->get(self::GROUP, self::KEY);
        $id = $row['client_id'] ?? null;
        $stored = $row['client_secret'] ?? null;
        if (($row['drive'] ?? null) !== true || ! is_string($id) || $id === '' || ! is_string($stored) || $stored === '') {
            return null;
        }
        $secret = SecretCipher::decrypt($stored); // '' when the settings key can no longer read it

        return $secret === '' ? null : [$id, $secret];
    }
}
