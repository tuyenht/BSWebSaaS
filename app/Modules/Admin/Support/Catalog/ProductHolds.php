<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Catalog;

use App\Modules\Admin\Support\EditHolds;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Identity\Models\User;

/** The products somebody else has open in the editor, in the product list's words (EditHolds). */
final readonly class ProductHolds
{
    public function __construct(private EditHolds $holds) {}

    /**
     * @param  list<int>  $productIds
     * @return array<int, array{label: string, why: string, said: string, unsaved: string, tip: string}> by product id
     */
    public function on(array $productIds, User $viewer): array
    {
        return $this->holds->on(EditTargetKind::Product, $productIds, $viewer, 'catalog.held_why');
    }
}
