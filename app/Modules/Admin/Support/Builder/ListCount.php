<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Theme\Chrome\BranchMap;
use App\Modules\Theme\Components\ListDisplay;

/**
 * How many items the page draws in a list block, asked where the page asks: the block's own items
 * (no query), the website's branches, or one read of the ids of its posts or products.
 */
final class ListCount
{
    /** @param  array<array-key, mixed>  $props */
    public static function of(string $type, array $props, string $locale): int
    {
        return match ($type) {
            'entry_grid' => app(EntryGridComponent::class)->listCount($props, $locale),
            'product_grid' => app(ProductGridComponent::class)->listCount($props),
            'branches' => count(app(BranchMap::class)->cards($locale)),
            default => ListDisplay::most($type, $props),
        };
    }
}
