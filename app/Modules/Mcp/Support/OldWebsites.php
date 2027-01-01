<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Import\Exceptions\WpReadRefused;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpRest;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The way to an old website for the tools: which one may be read, and how often.
 *
 *  - host(): only a bare public name that no website runs at here: a verified name of this website or of any
 *    other is refused, for reading ourselves would make one worker wait for another. A name that only waits to
 *    be verified may be read, whoever entered it: nobody has shown that it is theirs, and it usually still
 *    leads to the old website.
 *  - read(): one reading at a time on the whole platform, for a reading may hold a worker for its full time,
 *    and so many requests a minute to one old website, whoever asks. The lock lives longer than a reading can
 *    take with a slow name lookup, and is freed by the call that holds it alone. When the store of the lock
 *    cannot be reached the call fails: nothing is read without the lock. A reading also takes one of the places
 *    all long waits inside web requests share (WaitingPlaces), last.
 *  - After a reading its website here rests as long as the reading took, so it holds the one place half of the
 *    time at most, however its calls fall. A rest of up to SLACK seconds is let pass and added to the next one,
 *    so a quick old website is not slowed. Two websites with slow old ones can still share the place between them.
 *
 * Holds no state.
 */
final readonly class OldWebsites
{
    /**
     * Requests a minute to one old website, over all the websites here. One that is led on to another address of
     * the same host is counted once, and may be led on SafeHttp::MAX_REDIRECTS times at most. A picture tried there
     * (ImportImages) is counted once too, though it may be asked for at up to three addresses, and only when its
     * call ends: a call begun just below the limit passes it by its pictures.
     */
    public const int PER_OLD_HOST = 60;

    /** Seconds of rest a website here may still have before it when it reads again. */
    public const int SLACK = 10;

    /**
     * Requests of one call, and the seconds after which it sends no further one. Five: an old website without https
     * and without permalinks is found with the third, which reads the items; then their covers, then the addresses
     * of their parents. How many there are changes nothing about the time, for SECONDS holds for all of them.
     */
    public const int REQUESTS = 5;

    public const int SECONDS = 20;

    public const string LOCK = 'mcp-old-website-reading';

    /**
     * The worker's time limit during a reading. A call that passes its limit is killed and runs no `finally`: the
     * lock would stay taken and the worker be lost. So it is longer than a reading can take: SECONDS, and a
     * last request begun just before their end whose two name lookups (A, AAAA) the resolver holds for some 10
     * seconds each. And it is shorter than the lock lives, so that a call that is killed has never read beside
     * another one.
     */
    public const int TIME_LIMIT = 55;

    public const int LOCK_SECONDS = 60;

    /** Seconds until a call that found another one reading is to come again. */
    private const int COME_AGAIN = 10;

    public function __construct(private OpenWebsite $website, private SiteDirectory $sites, private CurrentSite $current) {}

    /**
     * The old website a person may read for the website of their connection.
     *
     * @throws ToolRefused
     */
    public function host(Connection $connection, string $raw): SourceHost
    {
        return $this->website->enter($connection, function () use ($connection, $raw): SourceHost {
            if (Gate::forUser($connection->person)->denies('viewAny', Entry::class)) {
                throw new ToolRefused(ToolProblem::Forbidden);
            }
            try {
                $host = SourceHost::of($raw, $this->sites->verifiedHostsOfCurrent($this->current));
            } catch (WpReadRefused $refused) {
                throw ToolRefused::reading($refused);
            }

            return $this->sites->isVerifiedHostOfAnySite($host->name) ? throw new ToolRefused(ToolProblem::SourceIsThisWebsite) : $host;
        });
    }

    /**
     * The old website as one that is only named, not read: a verified name of this website may be it too, for a
     * domain is often moved here before its old addresses are led on. Who may name it is the caller's to judge.
     *
     * @throws ToolRefused
     */
    public function named(Connection $connection, string $raw): string
    {
        return $this->website->enter($connection, function () use ($raw): string {
            try {
                $name = SourceHost::of($raw, [])->name;
            } catch (WpReadRefused $refused) {
                throw ToolRefused::reading($refused);
            }
            $own = array_map(SourceAddress::host(...), $this->sites->verifiedHostsOfCurrent($this->current));

            return in_array(SourceAddress::host($name), $own, true) || ! $this->sites->isVerifiedHostOfAnySite($name) ? $name : throw new ToolRefused(ToolProblem::SourceIsThisWebsite);
        });
    }

    /** What an old website is counted by: with and without «www.» are one. */
    public static function limitKey(SourceHost $host): string
    {
        return 'mcp-old-host:'.SourceAddress::host($host->name);
    }

    /** Pictures that were tried at the old website itself, for its minute; called while it is read. */
    public static function countPictures(SourceHost $host, int $tried): void
    {
        if ($tried > 0) {
            RateLimiter::increment(self::limitKey($host), amount: $tried);
        }
    }

    /**
     * The rest is read and written only while the lock is held, so no two calls write it at once. The longest a
     * call can hold the place is written before it reads, for one that is killed on the way; one that sent
     * nothing leaves the rest as it was.
     *
     * @template TReturn
     *
     * @param  int  $site  the website of the connection, which rests afterwards
     * @param  Closure(WpRest): TReturn  $read
     * @return TReturn
     *
     * @throws ToolRefused
     */
    public function read(int $site, SourceHost $host, CallNotes $notes, Closure $read): mixed
    {
        // set before the lock is taken, so that it ends first; an Octane worker sets its own once, when it starts
        $limit = (int) ini_get('max_execution_time');
        set_time_limit(self::TIME_LIMIT);
        try {
            $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
            if (! $lock->get()) {
                throw new ToolRefused(ToolProblem::Busy, ['seconds' => self::COME_AGAIN]);
            }
            $place = null;
            try {
                $began = self::now();
                $stored = Cache::get($rest = 'mcp-old-rest:'.$site);
                $stored = is_numeric($stored) ? (float) $stored : 0.0;
                if ($stored - $began > self::SLACK) {
                    throw new ToolRefused(ToolProblem::Busy, ['seconds' => (int) ceil($stored - $began)]);
                }
                $key = self::limitKey($host);
                if (RateLimiter::attempts($key) > self::PER_OLD_HOST - self::REQUESTS) {
                    throw new ToolRefused(ToolProblem::Busy, ['seconds' => max(1, RateLimiter::availableIn($key))]);
                }
                $place = WaitingPlaces::take($site, self::LOCK_SECONDS);
                if ($place === null) {
                    throw new ToolRefused(ToolProblem::Busy, ['seconds' => self::COME_AGAIN]);
                }
                $old = app()->makeWith(WpRest::class, ['host' => $host, 'requests' => self::REQUESTS, 'seconds' => (float) self::SECONDS]);
                $rested = max($began, $stored);
                self::rest($rest, $rested + 2 * self::LOCK_SECONDS);
                try {
                    return $read($old);
                } catch (WpReadRefused $refused) {
                    throw ToolRefused::reading($refused);
                } finally {
                    $notes->requests = $old->made();
                    if ($notes->requests > 0) {
                        RateLimiter::increment($key, amount: $notes->requests);
                    }
                    self::rest($rest, $notes->requests === 0 ? $stored : $rested + 2 * max(0.0, self::now() - $began));
                }
            } finally {
                if ($place !== null) {
                    WaitingPlaces::giveBack($place);
                }
                $lock->release();
            }
        } finally {
            set_time_limit($limit);
        }
    }

    /** Kept a little longer than until that moment; one that is long over is forgotten. */
    private static function rest(string $key, float $until): void
    {
        Cache::put($key, $until, (int) ceil($until - self::now()) + 5);
    }

    private static function now(): float
    {
        return Carbon::now()->getTimestampMs() / 1000;
    }
}
