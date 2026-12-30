<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * A `Content-Disposition` value naming a library file. The name is the uploaded one, which comes from a
 * browser as it was sent: control and invisible characters go, and a path separator or a quote becomes `-`,
 * so nothing in it can end the value or start another header. It always ends in an extension of the file's own
 * type, whatever the uploaded name ended in. Letters outside ASCII travel percent-encoded (`filename*`), beside
 * a plain name for readers that know only that; a name with no plain letter or digit is `tep` there.
 */
final class SavedFileName
{
    /** The most characters kept of a name, its extension not counted. */
    private const int MAX_LENGTH = 150;

    private const string UNNAMED = 'tep';

    /** Other extensions of the same type, kept as they were typed. */
    private const array SAME_TYPE = ['jpg' => ['jpeg']];

    /**
     * @param  string  $disposition  HeaderUtils::DISPOSITION_INLINE or DISPOSITION_ATTACHMENT
     * @param  string  $extension  of the file's own type, lower-case, without its dot
     */
    public static function header(string $disposition, string $name, string $extension): string
    {
        $clean = (string) preg_replace(['/[\/\\\\"]/u', '/[\p{C}\p{Zl}\p{Zp}]/u'], ['-', ''], mb_scrub($name, 'UTF-8'));
        // a system that saves the file drops the dots and spaces at the end, so what stands before them is the ending
        $clean = rtrim(trim($clean), ' .');

        $dot = strrpos($clean, '.');
        $ending = $dot === false ? '' : substr($clean, $dot + 1);
        if ($dot !== false && in_array(strtolower($ending), [$extension, ...self::SAME_TYPE[$extension] ?? []], true)) {
            $clean = substr($clean, 0, $dot);
        } else {
            $ending = $extension;
        }

        $stem = trim(mb_substr($clean, 0, self::MAX_LENGTH));
        if (trim($stem, ' .-') === '') {
            $stem = self::UNNAMED;
        }
        $plain = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', Str::ascii($stem));
        if (preg_match('/[A-Za-z0-9]/', $plain) !== 1) {
            $plain = self::UNNAMED;
        }

        return HeaderUtils::makeDisposition($disposition, $stem.'.'.$ending, $plain.'.'.$ending);
    }
}
