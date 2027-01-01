<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A chunk of a permalink run could not have the categories, its items or an address to itself
 * (ReflowSitePermalinks::chunk): someone is changing one of them. Nothing is wrong with the addresses: the caller's transaction rolls back and the
 * same chunk runs again a little later.
 */
final class PermalinkChunkBusyException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('A category or an item of this chunk is being changed: run the chunk again.', 0, $previous);
    }
}
