<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Actions\ImportImages;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use Illuminate\Support\Facades\RateLimiter;

/**
 * How many pictures the tools may bring into one website in a day, counted from the first one: every one that may
 * have been downloaded, whatever became of it. And how many tools one person and one website may run in a minute,
 * over all their connections. They come on top of the limit of the connection itself (AuthenticateConnection). A
 * call refused for the person is not counted for the website.
 */
final readonly class CallLimits
{
    public const int PER_PERSON = 40;

    public const int PER_WEBSITE = 20;

    public const int PICTURES_A_DAY = 5_000;

    private const int DAY = 86_400;

    /** @throws ToolRefused */
    public function take(Connection $connection): void
    {
        $this->count('mcp-tool-person:'.$connection->person->id, self::PER_PERSON);
        $this->count('mcp-tool-website:'.$connection->siteId(), self::PER_WEBSITE);
    }

    /**
     * Whether the website may still try all the pictures of one call today. Only while the place of OldWebsites is
     * held does the answer stand until the call has counted its own.
     *
     * @throws ToolRefused
     */
    public function pictures(Connection $connection): void
    {
        $key = self::pictureKey($connection);
        if (RateLimiter::attempts($key) > self::PICTURES_A_DAY - ImportImages::MAX_ITEMS) {
            throw new ToolRefused(ToolProblem::Busy, ['seconds' => max(1, RateLimiter::availableIn($key))]);
        }
    }

    public function countPictures(Connection $connection, int $tried): void
    {
        if ($tried > 0) {
            RateLimiter::increment(self::pictureKey($connection), self::DAY, $tried);
        }
    }

    private static function pictureKey(Connection $connection): string
    {
        return 'mcp-pictures-website:'.$connection->siteId();
    }

    /** @throws ToolRefused */
    private function count(string $key, int $most): void
    {
        if (RateLimiter::hit($key) > $most) {
            throw new ToolRefused(ToolProblem::Busy, ['seconds' => max(1, RateLimiter::availableIn($key))]);
        }
    }
}
