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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Whether a website asks its members to have the authenticator app on before they work in its admin
 * (RequireWebsiteAuthenticator): one switch per website, off until its owner turns it on. Stored in
 * site_settings group `admin_access`, key `require_authenticator`: {"enabled": bool}. Only a stored
 * `true` is on; no row, or anything else in it, is off.
 *
 * Asked on every admin request of a member without the app, so the answer is kept in the shared cache
 * per website, as AdminAddressLimit keeps its own (never in the worker). A write drops that copy once
 * committed (AdminServiceProvider); the short TTL is the backstop for a read that raced the write. If
 * the cache is down, or holds something else, the database answers.
 */
final readonly class MemberAuthenticatorSwitch
{
    public const string GROUP = AdminAddressLimit::GROUP;

    public const string KEY = 'require_authenticator';

    /** Bump when the SHAPE of the cached value changes: the old value outlives the deploy. */
    private const string CACHE_KEY = 'admin-require-app:v1:';

    private const int TTL = 60;

    public function __construct(
        private SettingsRepository $site,
        private CurrentSite $current,
        private SupportSession $support,
        private Cache $cache,
    ) {}

    /** The current website's switch; off where there is no website. */
    public function on(): bool
    {
        if (! $this->current->hasId()) {
            return false;
        }

        $key = self::CACHE_KEY.$this->current->id();
        try {
            $cached = $this->cache->get($key);
            if (is_array($cached) && is_bool($cached['on'] ?? null)) {
                return $cached['on'];
            }
        } catch (Throwable $e) {
            report($e);
        }

        $on = self::enabledIn($this->site->get(self::GROUP, self::KEY));
        try {
            $this->cache->put($key, ['on' => $on], self::TTL);
        } catch (Throwable $e) {
            report($e);
        }

        return $on;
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
            static fn (?array $value): ?array => self::enabledIn($value) === $enabled ? null : ['enabled' => $enabled],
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

        $key = self::CACHE_KEY.$setting->site_id;
        DB::afterCommit(static function () use ($key): void {
            try {
                app(Cache::class)->forget($key);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** @param  array<mixed>|null  $value */
    public static function enabledIn(?array $value): bool
    {
        return ($value['enabled'] ?? null) === true;
    }
}
