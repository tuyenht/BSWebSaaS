<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use RuntimeException;

/**
 * A purge by host did not go through: these hosts serve old pages until it does, or until they
 * expire. Reported (not thrown) so the exception reporting, and the monitoring summary that counts
 * it, show the fault.
 */
final class EdgePurgeRefused extends RuntimeException
{
    /** @param list<string> $hosts */
    public function __construct(
        public readonly array $hosts,
        int $attempts,
        string $what = 'The edge cache refused a purge by host after %d tries; stale pages stay until they expire',
    ) {
        parent::__construct(sprintf($what, $attempts).': '.implode(', ', array_slice($hosts, 0, 10)).(count($hosts) > 10 ? sprintf(' and %d more', count($hosts) - 10) : ''));
    }

    /** @param list<string> $hosts hosts whose purge still waits in the line, and is still being tried */
    public static function stillWaiting(array $hosts): self
    {
        return new self($hosts, 0, 'A purge of edge-cached pages has waited more than ten minutes; stale pages stay until it goes through or they expire');
    }
}
