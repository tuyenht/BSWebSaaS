<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\AuditService;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The link that takes platform staff into a website's admin as one of its members (design.md
 * v2.34). The console issues it; the website's host redeems it once.
 *
 *  - Single use, 60 seconds, bound to the site and to the browser that asked for it (user-agent
 *    hash). Only the token's hash is kept in the cache, so a cache dump yields no usable link.
 *  - The same rules are checked when the link is issued and again when it is redeemed: the staff
 *    member holds platform.sites.impersonate, the site is active, its owner allows support
 *    sign-in, and the target is a member of the site — never the staff member, never platform staff.
 *  - It works only while the staff member signs in the way they did when it was issued: an address
 *    or a password changed since (an email change taken back, for one) makes it any dead link.
 *  - Each link starts a session with its own code (a ulid): the "issued" row carries it, the link
 *    hands it to SupportSession, and every row of the session then carries it too.
 *  - A session ends from the console too (end()), and a staff member has one open session at a
 *    time: entering a new one ends the others (endOthers()). Either writes the session's
 *    `support.session.ended` row, which EnforceSupportSession sees on the member's next request.
 */
final readonly class SupportSignIn
{
    public const int TOKEN_TTL = 60;

    /** @var list<int> minutes a session may last */
    public const array DURATIONS = [15, 30, 60];

    private const string CACHE_PREFIX = 'support-sign-in:';

    public function __construct(
        private Tenancy $tenancy,
        private PlatformAccess $platform,
        private SupportAccess $access,
        private Entitlement $entitlement,
        private SupportSessions $sessions,
    ) {}

    /**
     * @throws AuthorizationException the staff member may not sign in as members
     * @throws ValidationException reason · minutes · site · member
     */
    public function issue(User $staff, Site $site, User $member, string $reason, int $minutes, string $userAgent): string
    {
        $this->assertStaff($staff);

        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => __('admin.support.reason_required')]);
        }
        if (! in_array($minutes, self::DURATIONS, true)) {
            throw ValidationException::withMessages(['minutes' => __('admin.support.duration_invalid')]);
        }

        $siteId = Cast::int($site->getKey());
        $this->tenancy->enter($siteId, fn () => $this->assertTarget($staff, $member));

        $token = Str::random(48);
        $sessionUlid = (string) Str::ulid();
        Cache::put(self::CACHE_PREFIX.hash('sha256', $token), [
            'staff_id' => Cast::int($staff->getKey()),
            'account' => $staff->signInFingerprint(),
            'member_id' => Cast::int($member->getKey()),
            'site_id' => $siteId,
            'reason' => $reason,
            'minutes' => $minutes,
            'ua' => hash('sha256', $userAgent),
            'session_ulid' => $sessionUlid,
        ], self::TOKEN_TTL);

        Audit::record(AuditService::SUPPORT_SESSION_ISSUED, [
            'site_id' => $siteId,
            'support_session_ulid' => $sessionUlid,
            'meta' => ['member' => $member->getAttribute('email'), 'reason' => $reason, 'minutes' => $minutes],
        ]);

        return $token;
    }

    /**
     * The link's facts — once — when it was made for this site and this browser. A link issued
     * before sessions had codes has none: session_ulid is null, never ''.
     *
     * @return array{staff_id: int, account: string, member_id: int, reason: string, minutes: int, session_ulid: string|null}|null
     */
    public function redeem(string $token, int $siteId, string $userAgent): ?array
    {
        $key = self::CACHE_PREFIX.hash('sha256', $token);
        // One winner even for two requests in the same millisecond: add() is an atomic set-if-absent.
        if (! Cache::add($key.':used', true, self::TOKEN_TTL * 2)) {
            return null;
        }
        $data = Cache::pull($key);
        if (! is_array($data)
            || Cast::int($data['site_id'] ?? null) !== $siteId
            || ! hash_equals(Cast::string($data['ua'] ?? null), hash('sha256', $userAgent))) {
            return null;
        }

        return [
            'staff_id' => Cast::int($data['staff_id'] ?? null),
            'account' => Cast::string($data['account'] ?? null),
            'member_id' => Cast::int($data['member_id'] ?? null),
            'reason' => Cast::string($data['reason'] ?? null),
            'minutes' => Cast::int($data['minutes'] ?? null),
            'session_ulid' => Cast::string($data['session_ulid'] ?? null) ?: null,
        ];
    }

    /**
     * The staff member a redeemed link names, or null when the account is gone or no longer signs in
     * the way $account (its fingerprint when the link was issued) was taken from. The row stays locked
     * until the request's transaction ends: an email change taken back at this moment either comes
     * first and is seen here, or waits and then ends the session this link starts.
     */
    public function staffOf(int $staffId, string $account): ?User
    {
        $staff = User::query()->whereKey($staffId)->lockForUpdate()->first();

        return $staff instanceof User && $staff->signsInAs($account) ? $staff : null;
    }

    /**
     * "Kết thúc phiên ngay" from the console: the staff member ends their own session, the
     * platform super-admin anyone's. The end row is written in the same transaction as the check
     * (under a lock on the session's code), so ending twice, or from two tabs at once, writes one
     * row. Returns false when the session was already over (ended, or its time up): nothing is
     * written then.
     *
     * @throws AuthorizationException no right to end it
     * @throws ValidationException no session with this code
     */
    public function end(User $actor, string $sessionUlid): bool
    {
        $this->assertStaff($actor);

        $entered = $this->sessions->entered($sessionUlid);
        if ($entered === null) {
            throw ValidationException::withMessages(['session' => __('admin.support.session_unknown')]);
        }
        if (Cast::int($entered->getAttribute('impersonator_id')) !== Cast::int($actor->getKey())
            && ! $this->platform->isSuperAdmin($actor)) {
            throw new AuthorizationException(__('admin.support.end_not_yours'));
        }

        return DB::transaction(function () use ($entered, $sessionUlid): bool {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['support-session-end:'.$sessionUlid]);
            if (! $this->sessions->isOpen($entered)) {
                return false;
            }

            // Recorded or the whole end fails: this row is what ends the session on the site.
            Audit::recordOrFail(AuditService::SUPPORT_SESSION_ENDED, [
                'site_id' => $entered->getAttribute('site_id'),
                'support_session_ulid' => $sessionUlid,
                'meta' => ['why' => 'ended_by'],
            ]);

            return true;
        });
    }

    /**
     * The member ends a support session signed in as them ("Phiên đăng nhập" on My account). Only
     * a session whose entered row names this member; the end row goes on the session's own
     * website, whichever website the member is on, under the same lock as the console's end, so
     * either side ending it writes one row. Returns false when there was nothing to end (not the
     * member's, unknown, or already over). $why: what the end row says ended it.
     */
    public function endAsMember(User $member, string $sessionUlid, string $why = 'member_ended'): bool
    {
        $entered = $this->sessions->entered($sessionUlid);
        if ($entered === null || Cast::int($entered->getAttribute('actor_id')) !== Cast::int($member->getKey())) {
            return false;
        }

        return DB::transaction(function () use ($entered, $member, $sessionUlid, $why): bool {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['support-session-end:'.$sessionUlid]);
            if (! $this->sessions->isOpen($entered)) {
                return false;
            }

            // Recorded or the whole end fails: this row is what ends the session on the site.
            Audit::recordOrFail(AuditService::SUPPORT_SESSION_ENDED, [
                'site_id' => $entered->getAttribute('site_id'),
                'actor_id' => $member->getKey(),
                'actor_label' => $member->getAttribute('email'),
                'support_session_ulid' => $sessionUlid,
                'meta' => ['why' => $why],
            ]);

            return true;
        });
    }

    /**
     * Entering a new session ends the staff member's other open ones (on any site, in any
     * browser) as replaced. Call it on the site host after the browser's own session data is gone
     * and before the new session starts, so each row carries the code of the session it ends.
     *
     * With no code to spare it ends every session the staff member started, as when their account is
     * taken back (EmailChangeReversals). $why: what the end rows say ended them.
     */
    public function endOthers(User $staff, ?string $exceptUlid, string $why = 'replaced'): void
    {
        // Two enters by the same staff member at once: the second waits here until the first
        // request's transaction (which writes its entered row) commits, then sees it and ends it.
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['support-session-enter:'.Cast::int($staff->getKey())]);

        foreach ($this->sessions->openCodesOf(Cast::int($staff->getKey())) as $code => $siteId) {
            if ($code === $exceptUlid) {
                continue;
            }
            // Recorded or the enter fails: this row is what ends the old session on its site.
            Audit::recordOrFail(AuditService::SUPPORT_SESSION_ENDED, [
                'site_id' => $siteId,
                'actor_id' => $staff->getKey(),
                'actor_label' => $staff->getAttribute('email'),
                'support_session_ulid' => $code,
                'meta' => ['why' => $why],
            ]);
        }
    }

    /** @throws AuthorizationException */
    public function assertStaff(User $staff): void
    {
        if (! $this->platform->can($staff, 'platform.sites.impersonate')) {
            throw new AuthorizationException(__('admin.support.not_allowed'));
        }
    }

    /**
     * Inside the site's context.
     *
     * @throws ValidationException
     */
    public function assertTarget(User $staff, User $member): void
    {
        $code = $this->refusal($staff, $member);
        if ($code !== null) {
            throw ValidationException::withMessages([$code === 'member_invalid' ? 'member' : 'site' => __('admin.support.'.$code)]);
        }
    }

    /**
     * Why the staff member cannot be signed in as this member of the current site now, as a code
     * the console can show (site_inactive · switched_off · member_invalid), or null when they can.
     * Inside the site's context.
     */
    public function refusal(User $staff, User $member): ?string
    {
        $site = $this->siteRefusal();
        if ($site !== null) {
            return $site;
        }

        return $member->is($staff) || $this->platform->isOperator($member) || ! $member->roles()->exists()
            ? 'member_invalid'
            : null;
    }

    /**
     * Why nobody may be signed in as a member of the current site now (site_inactive ·
     * switched_off), or null. Inside the site's context.
     */
    public function siteRefusal(): ?string
    {
        if (! $this->entitlement->siteIsActive()) {
            return 'site_inactive';
        }

        return $this->access->allowed() ? null : 'switched_off';
    }
}
