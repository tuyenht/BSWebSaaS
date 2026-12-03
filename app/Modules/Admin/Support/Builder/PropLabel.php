<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Shared\Support\Cast;

/**
 * What a block's field is called in the builder's form (board 27): the member reads «Kiểu số liệu»,
 * never the prop's own name («kind»). A prop with no label of its own yet reads «Nội dung», so a
 * new prop never shows its name. Every prop the form draws has a label (BlockFormLabelsTest).
 */
final class PropLabel
{
    public static function for(string $key): string
    {
        $id = 'entries.prop.'.$key;
        $label = Cast::string(__($id));

        return $label !== '' && $label !== $id ? $label : Cast::string(__('entries.prop_fallback'));
    }
}
