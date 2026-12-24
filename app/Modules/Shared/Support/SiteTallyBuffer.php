<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

/**
 * Per-website counts buffered in Valkey, so counting something never writes to Postgres: under the
 * tally's own key prefix, one hash per website, `{prefix}{site}` → {field: count}, bumped with
 * HINCRBY, plus the set `{prefix}dirty` of the websites that have any. What a field means is the
 * tally's business; SiteTallyFlush later turns each hash into rows.
 *
 * Recording is fail-OPEN: a Valkey hiccup must never surface on a visitor's request, so it is
 * swallowed and that one is simply not counted. A capped field is added only while the website's
 * live hash holds fewer than `fieldCap` fields; a field already there, and a field that is not
 * capped, always counts.
 *
 * Flushing moves a website's counts through two keys: `take()` renames the live hash to
 * `{prefix}flushing:{site}` (taken, not yet written), `claim()` renames that to
 * `{prefix}applying:{site}` right before the database write, and `done()` deletes it once the
 * write committed. A taken key is safe to write again; an applying key never is (its write may
 * have committed), so a run that finds one left over drops it instead of writing it twice.
 *
 * Holds nothing but its two constructor values: all state is in Valkey.
 */
final class SiteTallyBuffer
{
    /**
     * Bump a field of the live hash and mark the website dirty, in one atomic step; a NEW capped
     * field only while the hash holds fewer than the cap. KEYS: live hash, dirty set. ARGV: field,
     * cap, site, capped ('1' or '0').
     */
    private const string RECORD_SCRIPT = <<<'LUA'
        if ARGV[4] == '1' and redis.call('HEXISTS', KEYS[1], ARGV[1]) == 0 and redis.call('HLEN', KEYS[1]) >= tonumber(ARGV[2]) then
            return 0
        end
        redis.call('HINCRBY', KEYS[1], ARGV[1], 1)
        redis.call('SADD', KEYS[2], ARGV[3])
        return 1
        LUA;

    /** Keys looked at per SCAN step of the leftover sweep. */
    private const int SCAN_COUNT = 500;

    public function __construct(private readonly string $prefix, private readonly int $fieldCap) {}

    /** Count one on `field` of the website `siteId`; `capped`: the field cap applies to it. */
    public function record(int $siteId, string $field, bool $capped): void
    {
        try {
            Redis::eval(
                self::RECORD_SCRIPT, 2,
                $this->prefix.$siteId, $this->dirtyKey(),
                $field, $this->fieldCap, $siteId,
                $capped ? '1' : '0',
            );
        } catch (Throwable) {
            // best-effort tally: never let it break a visitor's request
        }
    }

    /**
     * Up to `count` websites with buffered counts, taken off the dirty set.
     *
     * @return list<int>
     */
    public function popDirty(int $count): array
    {
        $popped = Redis::spop($this->dirtyKey(), $count);
        if (! is_array($popped)) {
            return [];
        }

        $sites = [];
        foreach ($popped as $id) {
            $site = Cast::int($id);
            if ($site > 0) {
                $sites[] = $site;
            }
        }

        return $sites;
    }

    /** How many websites have buffered counts now. */
    public function dirtyCount(): int
    {
        return Cast::int(Redis::scard($this->dirtyKey()));
    }

    /** Mark websites as having buffered counts (after a flush that failed for them). */
    public function markDirty(int ...$siteIds): void
    {
        if ($siteIds !== []) {
            Redis::sadd($this->dirtyKey(), ...array_map(strval(...), $siteIds));
        }
    }

