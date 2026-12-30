<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Errors\OwnAuthenticatorNeeded;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Models\SiteSetting;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Whether a website asks its members to have the authenticator app on before they work in its admin
 * (RequireWebsiteAuthenticator): one switch per website, off until its owner turns it on. Stored in
 * site_settings group `admin_access`, key `require_authenticator`: {"enabled": true, "since": "2026-12-30T16:00:00Z"} or
 * {"enabled": false}. Only a stored `true` is on; no row, or anything else in it, is off. `since` is when it was
 * turned on: a session signed in before that is not asked (asks()). Without a readable one every session is.
 *
 * Asked on every admin request of a member without the app, so the answer is kept in the shared cache
 * per website, as AdminAddressLimit keeps its own (never in the worker). A write drops that copy once
 * committed (AdminServiceProvider); the short TTL is the backstop for a read that raced the write. If
 * the cache is down, or holds something else, the database answers; so it does for the rest of a request
 * that wrote the switch, until that write is committed, and nothing uncommitted is kept.
 */
final class MemberAuthenticatorSwitch
{
    public const string GROUP = AdminAddressLimit::GROUP;

    public const string KEY = 'require_authenticator';

    /** How `since` is written: UTC, to the second. */
    private const string TIME = 'Y-m-d\TH:i:s\Z';

    /** Bump when the SHAPE of the cached value changes: the old value outlives the deploy. */
    private const string CACHE_KEY = 'admin-require-app:v1:';

    private const int TTL = 60;

    /** @var array<int, true> the websites whose switch this request wrote and has not committed */
    private array $uncommitted = [];

    public function __construct(
        private readonly SettingsRepository $site,
        private readonly CurrentSite $current,
        private readonly SupportSession $support,
        private readonly Cache $cache,
    ) {}

    /** The current website's switch; off where there is no website. */
    public function on(): bool
    {
        return $this->state()['on'];
    }

    /**
     * Whether a session signed in at $signedInAt (a timestamp; null when it does not say) is asked for the
     * app. One from before the switch was turned on is left alone until it ends, so nothing being written
     * in it is lost; the same second counts as after. With no readable time on either side it is asked.
     */
    public function asks(?int $signedInAt): bool
    {
        ['on' => $on, 'since' => $since] = $this->state();

        return $on && ($signedInAt === null || $since === null || $signedInAt >= $since);
    }

    /** @return array{on: bool, since: int|null} */
    private function state(): array
    {
        if (! $this->current->hasId()) {
            return ['on' => false, 'since' => null];
        }

        try {
            $cached = isset($this->uncommitted[$this->current->id()]) ? null : $this->cache->get(self::CACHE_KEY.$this->current->id());
            if (is_array($cached) && is_bool($cached['on'] ?? null) && array_key_exists('since', $cached)) {
                return ['on' => $cached['on'], 'since' => is_int($cached['since']) ? $cached['since'] : null];
            }
        } catch (Throwable $e) {
            report($e);
        }

        return self::keep($this->cache, $this->current->id(), $this->site->get(self::GROUP, self::KEY));
    }

    /**
     * Keeps the answer of the stored $value for a website and returns it. AdminAddressLimit, which reads the
     * same settings group first on every admin request, hands its row over here, so the two cost one query.
     * A value this request wrote and has not committed is returned and not kept.
     *
     * @param  array<mixed>|null  $value
     * @return array{on: bool, since: int|null}
     */
    public static function keep(Cache $cache, int $siteId, ?array $value): array
    {
        $state = self::read($value);
        if (isset(app(self::class)->uncommitted[$siteId])) {
            return $state;
        }
        try {
            $cache->put(self::CACHE_KEY.$siteId, $state, self::TTL);
        } catch (Throwable $e) {
            report($e);
        }

        return $state;
    }

    /**
     * Turns the current website's switch; a value equal to the saved one writes and records nothing.
     * Answers whether it changed.
     *
     * @throws AuthorizationException inside a support session, or for anyone but the owner
     * @throws OwnAuthenticatorNeeded when it is turned on by someone whose own app is off
     */
    public function set(User $actor, bool $enabled): bool
    {
        $this->support->forbid();
        if (! SiteOwner::is($actor)) {
            throw new AuthorizationException;
        }
        if ($enabled && ! $actor->hasAuthenticatorApp()) {
            throw new OwnAuthenticatorNeeded;
        }

        // only the admin reads it: no page a visitor sees changes, so nothing is purged at the edge
        $written = app(EdgeCachePause::class)->during(fn (): ?array => $this->site->change(
            self::GROUP,
            self::KEY,
            static fn (?array $value): ?array => match (true) {
                self::enabledIn($value) === $enabled => null,
                $enabled => ['enabled' => true, 'since' => now()->utc()->format(self::TIME)],
                default => ['enabled' => false],
            },
        ));
        if ($written === null) {
            return false;
        }

        Audit::record('settings.require_authenticator.changed', [
            'actor_id' => $actor->getAuthIdentifier(),
            'actor_label' => $actor->email,
            'meta' => ['enabled' => $enabled, 'was' => ! $enabled],
        ]);

        return true;
    }

    /** Drop the kept answer of the website $setting belongs to, when it is this switch, once the write is committed. */
    public static function written(SiteSetting $setting): void
    {
        if ($setting->group_name !== self::GROUP || $setting->key !== self::KEY) {
            return;
        }

        $siteId = $setting->site_id;
        $switch = app(self::class);
        $switch->uncommitted[$siteId] = true;
        DB::afterCommit(static function () use ($switch, $siteId): void {
            unset($switch->uncommitted[$siteId]);
            try {
                $switch->cache->forget(self::CACHE_KEY.$siteId);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * @param  array<mixed>|null  $value
     * @return array{on: bool, since: int|null}
     */
    private static function read(?array $value): array
    {
        $on = self::enabledIn($value);

        return ['on' => $on, 'since' => $on ? self::sinceIn($value) : null];
    }

    /** @param  array<mixed>|null  $value */
    public static function enabledIn(?array $value): bool
    {
        return ($value['enabled'] ?? null) === true;
    }

    /** @param  array<mixed>|null  $value */
    private static function sinceIn(?array $value): ?int
    {
        $text = $value['since'] ?? null;
        $time = is_string($text) ? DateTimeImmutable::createFromFormat('!'.self::TIME, $text, new DateTimeZone('UTC')) : false;

        // a date that does not exist (31 February) is read as another one: not what was written
        return $time !== false && $time->format(self::TIME) === $text ? $time->getTimestamp() : null;
    }
}
