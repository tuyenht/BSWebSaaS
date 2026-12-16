<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

/**
 * Text typed on the sign-up form (a person's name, a website's name) as a sign-up mail may show it: null
 * when it could carry a link or markup into the mail — Markdown or HTML characters, a web address, or
 * anything shaped like a domain (mail apps turn "example.com" into a link by themselves) — or is blank or
 * longer than $max characters. Spaces are folded.
 */
final class MailSafeText
{
    public static function of(string $text, int $max = 80): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || mb_strlen($text) > $max) {
            return null;
        }

        if (preg_match('/[\[\]()<>*_`#|!~\\\\{}=@:\/]/u', $text) === 1 || preg_match('/\w\.\w/u', $text) === 1) {
            return null;
        }

        return $text;
    }
}
