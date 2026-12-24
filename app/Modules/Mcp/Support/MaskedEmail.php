<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

/** "ha.nguyen@anvinh.vn" → "h•••@anvinh.vn", as the sign-in's second step writes it. */
final class MaskedEmail
{
    public static function of(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false || $at === 0 ? '•••' : mb_substr(substr($email, 0, $at), 0, 1).'•••'.substr($email, $at);
    }
}
