<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use Closure;

/**
 * One time limit shared by every DNS lookup made inside within(): a domain check asks several
 * questions (each spelling's addresses, the target's, the TXT proof) and must end, all of them
 * together, well inside a web request's time limit. AuthoritativeDnsLookup gives each call the
 * smaller of its own budget and what is left here; a lookup that finds no time left answers
 * "unknown". Outside within() nothing is limited beyond each call's own budget.
 *
 * Bound scoped: the limit is the current request's or job's, never carried into the next one.
 */
final class DnsDeadline
{
    /** @var Closure(): float */
    private readonly Closure $clock;

    private ?float $until = null;

    /**
     * @param  (Closure(): float)|null  $clock  monotonic seconds; tests pass a fake one
     */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * Run $work with every lookup inside it sharing at most $seconds. Nested calls keep the
     * earlier end; the previous limit is back once $work returns or throws.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public function within(float $seconds, Closure $work): mixed
    {
        $outer = $this->until;
        $until = ($this->clock)() + $seconds;
        $this->until = $outer === null ? $until : min($outer, $until);

        try {
            return $work();
        } finally {
            $this->until = $outer;
        }
    }

    /** Seconds left under the current limit (0 or less once spent); null when none is set. */
    public function remaining(): ?float
    {
        return $this->until === null ? null : $this->until - ($this->clock)();
    }
}
