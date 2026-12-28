<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use Illuminate\Support\Str;

/**
 * An application's name as a screen may show it. The application chose it, so it is a claim and never markup:
 * one line of plain text, without the characters that print nothing or turn the reading direction, and cut to
 * the length a registration accepts. The screen still escapes it.
 */
final class ApplicationName
{
    public const int MAX = 80;

    /** Null when nothing is left to show. */
    public static function shown(string $name): ?string
    {
        $plain = Str::squish((string) preg_replace('/\p{C}+/u', '', Str::squish($name)));
        if ($plain === '') {
            return null;
        }

        return mb_strlen($plain) > self::MAX ? rtrim(mb_substr($plain, 0, self::MAX - 1)).'…' : $plain;
    }
}
