<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use Illuminate\Support\Facades\RateLimiter;

/**
 * How many tools one person and one website may run in a minute, over all their connections. They come on top
 * of the limit of the connection itself (AuthenticateConnection). A call refused for the person is not counted
 * for the website.
 */
final readonly class CallLimits
{
    public const int PER_PERSON = 40;

    public const int PER_WEBSITE = 20;

    /** @throws ToolRefused */
    public function take(Connection $connection): void
    {
        $this->count('mcp-tool-person:'.$connection->person->id, self::PER_PERSON);
        $this->count('mcp-tool-website:'.$connection->siteId(), self::PER_WEBSITE);
    }

    /** @throws ToolRefused */
    private function count(string $key, int $most): void
    {
        if (RateLimiter::hit($key) > $most) {
            throw new ToolRefused(ToolProblem::Busy, ['seconds' => max(1, RateLimiter::availableIn($key))]);
        }
    }
}
