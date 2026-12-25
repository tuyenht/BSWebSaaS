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
 * One name the edge refuses must not hold the others. The members of a refused call are marked and go
 * apart from then on, after the members never refused: ten to a call, then each alone, then each
 * after a wait of its own that grows to an hour. A purge that goes through takes the mark away; a new
 * write does not, and does not shorten the wait either, so a website that is always refused costs no
 * more calls when it is edited all day. A name still refused a day after its last write leaves the line:
 * the edge keeps no page longer than a day, so none from before that write is left.
 *
 * When every call is refused, the fault is not in the names (it may be the zone id). After
 * REFUSED_IN_A_ROW calls with none accepted and no long pause between them, nothing more is marked: the
 * whole line waits between calls, and each call tries one member, the next one each time, so that one good
 * name is enough to find out that calls go through again. The first accepted call takes all marks away.
 *
 * Keys: the members with their versions; all of them by the time they began to wait (the order they
 * are taken in, so a website written without pause cannot push itself back for ever, and what the
 * alarm reads); the members that go apart by the time they may go; how often each was refused; how
 * far the purge of a website with many hosts has come; when a call that can wait last went before the
 * others; the last version given; the mark saying a job was asked for; the calls in a row the edge
 * could not take and when the next may run; the calls in a row it refused; the versions whose home
 * pages were already purged by address; when the alarm last went; which run holds the line.
 */
final class EdgePurgeLine
{
    private const string LINE = 'edge_purge:line';

    private const string SINCE = 'edge_purge:since';

    private const string VERSION = 'edge_purge:version';

    private const string KICK = 'edge_purge:kick';

    private const string APART = 'edge_purge:apart';

    private const string REFUSED = 'edge_purge:refused';

    private const string SENT = 'edge_purge:sent';

    private const string TURN = 'edge_purge:turn';

    private const string FAILURES = 'edge_purge:failures';

    private const string RETRY_AT = 'edge_purge:retry_at';

    private const string REFUSALS = 'edge_purge:refusals';

    private const string HOMES = 'edge_purge:homes';

    private const string ALARMED = 'edge_purge:alarmed';

    private const string LEASE = 'edge_purge:lease';

    /** Every key of the line. */
    public const array KEYS = [
        self::LINE, self::SINCE, self::VERSION, self::KICK, self::APART, self::REFUSED, self::SENT, self::TURN,
        self::FAILURES, self::RETRY_AT, self::REFUSALS, self::HOMES, self::ALARMED, self::LEASE,
    ];

    /** The most host names one purge call takes, and so the most members taken for one. */
    public const int PER_CALL = 100;

    /** How many members refused once share a call. */
    private const int PER_APART_CALL = 10;

    /** Seconds before a member refused alone goes again: the first wait, which doubles, and the longest. */
    private const int ALONE_FIRST = 300;

    private const int ALONE_MOST = 3600;

    /** How often refused a member is, at the least, once it was refused alone. */
    private const int ALONE = 3;

    /** The longest the edge keeps a page (its lifetime ends by the site's next midnight): a purge asked for longer ago has nothing left to purge. */
    private const int PAGES_KEPT = 86400;

    /**
     * This many refused calls in a row mean that the edge refuses every call. An accepted call ends the row,
     * and so does this many seconds without another refusal: more than the longest wait of the whole line, so
     * the count stays while every call is refused, and less than one refused name waits (twenty minutes and
     * more, after three calls alone), so a name that is always refused never makes up a row by itself.
     */
    private const int REFUSED_IN_A_ROW = 25;

    private const int ROW_ENDS_AFTER = 900;

    /** What can wait and has waited for OVERDUE (members that go apart, a sweep) goes before the others, one call per this many seconds for all of it. */
    private const int TURN_EVERY = 60;

    /** Longer than a run can take: two calls of ten seconds, and a queue worker stops a job at sixty. */
    private const int LEASE_MS = 60_000;

    /**
     * How long one request for a job spares later writes from asking again. A job that starts takes
     * the mark away, so this only matters when the job asked for was lost: a write after this long asks anew.
     */
    private const int KICK_MS = 10_000;

