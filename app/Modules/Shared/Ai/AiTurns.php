<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Turns on the slots of one AI job, for work of many parts: who finds no slot leaves a mark, and whoever queues a
 * part, a first one or a next one, lets others go first while a mark of somebody else stands.
 *
 *  - A mark says that somebody waits, not who: a digest of the website's and the person's numbers, enough to tell
 *    two of them apart. No tenant's data is in it, and no other website's rows are read for it.
 *  - It lasts SECONDS, longer than a part is put back for: who still waits renews it, who gave up is forgotten.
 *  - Two marks are kept, so one of them is always somebody else's. Two workers may write at the same moment and one
 *    mark be lost; it is there again at the next try. A cache that fails is nobody waiting: the slots themselves
 *    are never decided here.
 *  - A mark does not say which slot was taken. With one platform slot it is always that one; with more, a mark left
 *    for a website's own slot holds others back for one turn too, no longer.
 */
final class AiTurns
{
    /** How long a mark lasts, and how long a part queued meanwhile by somebody else is held back. */
    public const int SECONDS = 20;

    private const int KEPT = 2;

    public static function who(int $siteId, int $userId): string
    {
        return hash('xxh128', $siteId.':'.$userId);
    }

    /** $who found no slot and will try again. */
    public static function waits(AiTask $task, string $who): void
    {
        self::store($task, static fn (array $marks): array => [$who => CarbonImmutable::now()->getTimestamp() + self::SECONDS, ...array_diff_key($marks, [$who => 0])]);
    }

    /** $who has a slot now. */
    public static function came(AiTask $task, string $who): void
    {
        self::store($task, static fn (array $marks): array => array_diff_key($marks, [$who => 0]));
    }

    public static function othersWait(AiTask $task, string $who): bool
    {
        try {
            return array_diff_key(self::marks($task), [$who => 0]) !== [];
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** @param  callable(array<string, int>): array<string, int>  $change */
    private static function store(AiTask $task, callable $change): void
    {
        try {
            $marks = self::marks($task);
            $now = array_slice($change($marks), 0, self::KEPT, preserve_keys: true);
            if ($now !== $marks) {
                Cache::put(self::key($task), $now, self::SECONDS);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array<string, int> the marks still standing, the newest first, each with the time it ends */
    private static function marks(AiTask $task): array
    {
        $marks = [];
        $stored = Cache::get(self::key($task));
        foreach (is_array($stored) ? $stored : [] as $who => $until) {
            if (is_int($until) && $until > CarbonImmutable::now()->getTimestamp()) {
                $marks[(string) $who] = $until;
            }
        }

        return $marks;
    }

    private static function key(AiTask $task): string
    {
        return "ai-{$task->value}:waits";
    }
}
