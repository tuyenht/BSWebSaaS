<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Shared\Support\Cast;

/**
 * What a block's field is called in the builder's form (board 27): the member reads «Kiểu số liệu»,
 * never the prop's own name («kind»). A prop with no label of its own yet reads «Nội dung», so a
 * new prop never shows its name. Every prop the form draws has a label (BlockFormLabelsTest). A kind of
 * block that means something narrower by a prop has its own wording for it (entries.prop_of.{type}.{key}).
 */
final class PropLabel
{
    public static function for(string $key, ?string $type = null): string
    {
        if ($type !== null) {
            $own = 'entries.prop_of.'.$type.'.'.$key;
            $label = Cast::string(__($own));
            if ($label !== '' && $label !== $own) {
                return $label;
            }
        }

        $id = 'entries.prop.'.$key;
        $label = Cast::string(__($id));

        return $label !== '' && $label !== $id ? $label : Cast::string(__('entries.prop_fallback'));
    }
}