    /** Seconds added to the wait after each call in a row the edge could not take, and the longest wait. */
    private const int RETRY_STEP = 60;

    private const int RETRY_MOST = 300;

    /** A member waiting longer than this raises the alarm, at most once per ALARM_EVERY seconds. */
    private const int OVERDUE = 600;

    private const int ALARM_EVERY = 1800;

    /** KEYS: line, since, version, kick, apart, refused. ARGV: now (ms), kick mark's life (ms), 1 when the edge just refused them (the caller sees to the job), members. Returns 1 when the caller must queue a job. */
    private const string ADD = <<<'LUA'
        local now = tonumber(ARGV[1])
        local version = tonumber(redis.call('GET', KEYS[3])) or 0
        for i = 4, #ARGV do
            version = math.max(now, version + 1)
            redis.call('ZADD', KEYS[1], version, ARGV[i])
            redis.call('ZADD', KEYS[2], 'NX', now, ARGV[i])
            if ARGV[3] == '1' and redis.call('HSETNX', KEYS[6], ARGV[i], 1) == 1 then
                redis.call('ZADD', KEYS[5], 'NX', now, ARGV[i])
            end
        end
        redis.call('SET', KEYS[3], string.format('%.0f', version))
        if ARGV[3] ~= '1' and redis.call('SET', KEYS[4], '1', 'NX', 'PX', ARGV[2]) then
            return 1
        end
        return 0
        LUA;

    /**
     * KEYS: line, since, version, apart, refused, sent, turn, refusals. ARGV: now (ms), how many, how
     * many that go apart, ready too long after (ms), one such turn per (ms), longest wait of a member
     * (ms), refusals in a row that mean every call is refused.
     * Returns whose turn it is (fresh, apart, late, probe), then member, version, names already sent, member…
     */
    private const string TAKE = <<<'LUA'
        local now = tonumber(ARGV[1])
        local limit = tonumber(ARGV[2])
        local answer = {}

        -- a member found in one set only gets a new version and stands in both: it is purged once more at worst
        local function restore(member)
            local version = math.max(now, (tonumber(redis.call('GET', KEYS[3])) or 0) + 1)
            redis.call('SET', KEYS[3], string.format('%.0f', version))
            redis.call('ZADD', KEYS[1], 'NX', version, member)
            redis.call('ZADD', KEYS[2], 'NX', now, member)
        end
        if redis.call('ZCARD', KEYS[1]) ~= redis.call('ZCARD', KEYS[2]) then
            for from = 1, 2 do
                for _, member in ipairs(redis.call('ZRANGE', KEYS[from], 0, -1)) do
                    if not redis.call('ZSCORE', KEYS[3 - from], member) then
                        restore(member)
                    end
                end
            end
        end

