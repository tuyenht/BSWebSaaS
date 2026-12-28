<?php

use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Listeners\ReleaseFailedOperation;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\TickReceived;
use Laravel\Octane\Events\TickTerminated;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\Listeners\FlushOnce;
use Laravel\Octane\Listeners\FlushTemporaryContainerInstances;
use Laravel\Octane\Listeners\ReportException;
use Laravel\Octane\Swoole\TaskResult;
use Tests\Fixtures\WorkerRun;

/*
 * One Octane worker serves the requests of every website, one after the other. When a request's answer
 * cannot be sent, or its terminate step fails, Octane skips the releases it makes at a normal end. The
 * next request, for another website, must still start from nothing. These run Octane's own Worker with
 * the listeners of config/octane.php.
 */

/** A per-request service that remembers the first website it is asked for, as the real memos do. */
final class FrlnMemo
{
    private ?int $site = null;

    public function site(): int
    {
        return $this->site ??= app(CurrentSite::class)->id();
    }
}

final readonly class FrlnController
{
    public function __construct(private CurrentSite $current, private FrlnMemo $memo) {}

    public function __invoke(): string
    {
        event('frln.visited');

        return ($this->current->hasId() ? 'website '.$this->current->id() : 'no website').', remembers '.$this->memo->site();
    }
}

/** Built by the event dispatcher from the worker's base application, like every listener class. */
final readonly class FrlnListener
{
    public function __construct(private FrlnMemo $memo) {}

    public function handle(): void
    {
        $this->memo->site();
    }
}

beforeEach(function (): void {
    seedTenancy();
    app()->scoped(FrlnMemo::class);
    Route::get('/frln-page', FrlnController::class)->middleware(SetCurrentSite::class);
    $this->faults = Exceptions::fake();
    $this->run = new WorkerRun(app());

    // One failure of the terminate step, when a test asks for it.
    $this->failTerminate = false;
    Event::listen(Terminating::class, function (): void {
        if ($this->failTerminate) {
            $this->failTerminate = false;

            throw new RuntimeException('the terminate step failed');
        }
    });
});

afterEach(function (): void {
    // The worker leaves the shared managers pointed at its last, emptied clone; the next operation
    // would point them at its own. Point them back at the test's application.
    foreach (config('octane.listeners')[TickReceived::class] as $listener) {
        app($listener)->handle(new TickReceived(app(), app()));
    }
});

it('answers the next website from its own services after a request that failed', function (string $step): void {
    $step === 'sending' ? $this->run->refuseNextAnswer = true : $this->failTerminate = true;
    $this->run->get('http://a.test/frln-page');
    $this->faults->assertReported(RuntimeException::class);

    expect($this->run->get('http://b.test/frln-page'))->toBe('website 2, remembers 2')
        ->and($this->run->get('http://a.test/frln-page'))->toBe('website 1, remembers 1');
})->with(['while sending its answer' => 'sending', 'in its terminate step' => 'terminate']);

it('forgets the services a listener class of the failed request was given', function (string $step): void {
    Event::listen('frln.visited', FrlnListener::class);
    $step === 'sending' ? $this->run->refuseNextAnswer = true : $this->failTerminate = true;
    $this->run->get('http://a.test/frln-page');

    expect($this->run->get('http://b.test/frln-page'))->toBe('website 2, remembers 2');
})->with(['while sending its answer' => 'sending', 'in its terminate step' => 'terminate']);

it('starts the next request clean even when the fault cannot be reported', function (): void {
    app()->instance(ExceptionHandler::class, new class(app()) extends Handler
    {
        #[Override]
        public function report(Throwable $e): void
        {
            throw new LogicException('the fault could not be reported');
        }
    });
    $team = app(TeamContext::class);
    $platform = app(PlatformAccess::class);
    $verdicts = new ReflectionProperty(PlatformAccess::class, 'superAdminMemo');
    $team->force(1);
    $verdicts->setValue($platform, [7 => true]);
    $this->run->refuseNextAnswer = true;
    expect(fn () => $this->run->get('http://a.test/frln-page'))->toThrow(LogicException::class, 'could not be reported')
        ->and($team->isForced())->toBeFalse()
        ->and($verdicts->getValue($platform))->toBe([]);

    expect($this->run->get('http://b.test/frln-page'))->toBe('website 2, remembers 2');
});

