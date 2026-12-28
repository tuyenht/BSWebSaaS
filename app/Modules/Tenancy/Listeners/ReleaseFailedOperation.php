<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Listeners;

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Laravel\Octane\Events\TickTerminated;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\Listeners\FlushTemporaryContainerInstances;

/**
 * An Octane request that ends in a worker error (its answer could not be sent, or its terminate step
 * failed) skips the releases Octane makes at a normal end. This makes the same two, so the next
 * request on this worker starts clean:
 *  - the controller kept on the matched route, with every per-request service injected in it (the
 *    route objects live as long as the worker);
 *  - the per-request services resolved from the base application, which every later request is cloned
 *    from (the event dispatcher builds its listeners from the base application).
 *
 * Registered before the error is reported (config/octane.php): a listener that throws stops the ones
 * after it, and reporting can fail. A task, a tick or a request that failed before it was routed has
 * no route: only the second release applies.
 */
final readonly class ReleaseFailedOperation
{
    /** @param  Application  $base  the worker's own application: Octane's events reach listeners built from it */
    public function __construct(private Application $base, private FlushTemporaryContainerInstances $temporary) {}

    public function handle(WorkerErrorOccurred $event): void
    {
        $request = $event->sandbox->bound('request') ? $event->sandbox->make('request') : null;
        $route = $request instanceof Request ? $request->route() : null;

        if ($route instanceof Route) {
            $route->flushController();
        }

        // Octane's own listener for a normal end. It reads both applications from the event, and a
        // worker error names only the sandbox, so it is handed the pair here.
        $this->temporary->handle(new TickTerminated($this->base, $event->sandbox));
    }
}
