<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Actions\ImportImages;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\RateLimiter;

/**
 * How many pictures the tools may bring into one website in a day, counted from the first one: every one that may
 * have been downloaded, whatever became of it. How many drafts they may try to write there in a day: counted before
 * they are written, so a call that is killed on the way keeps all of its places until the day is over; how many
 * redirects, counted in the same way. And how many
 * tools one person and one website may run in a minute, over all their connections. They come on top of the limit of
 * the connection itself (AuthenticateConnection). A call refused for the person is not counted for the website.
 */
final readonly class CallLimits
{
    public const int PER_PERSON = 40;

    public const int PER_WEBSITE = 20;

    public const int PICTURES_A_DAY = 5_000;

    public const int DRAFTS_A_DAY = 2_000;

    public const int REDIRECTS_A_DAY = 10_000;

    private const int DAY = 86_400;

    /** Seconds until a call past a day's limit is to come again when the timer of its counter says nothing. */
    private const int LATER = 3_600;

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

    /**
     * Whether the website has room for $many more drafts today, before anything is fetched for them. It holds nothing
     * back: takeDrafts() does.
     *
     * @throws ToolRefused
     */
    public function drafts(Connection $connection, int $many): void
    {
        self::room(self::draftKey($connection), $many, self::DRAFTS_A_DAY);
    }

    /**
     * Counts $many drafts before they are written, or none and refuses. Those that were not tried after all are given
     * back (giveBackDrafts).
     *
     * @throws ToolRefused
     */
    public function takeDrafts(Connection $connection, int $many): void
    {
        self::reserve(self::draftKey($connection), $many, self::DRAFTS_A_DAY);
    }

    public function giveBackDrafts(Connection $connection, int $many): void
    {
        self::giveBack(self::draftKey($connection), $many);
    }

    /**
     * Whether the website has room for $many more redirects today; as drafts() it holds nothing back.
     *
     * @throws ToolRefused
     */
    public function redirects(Connection $connection, int $many): void
    {
        self::room(self::redirectKey($connection), $many, self::REDIRECTS_A_DAY);
    }

    /**
     * Counts $many redirects before they are written, or none and refuses, as takeDrafts() does.
     *
     * @throws ToolRefused
     */
    public function takeRedirects(Connection $connection, int $many): void
    {
        self::reserve(self::redirectKey($connection), $many, self::REDIRECTS_A_DAY);
    }

    public function giveBackRedirects(Connection $connection, int $many): void
    {
        self::giveBack(self::redirectKey($connection), $many);
    }

    /** @throws ToolRefused */
    private static function room(string $key, int $many, int $most): void
    {
        if (Cast::int(RateLimiter::attempts($key)) + $many > $most) {
            self::over($key);
        }
    }

    /**
     * Counted and judged in one step, for two calls write at once.
     *
     * @throws ToolRefused
     */
    private static function reserve(string $key, int $many, int $most): void
    {
        if (RateLimiter::increment($key, self::DAY, $many) > $most) {
            self::giveBack($key, $many);
            self::over($key);
        }
    }

    /** A counter that ended since these were counted holds none of them: what would take it below 0 is put back. */
    private static function giveBack(string $key, int $many): void
    {
        if ($many <= 0) {
            return;
        }
        $left = RateLimiter::decrement($key, self::DAY, $many);
        if ($left < 0) {
            RateLimiter::increment($key, self::DAY, min($many, -$left));
        }
    }

    /**
     * A counter whose places were all given back begins its day anew with the next one, but its timer does not: it
     * may have ended while the counter still stands, and «a second» would be wrong then.
     *
     * @throws ToolRefused
     */
    private static function over(string $key): never
    {
        $left = RateLimiter::availableIn($key);

        throw new ToolRefused(ToolProblem::Busy, ['seconds' => $left > 0 ? $left : self::LATER]);
    }

    private static function redirectKey(Connection $connection): string
    {
        return 'mcp-redirects-website:'.$connection->siteId();
    }

    private static function draftKey(Connection $connection): string
    {
        return 'mcp-drafts-website:'.$connection->siteId();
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
