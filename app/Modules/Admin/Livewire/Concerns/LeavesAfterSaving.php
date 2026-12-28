<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use Illuminate\Support\Js;

/**
 * Leaving an editor whose work has just been saved. A plain redirect draws nothing, so the page still counts the
 * changes it had before the save and would ask about them; bsLeaveTo tells the unsaved-changes guard to let go first.
 *
 * What the next screen says goes with session()->put and is taken there with session()->pull: Livewire drops flashed
 * data from an answer that carries no redirect.
 */
trait LeavesAfterSaving
{
    private function leaveSaved(string $url): void
    {
        $this->skipRender();
        $this->js('window.bsLeaveTo('.Js::encode($url).')');
    }
}