    /**
     * Take a website's buffered counts for flushing: the hash is renamed to the website's working key
     * in one step, so a count arriving meanwhile starts a fresh hash instead of being lost between the
     * read and the delete. A working key left by a flush that died is taken first, as it is; `more`
     * then says the live hash still waits, and the caller marks the website dirty once its run is
     * over. Empty counts when there is nothing.
     *
     * @return array{counts: array<string, int>, more: bool}
     */
    public function take(int $siteId): array
    {
        $live = $this->prefix.$siteId;
        $working = $this->workingKey($siteId);
        $more = false;

        if (Cast::int(Redis::exists($working)) > 0) {
            $more = Cast::int(Redis::exists($live)) > 0;
        } elseif (Cast::int(Redis::exists($live)) === 0 || Redis::rename($live, $working) !== true) {
            return ['counts' => [], 'more' => false];
        }

        $raw = Redis::hgetall($working);
        $counts = [];
        foreach (is_array($raw) ? $raw : [] as $field => $count) {
            $counts[(string) $field] = Cast::int($count);
        }

        return ['counts' => $counts, 'more' => $more];
    }

    /**
     * The taken counts are about to be written: from here on the key must never be written again, so
     * it moves to the applying key (one RENAME). Call it right before the database write.
     */
    public function claim(int $siteId): void
    {
        // RENAME of a missing key returns false (it does not throw): another run took these counts.
        if (Redis::rename($this->workingKey($siteId), $this->applyingKey($siteId)) !== true) {
            throw new RuntimeException("The taken counts of site {$siteId} are gone: another run has them.");
        }
    }

    /** The write failed and rolled back: the counts go back to the working key for the next run. */
    public function release(int $siteId): void
    {
        if (Redis::rename($this->applyingKey($siteId), $this->workingKey($siteId)) !== true) {
            throw new RuntimeException("The claimed counts of site {$siteId} are gone: they cannot be put back.");
        }
    }

    /** The claimed counts are stored (or are to be dropped): delete them. */
    public function done(int $siteId): void
    {
        Redis::del($this->applyingKey($siteId));
    }

    /**
     * One SCAN pass over this buffer's keys (cursor by cursor, never KEYS), sorted by kind: `live`
     * and `taken` are websites whose counts wait in a live hash or a working key (a run that died may
     * have taken them off the dirty set), `applying` are websites with an applying key left over.
     *
     * @return array{live: list<int>, taken: list<int>, applying: list<int>}
     */
    public function leftovers(): array
    {
        $connection = Redis::connection();
        $full = Cast::string($connection->_prefix('')).$this->prefix;
        $pattern = '/\A'.preg_quote($full, '/').'(?:(flushing|applying):)?([1-9]\d*)\z/';
        $match = addcslashes($full, '*?[]\\').'*'; // the prefix is literal text, not a glob
        $found = ['live' => [], 'taken' => [], 'applying' => []];
        $cursor = null;

        do {
            $step = $connection->scan($cursor, ['match' => $match, 'count' => self::SCAN_COUNT]);
            if (! is_array($step)) {
                break;
            }
            [$cursor, $keys] = $step;
            foreach (is_array($keys) ? $keys : [] as $key) {
                if (is_string($key) && preg_match($pattern, $key, $m) === 1) {
                    $kind = match ($m[1]) {
                        'flushing' => 'taken',
                        'applying' => 'applying',
                        default => 'live',
                    };
                    $found[$kind][(int) $m[2]] = (int) $m[2];
                }
            }
        } while ($cursor !== 0 && $cursor !== '0' && $cursor !== null);

        return array_map(array_values(...), $found);
    }

    /**
     * Drop the applying keys of these websites: their write may or may not have committed, so they
     * are never written again.
     *
     * @param  list<int>  $sites
     */
    public function dropClaims(array $sites): void
    {
        foreach (array_chunk($sites, self::SCAN_COUNT) as $chunk) {
            Redis::del(...array_map(fn (int $site): string => $this->applyingKey($site), $chunk));
        }
    }

    private function dirtyKey(): string
    {
        return $this->prefix.'dirty';
    }

    private function workingKey(int $siteId): string
    {
        return $this->prefix.'flushing:'.$siteId;
    }

    private function applyingKey(int $siteId): string
    {
        return $this->prefix.'applying:'.$siteId;
    }
}
