<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Shared\Support\Cast;
use Illuminate\Encryption\Encrypter;

/**
 * The seal of an export's manifest: whoever reads the file back knows by it that this platform wrote these
 * exact bytes. The one class that makes it and that checks it.
 *
 * Its key is derived from the application key for this purpose alone. A file sealed before the application key was
 * changed still passes, as long as the older key is kept (`app.previous_keys`). Neither key is ever in a
 * message of this class.
 */
final readonly class SiteExportSignature
{
    /** Names what the key is for; another text here makes every file sealed before invalid. */
    private const string PURPOSE = 'site-export:manifest:v1';

    public function __construct(private Encrypter $encrypter) {}

    /** The seal of these bytes, in hexadecimal. */
    public function make(string $manifest): string
    {
        return self::seal($manifest, $this->encrypter->getKey());
    }

    /** Whether $signature is the seal of exactly these bytes, by the key of now or an older one. */
    public function check(string $manifest, string $signature): bool
    {
        $signature = trim($signature);
        foreach ($this->encrypter->getAllKeys() as $key) {
            if (hash_equals(self::seal($manifest, Cast::string($key)), $signature)) {
                return true;
            }
        }

        return false;
    }

    private static function seal(string $manifest, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', $manifest, hash_hkdf('sha256', $key, 32, self::PURPOSE));
    }
}
