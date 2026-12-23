<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * What waits to be purged from the edge, for the whole platform, in Valkey: websites (by id) and
 * host names a website no longer has. Writes put a member in; PurgeEdgeLine takes members out, many
 * websites to one Cloudflare call.
 *
 * Nothing is lost on the way. take() removes nothing, so a worker killed in the middle of a purge
 * leaves its members waiting. Each add gives a member a new version (a number that only grows, near
 * the time in milliseconds), and done() removes a member only while it still has the version that
 * was taken: a write made while its purge ran stays and is purged again. Each step is one Lua script.
 *
 * Keys: the members with their versions; the same members by the time they began to wait (taken in
 * that order, so a website written without pause cannot push itself back for ever); the last version
 * given; the mark saying a job was asked for; the refusals in a row and when the next try may run;
 * the versions whose home pages a refused batch already purged; when the alarm last went.
 */
final class EdgePurgeLine
{
    private const string LINE = 'edge_purge:line';

    private const string SINCE = 'edge_purge:since';

    private const string VERSION = 'edge_purge:version';

    private const string KICK = 'edge_purge:kick';

    private const string REFUSALS = 'edge_purge:refusals';

    private const string RETRY_AT = 'edge_purge:retry_at';

    private const string HOMES = 'edge_purge:homes';

    private const string ALARMED = 'edge_purge:alarmed';

    /** Every key of the line. */
    public const array KEYS = [self::LINE, self::SINCE, self::VERSION, self::KICK, self::REFUSALS, self::RETRY_AT, self::HOMES, self::ALARMED];

    /**
     * How long one request for a job spares later writes from asking again. A job that starts takes
     * the mark away, so this only matters when the job asked for was lost: a write after this long asks anew.
     */
    private const int KICK_MS = 10_000;

    /** Seconds added to the wait after each refusal in a row, and the longest wait. */
    private const int RETRY_STEP = 60;

    private const int RETRY_MOST = 300;

    /** A member waiting longer than this raises the alarm, at most once per ALARM_EVERY seconds. */
    private const int OVERDUE = 600;

    private const int ALARM_EVERY = 1800;

    /** KEYS: line, since, version, kick. ARGV: now (ms), kick mark's life (ms), members. Returns 1 when the caller must queue a job. */
    private const string ADD = <<<'LUA'
        local now = tonumber(ARGV[1])
        local version = tonumber(redis.call('GET', KEYS[3])) or 0
        for i = 3, #ARGV do
            version = math.max(now, version + 1)
            redis.call('ZADD', KEYS[1], version, ARGV[i])
            redis.call('ZADD', KEYS[2], 'NX', now, ARGV[i])
        end
        redis.call('SET', KEYS[3], string.format('%.0f', version))
        if redis.call('SET', KEYS[4], '1', 'NX', 'PX', ARGV[2]) then
            return 1
        end
        return 0
        LUA;

