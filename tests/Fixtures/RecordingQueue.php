<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\SyncQueue;

/**
 * A queue that keeps what is pushed instead of running it, and, unlike Queue::fake(), holds an
 * after-commit job back until its transaction commits, as every real queue does.
 */
final class RecordingQueue extends SyncQueue
{
    /** @var list<object|string> */
    public array $pushed = [];

    /** Set to make every push fail with it. */
    public ?\Throwable $fault = null;

    /** Makes it the default queue of this test. */
    public static function install(): self
    {
        $queue = new self;
        app('queue')->extend('recording', static fn (): ConnectorInterface => new readonly class($queue) implements ConnectorInterface
        {
            public function __construct(private RecordingQueue $queue) {}

            public function connect(array $config): Queue
            {
                return $this->queue;
            }
        });
        config(['queue.connections.recording' => ['driver' => 'recording'], 'queue.default' => 'recording']);

        return $queue;
    }

    /** How many jobs carry a notification of this class (one per channel). */
    public function notices(string $class): int
    {
        return count(array_filter(
            $this->pushed,
            static fn (object|string $job): bool => $job instanceof SendQueuedNotifications && $job->notification instanceof $class,
        ));
    }

    #[\Override]
    protected function executeJob($job, $data = '', $queue = null): int
    {
        if ($this->fault !== null) {
            throw $this->fault;
        }
        $this->pushed[] = $job;

        return 0;
    }
}
