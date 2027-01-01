<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Cms\Exceptions\CategoryMoveUnderWayException;
use App\Modules\Cms\Exceptions\SectionChangedMeanwhileException;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ConcurrencyError;
use Throwable;

/**
 * What a person is told when the step they asked for met another write and was taken back (ConcurrencyError). The
 * step runs in a transaction of its own, so the page goes on and the step can be tried again; what was saved before
 * it stays saved, and the sentence says so.
 */
trait SaysTryAgain
{
    /**
     * The sentence for a lock conflict, which goes to the log as well, but for a colleague's ordinary change of the
     * categories; anything else is thrown on.
     */
    private function conflict(Throwable $e): string
    {
        if (! ConcurrencyError::is($e)) {
            throw $e;
        }
        if (! $e instanceof SectionChangedMeanwhileException && ! $e instanceof CategoryMoveUnderWayException) {
            report($e);   // an earlier failed statement looks the same from here, and must not go unseen
        }
        app(SectionResolver::class)->flush();   // the next try reads the sections anew

        return Cast::string(__('entries.conflict_again'));
    }
}