it('clears the website, the team and the platform verdicts a failed request left set', function (): void {
    $site = app(CurrentSite::class);
    $team = app(TeamContext::class);
    $platform = app(PlatformAccess::class);
    $verdicts = new ReflectionProperty(PlatformAccess::class, 'superAdminMemo');
    $this->run->worker->onRequestHandled(function () use ($site, $team, $platform, $verdicts): void {
        $site->setId(1);
        $team->force(1);
        $verdicts->setValue($platform, [7 => true]);

        throw new RuntimeException('failed with the state still set');
    });
    $this->run->get('http://a.test/frln-page');

    expect($site->hasId())->toBeFalse()
        ->and($team->isForced())->toBeFalse()
        ->and($verdicts->getValue($platform))->toBe([]);
});

it('releases on a worker error, before it is reported, everything the configuration releases at a normal end', function (): void {
    /** @var array<class-string, list<class-string>> $listeners */
    $listeners = config('octane.listeners');
    $atNormalEnd = collect([RequestTerminated::class, TaskTerminated::class, TickTerminated::class, OperationTerminated::class])
        ->flatMap(fn (string $event): array => $listeners[$event])
        ->unique()
        // the first runs again when the next operation starts; the second is called by ReleaseFailedOperation
        ->reject(fn (string $listener): bool => in_array($listener, [FlushOnce::class, FlushTemporaryContainerInstances::class], true))
        ->values()->all();
    $onError = $listeners[WorkerErrorOccurred::class];
    $beforeReport = array_slice($onError, 0, (int) array_search(ReportException::class, $onError, true));

    expect($listeners[RequestReceived::class])->toContain(FlushOnce::class)
        ->and($listeners[TaskReceived::class])->toContain(FlushOnce::class)
        ->and($listeners[TickReceived::class])->toContain(FlushOnce::class)
        ->and($beforeReport)->toContain(ReleaseFailedOperation::class, ...$atNormalEnd);
});

it('adds no fault of its own when there is no route or no controller to release', function (Closure $fail): void {
    $fail($this->run);

    $this->faults->assertReportedCount(1);
    $this->faults->assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'planned');
    expect($this->run->worker->handleTask(fn (): string => 'done'))->toBeInstanceOf(TaskResult::class)
        ->and($this->run->get('http://b.test/frln-page'))->toBe('website 2, remembers 2');
})->with([
    'a task' => [fn (WorkerRun $run) => $run->worker->handleTask(fn () => throw new RuntimeException('planned'))],
    'a tick' => [function (WorkerRun $run): void {
        $failing = true;
        Event::listen(TickReceived::class, function () use (&$failing): void {
            if ($failing) {
                $failing = false;

                throw new RuntimeException('planned');
            }
        });
        $run->worker->handleTick();
    }],
    'a request that failed before it was routed' => [function (WorkerRun $run): void {
        $failing = true;
        Event::listen(RequestReceived::class, function () use (&$failing): void {
            if ($failing) {
                $failing = false;

                throw new RuntimeException('planned');
            }
        });
        $run->get('http://a.test/frln-page');
    }],
    'a route without a controller' => [function (WorkerRun $run): void {
        Route::get('/frln-closure', fn (): string => 'closure');
        $failing = true;
        $run->worker->onRequestHandled(function () use (&$failing): void {
            if ($failing) {
                $failing = false;

                throw new RuntimeException('planned');
            }
        });
        $run->get('http://a.test/frln-closure');
    }],
    'the worker between two requests' => [fn () => event(new WorkerErrorOccurred(new RuntimeException('planned'), app()))],
]);
