<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use Illuminate\Support\Facades\Lang;

/**
 * The words of one content section where they differ from every other section's: the text
 * `sections.<section>.<key>` when there is one, else the general text `<key>` («Loại văn bản» for
 * «Chuyên mục» in the «Văn bản» section). A screen asks here instead of testing which section it shows.
 */
final class SectionWords
{
    /** @param  array<string, string|int>  $replace */
    public static function text(?string $section, string $key, array $replace = []): string
    {
        $own = 'sections.'.$section.'.'.$key;

        return (string) __($section !== null && Lang::has($own) ? $own : $key, $replace);
    }
}
