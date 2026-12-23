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

    /**
     * @param  list<string>  $hosts  hosts whose purge still waits in the line, and is still being tried
     * @param  list<string>  $refused  those of them whose calls the edge refused
     */
    public static function stillWaiting(array $hosts, array $refused = []): self
    {
        $what = 'A purge of edge-cached pages has waited more than ten minutes; stale pages stay until it goes through or they expire';

        return new self($hosts, 0, $refused === [] ? $what : $what.' (refused by the edge: '.implode(', ', array_slice($refused, 0, 10)).')');
    }

    /** @param list<string> $hosts hosts whose purge the edge refused until every page from before it had expired */
    public static function expired(array $hosts): self
    {
        return new self($hosts, 0, 'A purge by host that the edge cache refuses has waited a day and is no longer tried, as the pages from before it have expired');
    }

    /** @param list<string> $hosts hosts of a sweep that found no room in the pace of purges, and still waits for it */
    public static function noTurn(array $hosts): self
    {
        return new self($hosts, 0, 'A sweep of edge-cached pages has waited more than an hour for its turn; stale pages stay until it goes out or they expire');
    }
}