    /** KEYS: line, since. ARGV: how many. Returns member, version, member, version… */
    private const string TAKE = <<<'LUA'
        local taken = {}
        for _, member in ipairs(redis.call('ZRANGE', KEYS[2], 0, tonumber(ARGV[1]) - 1)) do
            local version = redis.call('ZSCORE', KEYS[1], member)
            if version then
                taken[#taken + 1] = member
                taken[#taken + 1] = string.format('%.0f', tonumber(version))
            else
                redis.call('ZREM', KEYS[2], member)
            end
        end
        return taken
        LUA;

    /** KEYS: line, since, homes. ARGV: member, version, member, version… */
    private const string DONE = <<<'LUA'
        for i = 1, #ARGV, 2 do
            local version = redis.call('ZSCORE', KEYS[1], ARGV[i])
            if version then
                if tonumber(version) == tonumber(ARGV[i + 1]) then
                    redis.call('ZREM', KEYS[1], ARGV[i])
                    redis.call('ZREM', KEYS[2], ARGV[i])
                    redis.call('HDEL', KEYS[3], ARGV[i])
                else
                    -- written again since it was taken: it waits from that write
                    redis.call('ZADD', KEYS[2], version, ARGV[i])
                end
            end
        end
        return 0
        LUA;

    /** KEYS: refusals, retry_at, homes. ARGV: now (ms), step (ms), longest (ms), member, version… Returns the wait (ms), then the members whose homes are still to purge. */
    private const string REFUSED = <<<'LUA'
        local refusals = redis.call('INCR', KEYS[1])
        local wait = math.min(refusals * tonumber(ARGV[2]), tonumber(ARGV[3]))
        redis.call('SET', KEYS[2], string.format('%.0f', tonumber(ARGV[1]) + wait), 'PX', 3600000)
        redis.call('PEXPIRE', KEYS[1], 3600000)
        local answer = { wait }
        for i = 4, #ARGV, 2 do
            if redis.call('HGET', KEYS[3], ARGV[i]) ~= ARGV[i + 1] then
                redis.call('HSET', KEYS[3], ARGV[i], ARGV[i + 1])
                answer[#answer + 1] = ARGV[i]
            end
        end
        return answer
        LUA;

    /** KEYS: since, alarmed. ARGV: now (ms), overdue after (ms), once per (ms), how many. Returns the overdue members, or none. */
    private const string OVERDUE_MEMBERS = <<<'LUA'
        local now = tonumber(ARGV[1])
        local last = tonumber(redis.call('GET', KEYS[2]))
        if last and now - last < tonumber(ARGV[3]) then
            return {}
        end
        local members = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', now - tonumber(ARGV[2]), 'LIMIT', 0, tonumber(ARGV[4]))
        if #members > 0 then
            redis.call('SET', KEYS[2], ARGV[1], 'PX', ARGV[3])
        end
        return members
        LUA;

    /**
     * A committed change: put the website (and the hosts it no longer has) in the line and see that
     * a job is queued. Never throws, as the write is already saved: when Valkey refuses, the fault is
     * reported and the old per-website job is queued, which puts the website in the line later
     * (it helps when the queue still takes jobs; when it does not, the report is all there is).
     *
     * @param  list<string>  $alsoHosts
     */
    public function queue(int $siteId, array $alsoHosts = []): void
    {
        try {
            $kick = $this->add($siteId, $alsoHosts);
        } catch (Throwable $e) {
            report($e);
            try {
                PurgeSiteEdgeCache::dispatch($siteId, $alsoHosts);
            } catch (Throwable $e) {
                report($e);
            }

            return;
        }

        if ($kick) {
            try {
                PurgeEdgeLine::dispatch();
            } catch (Throwable $e) {
                report($e); // the website waits in the line: the scheduled run queues a job for it
            }
        }
    }

    /**
     * Put the website and these hosts in the line; true when no job was asked for lately.
     *
     * @param  list<string>  $alsoHosts
     */
    public function add(int $siteId, array $alsoHosts = []): bool
    {
        $members = ['s:'.$siteId];
        foreach ($alsoHosts as $host) {
            $members[] = 'h:'.strtolower(rtrim($host, '.'));
        }

        return Cast::int($this->script(self::ADD, [self::LINE, self::SINCE, self::VERSION, self::KICK], [$this->now(), self::KICK_MS, ...$members])) === 1;
    }

    /** A job has started: the next write asks for one again. */
    public function started(): void
    {
        Redis::del(self::KICK);
    }

    /**
     * The members waiting longest, each with its version. Removes nothing.
     *
     * @return array<string, string> member => version
     */
    public function take(int $limit): array
    {
        $flat = Cast::strings((array) $this->script(self::TAKE, [self::LINE, self::SINCE], [$limit]));
        $taken = [];
        for ($i = 0; $i + 1 < count($flat); $i += 2) {
            $taken[$flat[$i]] = $flat[$i + 1];
        }

        return $taken;
    }

    /**
     * Remove the members nothing has written since they were taken.
     *
     * @param  array<string, string>  $taken  as take() gave them
     */
    public function done(array $taken): void
    {
        if ($taken !== []) {
            $this->script(self::DONE, [self::LINE, self::SINCE, self::HOMES], $this->pairs($taken));
        }
    }

    public function waiting(): bool
    {
        return Cast::int(Redis::zcard(self::LINE)) > 0;
    }

    /**
     * The edge refused these members' purge: the wait grows by a step with each refusal in a row.
     *
     * @param  array<string, string>  $taken
     * @return array{wait: int, homes: list<string>} the wait before the next try (ms), and the members whose home pages are not yet purged
     */
    public function refused(array $taken): array
    {
        $answer = (array) $this->script(self::REFUSED, [self::REFUSALS, self::RETRY_AT, self::HOMES], [$this->now(), self::RETRY_STEP * 1000, self::RETRY_MOST * 1000, ...$this->pairs($taken)]);

        return ['wait' => Cast::int($answer[0] ?? 0), 'homes' => Cast::strings(array_slice($answer, 1))];
    }

    /** A purge went through: the next refusal starts from the shortest wait again. */
    public function succeeded(): void
    {
        Redis::del(self::REFUSALS, self::RETRY_AT);
    }

    /** Milliseconds until a refused purge may be tried again; 0 when it may run now. */
    public function holdMs(): int
    {
        return max(0, Cast::int(Redis::get(self::RETRY_AT)) - $this->now());
    }

    /**
     * Members waiting too long, when the alarm is due (it then counts as raised); otherwise none.
     *
     * @return list<string>
     */
    public function overdue(int $limit): array
    {
        return Cast::strings((array) $this->script(self::OVERDUE_MEMBERS, [self::SINCE, self::ALARMED], [$this->now(), self::OVERDUE * 1000, self::ALARM_EVERY * 1000, $limit]));
    }

    /**
     * @param  list<string>  $members
     * @return array{sites: array<string, int>, hosts: array<string, string>} member => website id, member => host name
     */
    public static function split(array $members): array
    {
        $split = ['sites' => [], 'hosts' => []];
        foreach ($members as $member) {
            $value = substr($member, 2);
            if (str_starts_with($member, 's:')) {
                $split['sites'][$member] = (int) $value;
            } else {
                $split['hosts'][$member] = $value;
            }
        }

        return $split;
    }

    /**
     * @param  array<string, string>  $taken
     * @return list<string>
     */
    private function pairs(array $taken): array
    {
        $pairs = [];
        foreach ($taken as $member => $version) {
            array_push($pairs, $member, $version);
        }

        return $pairs;
    }

    /**
     * @param  list<string>  $keys
     * @param  list<int|string>  $arguments
     */
    private function script(string $script, array $keys, array $arguments): mixed
    {
        $result = Redis::eval($script, count($keys), ...$keys, ...$arguments);
        // phpredis answers false for a script Valkey refused (out of memory, a key of the wrong kind)
        if ($result === false) {
            throw new \RuntimeException('Valkey refused a script of the edge purge line.');
        }

        return $result;
    }

    private function now(): int
    {
        return (int) now()->getTimestampMs();
    }
}
