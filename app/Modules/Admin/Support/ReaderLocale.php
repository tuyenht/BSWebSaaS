<?php

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;

/**
 * The language a member reads the admin in, as SetLocale picks it, for a notice that may leave where
 * SetLocale did not know them: on the sign-in page, or on the callback's host, where a console link ends
 * and it does not run.
 */
final class ReaderLocale
{
    /** The one picked in this session, else the one saved on the account, else this page's. */
    public static function of(User $user): string
    {
        foreach ([session('locale'), $user->preferences['locale'] ?? null] as $locale) {
            if (is_string($locale) && in_array($locale, Locales::codes(), true)) {
                return $locale;
            }
        }

        return app()->getLocale();
    }
}
