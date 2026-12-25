<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\OctaneResponse;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Testing\Fakes\FakeClient;
use Laravel\Octane\Worker;
use RuntimeException;

/**
 * Octane's real Worker over the test's application: every request runs in a clone of it, as on a
 * server. The client keeps the answers it is given, and refuses the next one when told to.
 */
final class WorkerRun extends FakeClient
{
    public bool $refuseNextAnswer = false;

    public readonly Worker $worker;

    public function __construct(Application $base)
    {
        parent::__construct([]);

        $this->worker = new Worker(new class($base) extends ApplicationFactory
        {
            public function __construct(private readonly Application $base)
            {
                parent::__construct($base->basePath());
            }

            #[\Override]
            public function createApplication(array $initialInstances = []): Application
            {
                foreach ($initialInstances as $key => $value) {
                    $this->base->instance($key, $value);
                }

                return $this->warm($this->base);
            }
        }, $this);
        $this->worker->boot();
    }

    /** The body of the answer sent for a GET of $url, or null when none was sent. */
    public function get(string $url): ?string
    {
        $sent = count($this->responses);
        $buffers = ob_get_level();
        $this->worker->handle(Request::create($url), new RequestContext);

        // The worker leaves its output buffer open when the application itself throws; on a server
        // the end of the request closes it.
        while (ob_get_level() > $buffers) {
            ob_end_clean();
        }

        return count($this->responses) > $sent ? (string) $this->responses[$sent]->getContent() : null;
    }

    #[\Override]
    public function respond(RequestContext $context, OctaneResponse $octaneResponse): void
    {
        if ($this->refuseNextAnswer) {
            $this->refuseNextAnswer = false;

            throw new RuntimeException('the answer could not be sent');
        }

        parent::respond($context, $octaneResponse);
    }
}
