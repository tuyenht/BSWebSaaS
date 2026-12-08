<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Tenancy\Context\CurrentSite;

/**
 * A console screen, or the console face of a screen websites share: it answers only on the console.
 * The shared Livewire endpoint enters a website whenever it is reached under a website's host, so a
 * request that carries a website (CurrentSite set) is answered 404, whoever is signed in and whatever
 * they may do on the console. Livewire calls the hook on every request, the first render and each
 * update, after the screen's own boot() and before any change or action of an update runs; the
 * properties are filled by then, so a shared screen can tell its face from them.
 */
trait ConsoleOnly
{
    public function bootedConsoleOnly(): void
    {
        abort_if($this->isConsoleFace() && app(CurrentSite::class)->hasId(), 404);
    }

    /** Whether this screen is the console's; a screen websites share answers by its face. */
    protected function isConsoleFace(): bool
    {
        return true;
    }
}
