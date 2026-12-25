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
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use Closure;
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
 *    so many requests a minute to one old website, whoever asks, and so many seconds a minute for one website
 *    here, so that a slow old website of one customer leaves room for the others. The lock lives longer than a
 *    reading can take with a slow name lookup, and is freed by the call that holds it alone. When the store of
 *    the lock cannot be reached the call fails: nothing is read without the lock.
 *
 * Holds no state.
 */
final readonly class OldWebsites
{
    /**
     * Requests a minute to one old website, over all the websites here. One that is led on to another address of
     * the same host is counted once, and may be led on SafeHttp::MAX_REDIRECTS times at most.
     */
    public const int PER_OLD_HOST = 60;

    /** Seconds a minute one website here may be reading. One that has used them comes again when its minute ends. */
    public const int SECONDS_PER_WEBSITE = 30;

    /** Requests of one call, and the seconds after which it sends no further one. */
    public const int REQUESTS = 4;

    public const int SECONDS = 20;

    public const string LOCK = 'mcp-old-website-reading';

    private const int LOCK_SECONDS = 60;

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

    /** What an old website is counted by: with and without «www.» are one. */
    public static function limitKey(SourceHost $host): string
    {
        return 'mcp-old-host:'.SourceAddress::host($host->name);
    }

    /**
     * @template TReturn
     *
     * @param  int  $site  the website of the connection, whose seconds are used
     * @param  Closure(WpRest): TReturn  $read
     * @return TReturn
     *
     * @throws ToolRefused
     */
    public function read(int $site, SourceHost $host, CallNotes $notes, Closure $read): mixed
    {
        $used = 'mcp-old-seconds:'.$site;
        if (RateLimiter::tooManyAttempts($used, self::SECONDS_PER_WEBSITE)) {
            throw new ToolRefused(ToolProblem::Busy, ['seconds' => max(1, RateLimiter::availableIn($used))]);
        }
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new ToolRefused(ToolProblem::Busy, ['seconds' => self::COME_AGAIN]);
        }
        try {
            $key = self::limitKey($host);
            if (RateLimiter::attempts($key) > self::PER_OLD_HOST - self::REQUESTS) {
                throw new ToolRefused(ToolProblem::Busy, ['seconds' => max(1, RateLimiter::availableIn($key))]);
            }
            $started = hrtime(true);
            $old = app()->makeWith(WpRest::class, ['host' => $host, 'requests' => self::REQUESTS, 'seconds' => (float) self::SECONDS]);
            try {
                return $read($old);
            } catch (WpReadRefused $refused) {
                throw ToolRefused::reading($refused);
            } finally {
                $notes->requests = $old->made();
                RateLimiter::increment($used, amount: (int) ceil((hrtime(true) - $started) / 1e9));
                if ($notes->requests > 0) {
                    RateLimiter::increment($key, amount: $notes->requests);
                }
            }
        } finally {
            $lock->release();
        }
    }
}
