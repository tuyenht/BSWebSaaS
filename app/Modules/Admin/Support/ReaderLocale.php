<?php

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;

/**
 * The language a member reads the admin in, as SetLocale picks it, for a notice sent while they are still
 * signing in: SetLocale did not know them then, or does not run on that host (a console link ends on the
 * callback's).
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
