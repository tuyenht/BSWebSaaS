<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use Illuminate\Support\Facades\Log;

/**
 * One line in the log for each run of a tool: no address, no title and nothing the caller sent, except the host
 * name of an old website that was read, with the number of requests it got.
 */
final readonly class CallLog
{
    /** @param  array<string, int>  $counts  how many items came out how */
    public function write(string $tool, ?Connection $connection, string $website, string $outcome, array $counts, int $milliseconds, CallNotes $notes = new CallNotes): void
    {
        Log::info('mcp.tool', [
            'tool' => $tool,
            'connection' => $connection?->grant->ulid,
            'website' => $website,
            'outcome' => $outcome,
            'counts' => $counts,
            'ms' => $milliseconds,
            ...($notes->oldHost === null ? [] : ['old_host' => $notes->oldHost, 'requests' => $notes->requests]),
        ]);
    }
}