        local function give(member)
            if not redis.call('ZSCORE', KEYS[1], member) then
                restore(member)
            end
            local version = string.format('%.0f', tonumber(redis.call('ZSCORE', KEYS[1], member)))
            -- a purge begun in an earlier call goes on, unless the member was written since: then it starts again
            local began, sent = string.match(redis.call('HGET', KEYS[6], member) or '', '^(%d+):(%d+)$')
            if began ~= version then
                redis.call('HDEL', KEYS[6], member)
                sent = '0'
            end
            answer[#answer + 1] = member
            answer[#answer + 1] = version
            answer[#answer + 1] = sent
        end

        -- every call is refused: one member a call, the next one each time
        local refusals = tonumber(redis.call('GET', KEYS[8])) or 0
        local all = redis.call('ZCARD', KEYS[2])
        if refusals >= tonumber(ARGV[7]) and all > 0 then
            answer[1] = 'probe'
            give(redis.call('ZRANGE', KEYS[2], refusals % all, refusals % all)[1])
            return answer
        end

        -- a time further off than the longest wait was written by a clock that ran ahead
        for _, member in ipairs(redis.call('ZRANGEBYSCORE', KEYS[4], '(' .. string.format('%.0f', now + tonumber(ARGV[6])), '+inf')) do
            redis.call('ZADD', KEYS[4], now, member)
        end
        local first = redis.call('ZRANGEBYSCORE', KEYS[4], '-inf', now, 'WITHSCORES', 'LIMIT', 0, 1)
        local turn = tonumber(redis.call('GET', KEYS[7]))
        local late = first[1] and now - tonumber(first[2]) >= tonumber(ARGV[4])
            and not (turn and turn <= now and now - turn < tonumber(ARGV[5]))

        if not late then
            answer[1] = 'fresh'
            local from = 0
            repeat
                local page = redis.call('ZRANGE', KEYS[2], from, from + 199)
                for _, member in ipairs(page) do
                    if #answer < 1 + 3 * limit and not redis.call('ZSCORE', KEYS[4], member) then
                        give(member)
                    end
                end
                from = from + 200
            until #page < 200 or #answer >= 1 + 3 * limit
            if #answer > 1 or not first[1] then
                return answer
            end
        end

        answer[1] = late and 'late' or 'apart'
        if redis.call('HGET', KEYS[5], first[1]) ~= '1' then
            give(first[1])
            return answer
        end
        for _, member in ipairs(redis.call('ZRANGEBYSCORE', KEYS[4], '-inf', now, 'LIMIT', 0, 1000)) do
            if #answer < 1 + 3 * tonumber(ARGV[3]) and redis.call('HGET', KEYS[5], member) == '1' then
                give(member)
            end
        end
        return answer
        LUA;

    /** KEYS: line, since, apart, refused, sent, homes. ARGV: member, version, member, version… */
    private const string DONE = <<<'LUA'
        for i = 1, #ARGV, 2 do
            local version = redis.call('ZSCORE', KEYS[1], ARGV[i])
            if version then
                redis.call('ZREM', KEYS[3], ARGV[i])
                redis.call('HDEL', KEYS[4], ARGV[i])
                redis.call('HDEL', KEYS[5], ARGV[i])
                if tonumber(version) == tonumber(ARGV[i + 1]) then
                    redis.call('ZREM', KEYS[1], ARGV[i])
                    redis.call('ZREM', KEYS[2], ARGV[i])
                    redis.call('HDEL', KEYS[6], ARGV[i])
                else
                    -- written again since it was taken: it waits from that write
                    redis.call('ZADD', KEYS[2], version, ARGV[i])
                end
            end
        end
        return 0
        LUA;

    /** KEYS: line, apart, sent. ARGV: now (ms), member, version, names sent, ready too long after (ms). */
    private const string PART_SENT = <<<'LUA'
        if redis.call('ZSCORE', KEYS[1], ARGV[2]) then
            redis.call('HSET', KEYS[3], ARGV[2], ARGV[3] .. ':' .. ARGV[4])
            redis.call('ZADD', KEYS[2], 'NX', ARGV[1], ARGV[2])
            -- after a turn it goes behind all that have been ready too long, and still counts as one of them
            redis.call('ZADD', KEYS[2], 'XX', 'GT', tonumber(ARGV[1]) - tonumber(ARGV[5]), ARGV[2])
        end
        return 0
        LUA;

    /**
     * KEYS: line, since, apart, refused, sent, homes, failures, retry_at, refusals. ARGV: now (ms), first
     * wait (ms), longest wait (ms), how often refused one alone is at the least, refusals in a row that
     * mean every call is refused, how long without another ends the row (ms), how long ago the last write of
     * a member that leaves was (ms; 0 when none may leave), members of the call. Returns 1 when every call
     * is refused, else 0, then the members that left.
     */
    private const string REFUSE = <<<'LUA'
        local now = tonumber(ARGV[1])
        local alone = #ARGV == 8
        local kept = tonumber(ARGV[7])
        local every = redis.call('INCR', KEYS[9]) >= tonumber(ARGV[5])
        redis.call('PEXPIRE', KEYS[9], ARGV[6])
        local answer = { every and 1 or 0 }
        if not every then
            redis.call('DEL', KEYS[7], KEYS[8]) -- the edge can be reached
        end
        for i = 8, #ARGV do
            local version = tonumber(redis.call('ZSCORE', KEYS[1], ARGV[i]))
            if version and kept > 0 and now - version >= kept then
                for key = 1, 3 do
                    redis.call('ZREM', KEYS[key], ARGV[i])
                end
                for key = 4, 6 do
                    redis.call('HDEL', KEYS[key], ARGV[i])
                end
                answer[#answer + 1] = ARGV[i]
            elseif version and not every then
                local times = redis.call('HINCRBY', KEYS[4], ARGV[i], 1)
                if alone then
                    local least = tonumber(ARGV[4])
                    if times < least then
                        times = least
                        redis.call('HSET', KEYS[4], ARGV[i], times)
                    end
                    local wait = math.min(tonumber(ARGV[2]) * 2 ^ math.min(times - least, 20), tonumber(ARGV[3]))
                    redis.call('ZADD', KEYS[3], now + wait, ARGV[i])
                    redis.call('HDEL', KEYS[5], ARGV[i]) -- a website in several calls starts again from its first name
                else
                    -- ready at once, in fewer names; it keeps the time it has been ready since
                    redis.call('ZADD', KEYS[3], 'NX', now, ARGV[i])
                end
            end
        end
        return answer
        LUA;

    /** KEYS: failures, retry_at, refusals, apart, refused. ARGV: refusals in a row that mean every call is refused. */
    private const string ACCEPT = <<<'LUA'
        if (tonumber(redis.call('GET', KEYS[3])) or 0) >= tonumber(ARGV[1]) then
            redis.call('DEL', KEYS[4], KEYS[5]) -- what was refused then says nothing about the names
        end
        redis.call('DEL', KEYS[1], KEYS[2], KEYS[3])
        return 0
        LUA;

    /** KEYS: turn. ARGV: now (ms), one turn per (ms). Returns 1 when the turn is the caller's. */
    private const string TAKE_TURN = <<<'LUA'
        local now = tonumber(ARGV[1])
        local turn = tonumber(redis.call('GET', KEYS[1]))
        if turn and turn <= now and now - turn < tonumber(ARGV[2]) then
            return 0
        end
        redis.call('SET', KEYS[1], ARGV[1], 'PX', ARGV[2])
        return 1
        LUA;

    /** KEYS: failures, retry_at, homes. ARGV: now (ms), step (ms), longest (ms), member, version… Returns the wait (ms), then the members whose homes are still to purge. */
    private const string POSTPONE = <<<'LUA'
        local failures = redis.call('INCR', KEYS[1])
        local wait = math.min(failures * tonumber(ARGV[2]), tonumber(ARGV[3]))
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

    /** KEYS: lease. ARGV: owner. */
    private const string RELEASE = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then
            redis.call('DEL', KEYS[1])
        end
        return 0
        LUA;

    /** KEYS: since, alarmed. ARGV: now (ms), overdue after (ms), once per (ms), how many. Returns the overdue members, or none while the alarm is not due. */
    private const string OVERDUE_MEMBERS = <<<'LUA'
        local now = tonumber(ARGV[1])
        local last = tonumber(redis.call('GET', KEYS[2]))
        if last and now - last < tonumber(ARGV[3]) then
            return {}
        end
        return redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', now - tonumber(ARGV[2]), 'LIMIT', 0, tonumber(ARGV[4]))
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
        return $this->put(['s:'.$siteId, ...$this->hostMembers($alsoHosts)], false);
    }

    /**
     * Put these hosts in the line, each by itself. $refused: the edge refused a call that named them all, so
     * they go apart, and the line finds the ones it refuses and purges the others. One that stands there
     * already counts as written now, its mark and wait unchanged. The caller sees to the job.
     *
     * @param  list<string>  $hosts
     */
    public function addHosts(array $hosts, bool $refused): void
    {
        $this->put($this->hostMembers($hosts), $refused);
    }

    /**
     * Hold the line for one run. Null while another run holds it.
     *
     * @return string|null the owner to give back with release()
     */
    public function lease(): ?string
    {
        $owner = bin2hex(random_bytes(8));

        return Redis::set(self::LEASE, $owner, 'PX', self::LEASE_MS, 'NX') ? $owner : null;
    }

    public function release(string $owner): void
    {
        $this->script(self::RELEASE, [self::LEASE], [$owner]);
    }

    /** A job has started: the next write asks for one again. */
    public function started(): void
    {
        Redis::del(self::KICK);
    }

    /**
     * The members of the next call, in the order they have waited. Removes nothing. Members never
     * refused go first (`fresh`). Those that go apart follow when there are no others (`apart`), or,
     * once they have been ready for ten minutes, before them (`late`, at most one call a minute). While
     * every call is refused it is one member, another each time (`probe`).
     *
     * @return array{turn: string, members: array<string, string>, sent: array<string, int>} member => version, member => how many of its names went in earlier calls
     */
    public function take(): array
    {
        $flat = Cast::strings((array) $this->script(
            self::TAKE,
            [self::LINE, self::SINCE, self::VERSION, self::APART, self::REFUSED, self::SENT, self::TURN, self::REFUSALS],
            [$this->now(), self::PER_CALL, self::PER_APART_CALL, self::OVERDUE * 1000, self::TURN_EVERY * 1000, self::ALONE_MOST * 1000, self::REFUSED_IN_A_ROW],
        ));
        $taken = ['turn' => $flat[0] ?? 'fresh', 'members' => [], 'sent' => []];
        for ($i = 1; $i + 2 < count($flat); $i += 3) {
            $taken['members'][$flat[$i]] = $flat[$i + 1];
            $taken['sent'][$flat[$i]] = (int) $flat[$i + 2];
        }

        return $taken;
    }

    /**
     * Ask for the one turn a minute in which something that can wait, and has waited too long, goes before
     * the others: shared by the members that go apart (`late`) and the sweeps.
     */
    public function takeTurn(): bool
    {
        return Cast::int($this->script(self::TAKE_TURN, [self::TURN], [$this->now(), self::TURN_EVERY * 1000])) === 1;
    }

    /** No call was made in the turn taken. */
    public function giveTurnBack(): void
    {
        Redis::del(self::TURN);
    }

    /**
     * These members are purged: remove those nothing has written since they were taken. The others wait
     * again like any new write.
     *
     * @param  array<string, string>  $taken  member => version, as take() gave them
     */
    public function done(array $taken): void
    {
        if ($taken !== []) {
            $this->script(self::DONE, [self::LINE, self::SINCE, self::APART, self::REFUSED, self::SENT, self::HOMES], $this->pairs($taken));
        }
    }

    /** The first $sent names of a website with more than a call takes have gone: the rest go apart, a call at a time. */
    public function partSent(string $member, string $version, int $sent): void
    {
        $this->script(self::PART_SENT, [self::LINE, self::APART, self::SENT], [$this->now(), $member, $version, $sent, self::OVERDUE * 1000]);
    }

    public function waiting(): bool
    {
        return Cast::int(Redis::exists(self::LINE, self::SINCE)) > 0; // an empty set is no key
    }

    /**
     * The edge refused a call, of the line or of a sweep (which has no members here). The members go apart
     * from now on, in smaller calls; one refused alone waits before it goes again, twice as long each time.
     * When the call named one host only, and its member was last written a day ago, the member leaves the line.
     *
     * After too many such calls in a row nothing is marked (`every`): the call counts as one the edge could not take now.
     *
     * @param  list<string>  $members  every member of the call
     * @param  int  $names  how many hosts it named
     * @return array{every: bool, left: list<string>}
     */
    public function refused(array $members, int $names): array
    {
        $answer = (array) $this->script(
            self::REFUSE,
            [self::LINE, self::SINCE, self::APART, self::REFUSED, self::SENT, self::HOMES, self::FAILURES, self::RETRY_AT, self::REFUSALS],
            [$this->now(), self::ALONE_FIRST * 1000, self::ALONE_MOST * 1000, self::ALONE, self::REFUSED_IN_A_ROW, self::ROW_ENDS_AFTER * 1000, $names === 1 ? self::PAGES_KEPT * 1000 : 0, ...$members],
        );

        return ['every' => Cast::int($answer[0] ?? 0) === 1, 'left' => Cast::strings(array_slice($answer, 1))];
    }

    /**
     * The members among these whose call the edge refused.
     *
     * @param  list<string>  $members
     * @return list<string>
     */
    public function refusedAmong(array $members): array
    {
        $times = $this->timesRefused($members);

        return array_values(array_filter($members, static fn (string $member): bool => $times[$member] > 0));
    }

    /**
     * The hosts among these that wait in the line by themselves and were refused alone.
     *
     * @param  list<string>  $hosts
     * @return list<string>
     */
    public function refusedAlone(array $hosts): array
    {
        $members = $this->hostMembers($hosts);
        $times = $this->timesRefused($members);

        return array_values(array_filter($hosts, static fn (int $i): bool => $times[$members[$i]] >= self::ALONE, ARRAY_FILTER_USE_KEY));
    }

    /**
     * The edge could not take the call of these members now: the whole line waits, a step longer with
     * each such call in a row.
     *
     * @param  array<string, string>  $taken
     * @return array{wait: int, homes: list<string>} the wait before the next try (ms), and the members whose home pages are not yet purged
     */
    public function postponed(array $taken): array
    {
        $answer = (array) $this->script(self::POSTPONE, [self::FAILURES, self::RETRY_AT, self::HOMES], [$this->now(), self::RETRY_STEP * 1000, self::RETRY_MOST * 1000, ...$this->pairs($taken)]);

        return ['wait' => Cast::int($answer[0] ?? 0), 'homes' => Cast::strings(array_slice($answer, 1))];
    }

    /**
     * The edge accepted a call, of the line or of a sweep: the next wait and the refusals in a row start
     * again. When it had refused every call before, no member is marked any more, so all go in full calls again.
     */
    public function accepted(): void
    {
        $this->script(self::ACCEPT, [self::FAILURES, self::RETRY_AT, self::REFUSALS, self::APART, self::REFUSED], [self::REFUSED_IN_A_ROW]);
    }

    /** Milliseconds until the edge may be called again; 0 when it may be now. A time further off than the longest wait was written by a clock that ran ahead: it holds nothing. */
    public function holdMs(): int
    {
        $hold = Cast::int(Redis::get(self::RETRY_AT)) - $this->now();

        return $hold > self::RETRY_MOST * 1000 ? 0 : max(0, $hold);
    }

    /**
     * Members waiting too long, longest first, when the alarm is due; otherwise none. alarmed() says it was raised.
     *
     * @return list<string>
     */
    public function overdue(int $limit): array
    {
        return Cast::strings((array) $this->script(self::OVERDUE_MEMBERS, [self::SINCE, self::ALARMED], [$this->now(), self::OVERDUE * 1000, self::ALARM_EVERY * 1000, $limit]));
    }

    public function alarmed(): void
    {
        Redis::set(self::ALARMED, $this->now(), 'PX', self::ALARM_EVERY * 1000);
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

    /** @param list<string> $members */
    private function put(array $members, bool $refused): bool
    {
        return Cast::int($this->script(
            self::ADD,
            [self::LINE, self::SINCE, self::VERSION, self::KICK, self::APART, self::REFUSED],
            [$this->now(), self::KICK_MS, $refused ? 1 : 0, ...$members],
        )) === 1;
    }

    /**
     * @param  list<string>  $hosts
     * @return list<string>
     */
    private function hostMembers(array $hosts): array
    {
        return array_map(static fn (string $host): string => 'h:'.strtolower(rtrim($host, '.')), $hosts);
    }

    /**
     * @param  list<string>  $members
     * @return array<string, int> member => how often the edge refused its calls
     */
    private function timesRefused(array $members): array
    {
        $members = array_values(array_unique($members));

        return $members === [] ? [] : array_combine($members, array_map(Cast::int(...), array_values((array) Redis::hmget(self::REFUSED, $members))));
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
