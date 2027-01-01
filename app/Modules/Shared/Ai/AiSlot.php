<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Contracts\AiUsageBook;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Str;
use Throwable;

/**
 * One running part of an AI job (AiGateway::acquire()): the website's slot it holds (its index among
 * the website's `concurrent` ones), the platform's and, for a job that runs inside a web request, its place
 * among all long waits (WaitingPlaces), as cache locks, and the hold it takes on the
 * subscription's book while it runs (AiGateway::reserve(), a database row that expires by itself).
 * Released once, by the caller: at once when the part fails, after the request commits when it wrote
 * (so the job's lock covers the charge until other requests can see it). The hold is let go unless
 * the part settled it, and a release that fails (the cache store or the database down) is reported
 * and left to the locks' and the hold's own expiry, so it never turns a finished part into an error
 * that rolls it back. `usage` adds up the provider calls the part made and their tokens (every call:
 * the first, a retry, a repair), which AiGateway::settle() records with the attempt.
 *
 * One request's object (never shared between requests).
 */
final class AiSlot
{
    private bool $released = false;

    private ?AiHold $hold = null;

    private bool $settled = false;

    private ?string $attempt = null;

    private ?int $started = null;

    private ?CarbonImmutable $startedAt = null;

    /** The provider calls the part made and their tokens. */
    public readonly AiUsageMeter $usage;

    /** @param  list<Lock>  $locks */
    public function __construct(
        public readonly AiTask $task,
        public readonly int $siteId,
        public readonly int $index,
        private readonly array $locks,
        private readonly ?AiUsageBook $book = null,
    ) {
        $this->usage = new AiUsageMeter;
    }

    /** The part's hold on the book, once AiGateway::reserve() took it. */
    public function hold(): ?AiHold
    {
        return $this->hold;
    }

    /** AiGateway::reserve() took $hold for this part. */
    public function held(AiHold $hold): void
    {
        $this->hold = $hold;
        $this->settled = false;
    }

    /** The part's attempt at the AI starts now: its ulid (made now, so its time is the call's) and its clock. */
    public function begin(): void
    {
        $this->attempt = (string) Str::ulid();
        $this->started = hrtime(true);
        $this->startedAt = CarbonImmutable::now();
    }

    /** When begin() was called, the time its calls are priced at; null when the attempt never began. */
    public function startedAt(): ?CarbonImmutable
    {
        return $this->startedAt;
    }

    /** The ulid of the attempt begun (one made now when none was). */
    public function attempt(): string
    {
        return $this->attempt ??= (string) Str::ulid();
    }

    /** Milliseconds since begin(), or null when the attempt never began. */
    public function latencyMs(): ?int
    {
        return $this->started === null ? null : (int) round((hrtime(true) - $this->started) / 1_000_000);
    }

    /** The hold was settled in the caller's transaction: release() leaves it to that transaction. */
    public function settled(): void
    {
        $this->settled = true;
    }

    /** The caller's savepoint that settled the hold was rolled back: the hold is back and release() lets it go. */
    public function unsettled(): void
    {
        $this->settled = false;
    }

    /** Let the hold (unless settled) and the locks go (once). */
    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        if ($this->hold !== null && ! $this->settled && $this->book !== null) {
            try {
                $this->book->release($this->hold);
            } catch (Throwable $e) {
                report($e);
            }
        }
        self::releaseAll($this->locks);
    }

    /** @param  list<Lock>  $locks */
    public static function releaseAll(array $locks): void
    {
        foreach ($locks as $lock) {
            try {
                $lock->release();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
