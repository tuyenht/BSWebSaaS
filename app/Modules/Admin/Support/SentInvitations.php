<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\WithdrawSentInvitation;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\SentInvitationOutcome;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ConcurrencyError;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Context\TenantContextMismatch;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The invitations an account sent around the time its email was changed, for the person who has just
 * taken the account back: they are not signed in yet, and may withdraw the ones they did not send.
 *
 * The right to do so belongs to the browser that took the account back and to nothing else. open()
 * writes it into the session made new at that press: which account, when its email had changed, and an
 * end MINUTES later. It is read from there alone, never from the address or the state of the page. It
 * is over
 *  - when the time is up;
 *  - when the account's password changes, in this browser or anywhere else (the session keeps a keyed
 *    hash of the one the account was left with);
 *  - when anyone signs in in this browser (close(), called on the sign-in event).
 *
 * Which invitations: WithdrawSentInvitation::open(), sent from the same line on as the ways to sign in
 * that go with the undo (EmailChangeReversals::doubtfulSince()). Invitations are under row security, so
 * each website is read in its own context, whatever its status and whichever website the page is on.
 *
 * Cost of list(): one statement for the account, one for its websites, one to return to the page's own
 * website; then per website two (the context and its invitations), and two more (their groups and the
 * website's time zone) only where there are any. At most SITES websites are read, those where the
 * account's role is highest first (list() says when there are more), and at most ROWS invitations are
 * listed, the last sent first.
 * withdraw() enters the one website the invitation is on. accepted() reads the same websites, with one
 * statement for them, one to return, and two for each (the context and the count).
 *
 * Holds no request state (Octane).
 */
final readonly class SentInvitations
{
    /** Session key of the right. */
    public const string GRANT = 'account-taken-back-invitations';

    /** How long after the press the right lasts. */
    public const int MINUTES = 30;

    /** Websites read at most: a person belongs to a handful. */
    public const int SITES = 20;

    /** Invitations listed at most; once some are withdrawn, opening the page again lists the next. */
    public const int ROWS = 100;

    /** What list() gives when it has nothing to say. */
    private const array NOTHING = ['rows' => [], 'more' => false, 'moreSites' => false];

    public function __construct(
        private Tenancy $tenancy,
        private CurrentSite $current,
        private WithdrawSentInvitation $withdrawal,
    ) {}

    /**
     * Give this browser the right over the account $result took back. Called in its new session. $page is
     * what the page that asked needs to be drawn again when it is reloaded; it lasts as long as the right.
     *
     * @param  array<string, string>  $page
     */
    public function open(EmailReversalResult $result, array $page = []): void
    {
        session()->put(self::GRANT, [
            'user' => $result->user->id,
            // an account that did not get its address back is found by the one it had until now
            'label' => $result->outcome === EmailReversalOutcome::Restored ? $result->user->email : $result->previousEmail,
            'password' => SignedInDevices::fingerprint($result->user),
            'changed_at' => $result->changedAt->getTimestamp(),
            'until' => now()->addMinutes(self::MINUTES)->getTimestamp(),
            // the website of each invitation listed, by its ulid; no other one can be withdrawn
            'listed' => [],
            'page' => $page,
        ]);
    }

    /**
     * The $page open() was given; [] without the right.
     *
     * @return array<array-key, mixed>
     */
    public function page(): array
    {
        return $this->account()['page'] ?? [];
    }

    /** End the right in this browser. */
    public static function close(): void
    {
        session()->forget(self::GRANT);
    }

    /**
     * What the account sent that still waits for an answer, last sent first; whether there is more than is
     * listed (one row past ROWS is read to know); and whether the account is on more websites than the SITES
     * read, so that rows and more speak of those alone. Nothing without the right, or when it is over another
     * account than the one signing in with $email (null: whichever it is). A failed read is reported and
     * lists nothing: it must not stop the person from setting a password.
     *
     * @return array{rows: list<array{ulid: string, email: string, site: string, groups: list<array{name: string, system: bool}>, at: string, state: string}>, more: bool, moreSites: bool}
     */
    public function list(?string $email = null): array
    {
        $account = $this->account();
        if ($account === null || ($email !== null && Str::lower($account['user']->email) !== Str::lower($email))) {
            return self::NOTHING;
        }

        $read = $this->reported(null, fn (): array => $this->visiting(fn (): array => $this->sentBy($account['user'], $account['since'])));
        if ($read === null) {
            return self::NOTHING;   // what an earlier page of this browser lists stays withdrawable
        }
        $found = $read['found'];
        usort($found, static fn (array $a, array $b): int => [$b['sent'], $b['row']['ulid']] <=> [$a['sent'], $a['row']['ulid']]);
        $more = count($found) > self::ROWS;
        if ($more) {
            Log::notice('An account taken back sent more invitations than its page lists.', ['user_id' => $account['user']->id, 'listed' => self::ROWS]);
        }
        $found = array_slice($found, 0, self::ROWS);

        $listed = [];
        foreach ($found as $one) {
            $listed[$one['row']['ulid']] = $one['site'];
        }
        // with those an earlier page of this browser lists, so its rows still answer; each press asks anew
        session()->put(self::GRANT.'.listed', $listed + $account['listed']);

        return ['rows' => array_column($found, 'row'), 'more' => $more, 'moreSites' => $read['moreSites']];
    }

    /**
     * How many invitations $user sent to websites at $since or later have been accepted, on the SITES websites
     * read (those $user still has a role on: one it was taken off is not asked); and whether $user is on more. For the record of an account taken back
     * (EmailChangeReversals): it asks nothing of this browser's right, and whatever fails is thrown, with
     * the page's own website the current one again.
     *
     * @return array{count: int, moreSites: bool}
     */
    public function accepted(User $user, CarbonInterface $since): array
    {
        return $this->visiting(function () use ($user, $since): array {
            ['read' => $sites, 'more' => $moreSites] = $this->sitesOf($user);
            $count = 0;
            foreach (array_keys($sites) as $siteId) {
                $count += $this->tenancy->enter($siteId, fn (): int => $this->withdrawal->accepted($user, $since));
            }

            return ['count' => $count, 'moreSites' => $moreSites];
        });
    }

    /**
     * Withdraw the invitation $ulid (WithdrawSentInvitation::handle()). Failed as well when it could not be
     * written, for one list() never gave this browser, and without the right.
     */
    public function withdraw(string $ulid): SentInvitationOutcome
    {
        $account = $this->account();
        if ($account === null) {
            return SentInvitationOutcome::Failed;
        }
        $siteId = $account['listed'][$ulid] ?? null;
        if (! is_int($siteId)) {
            return SentInvitationOutcome::Failed;
        }

        return $this->reported(SentInvitationOutcome::Failed, fn (): SentInvitationOutcome => $this->visiting(fn (): SentInvitationOutcome => $this->tenancy->enter(
            $siteId,
            fn (): SentInvitationOutcome => $this->withdrawal->handle($account['user'], $account['label'], $ulid, $account['since']),
        )));
    }

    /**
     * The account this browser holds the right over, while it lasts.
     *
     * @return array{user: User, label: string, since: CarbonImmutable, listed: array<array-key, mixed>, page: array<array-key, mixed>}|null
     */
    private function account(): ?array
    {
        $grant = session()->get(self::GRANT);
        if (! is_array($grant) || Cast::int($grant['until'] ?? null) <= now()->getTimestamp()) {
            return null;
        }
        $user = User::query()->find(Cast::int($grant['user'] ?? null));
        if (! $user instanceof User || ! hash_equals(SignedInDevices::fingerprint($user), Cast::string($grant['password'] ?? null))) {
            return null;
        }

        return [
            'user' => $user,
            'label' => Cast::string($grant['label'] ?? null),
            'since' => CarbonImmutable::instance(EmailChangeReversals::doubtfulSince(
                CarbonImmutable::createFromTimestamp(Cast::int($grant['changed_at'] ?? null)),
            )),
            'listed' => is_array($grant['listed'] ?? null) ? $grant['listed'] : [],
            'page' => is_array($grant['page'] ?? null) ? $grant['page'] : [],
        ];
    }

    /**
     * @return array{found: list<array{sent: int, site: int, row: array{ulid: string, email: string, site: string, groups: list<array{name: string, system: bool}>, at: string, state: string}}>, moreSites: bool}
     */
    private function sentBy(User $user, CarbonImmutable $since): array
    {
        $found = [];
        ['read' => $sites, 'more' => $moreSites] = $this->sitesOf($user);
        foreach ($sites as $siteId => $name) {
            foreach ($this->tenancy->enter($siteId, fn (): array => $this->sentOn($siteId, $name, $user, $since)) as $one) {
                $found[] = $one;
            }
        }

        return ['found' => $found, 'moreSites' => $moreSites];
    }

    /**
     * The websites $user holds a role on, highest role first: id => name of the first SITES, and whether
     * there are more.
     *
     * @return array{read: array<int, string>, more: bool}
     */
    private function sitesOf(User $user): array
    {
        $rows = DB::table('model_has_roles as m')
            ->join('sites as s', 's.id', '=', 'm.site_id')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->whereNull('r.deleted_at')
            ->whereNull('s.deleted_at')
            ->where('m.model_type', $user->getMorphClass())
            ->where('m.model_id', $user->id)
            ->groupBy('s.id', 's.name')
            ->orderByRaw('max(r.level) desc, s.id')
            ->limit(self::SITES + 1)
            ->get(['s.id', 's.name']);
        $more = $rows->count() > self::SITES;
        if ($more) {
            Log::notice('An account taken back is on more websites than are searched for the invitations it sent.', ['user_id' => $user->id, 'searched' => self::SITES]);
        }

        $sites = [];
        foreach ($rows->take(self::SITES) as $row) {
            $sites[Cast::int($row->id)] = Cast::string($row->name);
        }

        return ['read' => $sites, 'more' => $more];
    }

    /**
     * Inside the website $siteId.
     *
     * @return list<array{sent: int, site: int, row: array{ulid: string, email: string, site: string, groups: list<array{name: string, system: bool}>, at: string, state: string}}>
     */
    private function sentOn(int $siteId, string $siteName, User $user, CarbonImmutable $since): array
    {
        $time = app(SiteTime::class);

        return array_values($this->withdrawal->open($user, $since)
            ->with('roles:id,name,level,is_system')
            ->orderByDesc('sent_at')->orderByDesc('id')->limit(self::ROWS + 1)
            ->get(['id', 'ulid', 'site_id', 'email', 'sent_at'])
            ->map(static fn (Invitation $sent): array => [
                'sent' => $sent->sent_at->getTimestamp(),
                'site' => $siteId,
                'row' => [
                    'ulid' => $sent->ulid,
                    'email' => ResetPassword::masked($sent->email),
                    'site' => $siteName,
                    'groups' => array_values($sent->roles->sortByDesc('level')
                        ->map(static fn (Role $role): array => ['name' => $role->name, 'system' => $role->is_system])->all()),
                    'at' => $time->forDisplay($sent->sent_at)?->format('H:i d/m/Y') ?? '',
                    'state' => 'waiting',
                ],
            ])->all());
    }

    /**
     * Run $work, which enters other websites, and come back to the page's own: on a website the request
     * is one transaction, in which the context entered last would stay. In a transaction of its own (a
     * savepoint there), so that a statement that fails leaves the request's usable.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function visiting(Closure $work): mixed
    {
        $siteId = $this->current->hasId() ? $this->current->id() : null;
        try {
            $result = DB::transaction($work);
        } catch (Throwable $e) {
            try {
                $this->leave($siteId);
            } catch (Throwable) {
                // the connection is lost or the request's transaction aborted: the first error is the one to report
            }

            throw $e;
        }
        $this->leave($siteId);

        return $result;
    }

    private function leave(?int $siteId): void
    {
        // a website that could not be entered is still the current one
        $siteId === null ? $this->current->clear() : $this->current->setId($siteId);
        DB::select('select set_config(?, ?, true)', ['app.current_site_id', (string) $siteId]);
    }

    /**
     * $work, or $otherwise when it fails (reported). A lock conflict inside the request's transaction is
     * thrown on, for whoever owns that transaction: it undid only the savepoint of visiting(), and nothing
     * is said of invitations nobody could read or write just then. So is a query that would run for another
     * website than the one entered: nothing may go on after it.
     *
     * @template T
     *
     * @param  T  $otherwise
     * @param  Closure(): T  $work
     * @return T
     */
    private function reported(mixed $otherwise, Closure $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            if ($e instanceof TenantContextMismatch || (ConcurrencyError::is($e) && DB::transactionLevel() > 0)) {
                throw $e;
            }
            report($e);

            return $otherwise;
        }
    }
}
