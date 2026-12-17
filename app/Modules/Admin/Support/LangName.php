<?php

namespace App\Modules\Admin\Support;

use Illuminate\Support\Facades\Lang;

/**
 * The short name of a content language in the admin's own language ("Việt", "Anh"), the one every editor chip
 * and language row shows (the menu editor keeps the code, as its board draws it). A language with no short name reads as its upper-case code. Accessible names stay full.
 */
final class LangName
{
    /** @var list<string> the languages that have an `entries.lang_short_*` line */
    private const CODES = ['vi', 'en', 'ja', 'zh', 'ko', 'th', 'fr', 'de', 'es', 'ru', 'id', 'lo', 'km', 'ar', 'pt', 'it'];

    public static function short(string $code): string
    {
        return Lang::has('entries.lang_short_'.$code) ? (string) __('entries.lang_short_'.$code) : strtoupper($code);
    }

    /**
     * @return array<string, string> code => short name, for a chip whose language changes in the browser
     */
    public static function shorts(): array
    {
        $names = [];
        foreach (self::CODES as $code) {
            $names[$code] = self::short($code);
        }

        return $names;
    }
}
