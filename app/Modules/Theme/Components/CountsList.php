<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

/** A block that can say how many items its list draws, so a module that may not name it can ask. */
interface CountsList
{
    /** @param  array<string, mixed>  $props */
    public function listCount(array $props): int;
}
