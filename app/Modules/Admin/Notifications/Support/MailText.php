<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications\Support;

/**
 * A value someone typed (a website or member name), made safe to put in a mail line. Mail lines are
 * Markdown: the template escapes HTML but not Markdown, so a name like `[bấm](https://…)` would
 * become a live link or a remote image in the mail. Escaping the backslash and the brackets is
 * enough to keep a link or an image from forming; every other character reads as typed.
 */
final class MailText
{
    public static function plain(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '[' => '\\[', ']' => '\\]']);
    }
}
