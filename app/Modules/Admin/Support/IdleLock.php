<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * After how many minutes without use a website's admin locks its screen («Tự khóa màn hình quản trị khi
 * không dùng»): one of MINUTES for every member, 0 (off) until the website's owner chooses. Stored in site_settings
 * group `admin_access`, key `idle_lock`: {"minutes": 15}. Only these integers count; no row, or anything
 * else in it, is off.
 *
 * The server cannot see whether a person uses a page: the browser counts the time and starts the lock
 * (admin-screen-lock.js). What the server guarantees begins when the lock is taken (ScreenLock). A browser learns a
 * new choice with its next admin page: one left open elsewhere since before goes on with the old one.
 *
 * Every admin page asks for it, so the answer is kept in the shared cache per website, as
 * MemberAuthenticatorSwitch keeps its own (never in the worker). AdminAddressLimit reads the row with its
 * own and hands it over. A write drops the copy once committed (AdminServiceProvider); until then the request
 * that wrote it is answered by the database, and nothing uncommitted is kept. If the cache is down, or holds
 * something else, the database answers.
 */
final class IdleLock
{
    public const string GROUP = AdminAddressLimit::GROUP;

    public const string KEY = 'idle_lock';

    /** What a website may choose; 0 is off. */
    public const array MINUTES = [0, 15, 30, 60];

    /** Bump when the SHAPE of the cached value changes: the old value outlives the deploy. */
    private const string CACHE_KEY = 'admin-idle-lock:v1:';

    /** Longer than the address limit's copy, whose next read puts this one again. */
    private const int TTL = 90;

    /** @var array<int, true> the websites whose choice this request wrote and has not committed */
    private array $uncommitted = [];

    public function __construct(
        private readonly SettingsRepository $site,
        private readonly CurrentSite $current,
        private readonly SupportSession $support,
        private readonly Cache $cache,
    ) {}

    /** The current website's choice; 0 where there is no website. */
    public function minutes(): int
    {
        if (! $this->current->hasId()) {
            return 0;
        }
        $siteId = $this->current->id();

        try {
            $cached = isset($this->uncommitted[$siteId]) ? null : $this->cache->get(self::CACHE_KEY.$siteId);
            if (is_array($cached) && in_array($cached['minutes'] ?? null, self::MINUTES, true)) {
                return $cached['minutes'];
            }
        } catch (Throwable $e) {
            report($e);
        }

        return self::keep($this->cache, $siteId, $this->site->get(self::GROUP, self::KEY));
    }

    /**
     * What a page tells the browser (`data-idle-lock`): the minutes that hold for its reader, and when the server
     * said so, in milliseconds, so that of two open pages the newer one's word counts. 0 inside a support
     * session, and for a member with nothing to open the box with (ScreenLock::canOpen).
     */
    public function forPage(?User $reader): string
    {
        $minutes = ScreenLock::canOpen($reader) && ! $this->support->active() ? $this->minutes() : 0;

        return $minutes.':'.now()->getTimestampMs();
    }

    /**
     * Keeps the answer of the stored $value for a website and returns it. A value this request wrote and has not
     * committed is returned and not kept.
     *
     * @param  array<mixed>|null  $value
     */
    public static function keep(Cache $cache, int $siteId, ?array $value): int
    {
        $minutes = self::minutesIn($value);
        if (isset(app(self::class)->uncommitted[$siteId])) {
            return $minutes;
        }
        try {
            // in an array: the store hands a bare number back as a string
            $cache->put(self::CACHE_KEY.$siteId, ['minutes' => $minutes], self::TTL);
        } catch (Throwable $e) {
            report($e);
        }

        return $minutes;
    }

    /**
     * Sets the current website's choice; one equal to the saved one writes and records nothing.
     * Answers whether it changed.
     *
     * @throws AuthorizationException inside a support session, or for anyone but the owner
     * @throws InvalidArgumentException for anything but one of MINUTES
     */
    public function set(User $actor, int $minutes): bool
    {
        $this->support->forbid();
        if (! SiteOwner::is($actor)) {
            throw new AuthorizationException;
        }
        if (! in_array($minutes, self::MINUTES, true)) {
            throw new InvalidArgumentException('Not a time the screen may lock after.');
        }

        $was = 0;
        // only the admin reads it: no page a visitor sees changes, so nothing is purged at the edge
        $written = app(EdgeCachePause::class)->during(function () use ($minutes, &$was): ?array {
            return $this->site->change(self::GROUP, self::KEY, static function (?array $value) use ($minutes, &$was): ?array {
                $was = self::minutesIn($value);

                return $was === $minutes ? null : ['minutes' => $minutes];
            });
        });
        if ($written === null) {
            return false;
        }

        Audit::record('settings.idle_lock.changed', [
            'actor_id' => $actor->getAuthIdentifier(),
            'actor_label' => $actor->email,
            'meta' => ['minutes' => $minutes, 'was' => $was],
        ]);

        return true;
    }

    /** Drop the kept answer of the website $setting belongs to, when it is this choice, once the write is committed. */
    public static function written(SiteSetting $setting): void
    {
        if ($setting->group_name !== self::GROUP || $setting->key !== self::KEY) {
            return;
        }

        $siteId = $setting->site_id;
        $lock = app(self::class);
        $lock->uncommitted[$siteId] = true;
        DB::afterCommit(static function () use ($lock, $siteId): void {
            unset($lock->uncommitted[$siteId]);
            try {
                $lock->cache->forget(self::CACHE_KEY.$siteId);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** @param  array<mixed>|null  $value */
    public static function minutesIn(?array $value): int
    {
        $minutes = $value['minutes'] ?? null;

        return in_array($minutes, self::MINUTES, true) ? $minutes : 0;
    }
}
