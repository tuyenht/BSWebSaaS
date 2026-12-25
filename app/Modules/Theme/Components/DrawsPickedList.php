<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

/** A block with a hand-picked list that can say which of its keys visitors would see, so a module that may not name it can ask. */
interface DrawsPickedList
{
    /** @return list<string> the valid keys of one saved list, as the block reads them */
    public function pickedKeys(mixed $saved): array;

    /**
     * @param  list<string>  $keys  of any number of lists
     * @return list<string> those the block would draw, read at once
     */
    public function drawnKeys(array $keys): array;
}
