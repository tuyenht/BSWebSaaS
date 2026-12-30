<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * A `Content-Disposition` value naming a library file. The name is the uploaded one, which comes from a
 * browser as it was sent: control and invisible characters go, and a path separator or a quote becomes `-`,
 * so nothing in it can end the value or start another header. Letters outside ASCII travel percent-encoded
 * (`filename*`), beside a plain name for readers that know only that.
 */
final class SavedFileName
{
    private const int MAX_LENGTH = 150;

    /** @param  string  $disposition  HeaderUtils::DISPOSITION_INLINE or DISPOSITION_ATTACHMENT */
    public static function header(string $disposition, string $name, string $extension): string
    {
        $clean = (string) preg_replace(['/[\/\\\\"]/u', '/[\p{C}\p{Zl}\p{Zp}]/u'], ['-', ''], mb_scrub($name, 'UTF-8'));
        $clean = trim($clean);
        if (mb_strlen($clean) > self::MAX_LENGTH) {
            $clean = trim(mb_substr($clean, 0, self::MAX_LENGTH)).'.'.$extension;
        }
        if (trim($clean, ' .-') === '') {
            $clean = 'tep.'.$extension;
        }
        $ascii = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', Str::ascii($clean));

        return HeaderUtils::makeDisposition($disposition, $clean, trim($ascii, ' .-') === '' ? 'tep.'.$extension : $ascii);
    }
}
