<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

/**
 * What an editor can have open (EditPresence). The value is what the browser sends.
 */
enum EditTargetKind: string
{
    /** A page or a post. */
    case Entry = 'entry';

    case Product = 'product';

    /** The column of edit_sessions that names the item. */
    public function column(): string
    {
        return match ($this) {
            self::Entry => 'entry_id',
            self::Product => 'product_id',
        };
    }
}
