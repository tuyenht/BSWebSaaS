<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Platform staff suspend an open website (suspend()) and open a suspended one again (open()), with a reason.
 * Each is one UPDATE that only takes a live website in the one status it starts from, `active` or `suspended`,
 * audited in the same transaction with the staff member as actor (SUSPENDED, OPENED) and announced after the
 * commit (PublicSiteChanged). A website in any other status is left as it is: one paused as an idle free trial
 * opens by the trial's own rules (ResumeIdleSite). Its plan, subscriptions and content are never touched. Who
 * may do it is the caller's check (Admin\Livewire\Platform\Sites\StatusDialog).
 *
 * A website whose plan ended while it was suspended is back on the free plan, and nobody judged it then: opening
 * it, by open() or by undoing its suspension, asks TrialSiteGuard first. Refused, open() ends the suspension all
 * the same and the website is paused, as it would have been had its plan ended while it was open
 * (TrialSiteGuard::fallBack()): a plan can be paid for a paused website, which opens it, and for no suspended one.
 * undo() leaves it suspended then, and writes nothing. Allowed, it opens as a free trial, which may use the customer's trial up: open() answers Opened and
 * names no record, so nothing offers to undo it. The customer's row is locked before the website's, as
 * ResumeIdleSite does.
 *
 * open() also starts the website's idle days anew (sites.last_admin_seen_at = now, as ResumeIdleSite does): no
 * member can open the admin of a suspended website, so a free trial suspended for long would otherwise be
 * paused as idle the same night (PauseIdleTrialSites). PauseReason::visitBefore() takes that moment for no visit.
 *
 * Every other change answers the ulid of its audit row, which undo() takes to reverse that change and no other;
 * null when nothing was changed, the refusal when the trial's rules kept it closed. What fails after the commit
 * is reported, and the change still counts as made.
 */
final readonly class SuspendSite
{
    public const string SUSPENDED = 'billing.site.suspended';

    public const string OPENED = 'billing.site.unsuspended';

    public function __construct(private TrialSiteGuard $guard) {}

    /** Every change of a website between open, suspended and paused on record: one newer than a change forbids undoing it. */
    private const array CHANGES = [self::SUSPENDED, self::OPENED, PauseIdleTrialSites::AUDIT, TrialSiteGuard::AUDIT, ResumeIdleSite::AUDIT, ReopenPaidSites::AUDIT];

    /** Suspends an open website; the ulid of the record, null when it is not open. */
    public function suspend(int $siteId, User $staff, string $reason): ?string
    {
        $meta = ['reason' => self::reason($reason)];

        return $this->change(fn (): ?string => $this->toSuspended($siteId, $staff, $meta));
    }

    /**
     * Opens a suspended website again; the ulid of the record, null when it is not suspended, Opened when it opened
     * by the trial's rules, OverLimit, TrialUsed or Unchecked when they refused it and it is paused now.
     */
    public function open(int $siteId, User $staff, string $reason): string|ResumeOutcome|null
    {
        $meta = ['reason' => self::reason($reason)];
        $trial = null;
        $record = $this->change(function () use ($siteId, $staff, $meta, &$trial): ?string {
            $trial = $this->guard->judgeSuspended($siteId);

            return $trial === null || ResumeOutcome::refusedBy($trial) === null
                ? $this->toOpen($siteId, $staff, $meta, idleDaysAnew: true)
                : $this->toPaused($siteId, $staff, $meta, $trial['trial']);
        });

        return $record === null || $trial === null ? $record : ResumeOutcome::refusedBy($trial) ?? ResumeOutcome::Opened;
    }

    /**
     * Reverses the change recorded as $record while it is the website's newest: a suspension opens again with its
     * idle days as they were, an opening is suspended again with the reason it had. Null, and nothing changed,
     * when the website changed since; the refusal, as open() answers it, when it stays suspended.
     */
    public function undo(int $siteId, string $record, User $staff): string|ResumeOutcome|null
    {
        $refused = null;
        $undone = $this->change(function () use ($siteId, $record, $staff, &$refused): ?string {
            // the locks first, the customer's before the website's: a change under way is then on record, or waits for this one
            $this->guard->lockCustomer($siteId);
            DB::select('select s.id from sites s where s.id = ? for no key update of s', [$siteId]);
            $newest = self::newest($siteId, self::CHANGES);
            if ($newest === null || $newest->ulid !== $record) {
                return null;
            }
            $refused = $newest->action === self::SUSPENDED ? ResumeOutcome::refusedBy($this->guard->judgeSuspended($siteId)) : null;
            if ($refused !== null) {
                return null;
            }

            return match ($newest->action) {
                self::SUSPENDED => $this->toOpen($siteId, $staff, ['undo' => true], idleDaysAnew: false),
                self::OPENED => $this->toSuspended($siteId, $staff, array_filter(['reason' => self::newest($siteId, [self::SUSPENDED])?->meta['reason'] ?? null]) + ['undo' => true]),
                default => null,
            };
        });

        return $undone ?? $refused;
    }

    /**
     * Why staff suspended website $siteId, for one that is suspended now; null when its newest suspension is not on
     * record, or it cannot be read (reported). Read in a savepoint: a failure leaves the caller's transaction usable.
     */
    public function reasonOf(int $siteId): ?string
    {
        try {
            $newest = DB::transaction(static fn (): ?AuditLog => self::newest($siteId, self::CHANGES));
        } catch (QueryException $e) {
            report($e);

            return null;
        }
        $reason = $newest?->action === self::SUSPENDED ? Cast::string($newest->meta['reason'] ?? '') : '';

        return $reason === '' ? null : $reason;
    }

    /** @param  array<string, mixed>  $meta */
    private function toSuspended(int $siteId, User $staff, array $meta): ?string
    {
        return DB::update("update sites set status = 'suspended' where id = ? and status = 'active' and deleted_at is null", [$siteId]) === 1
            ? $this->record(self::SUSPENDED, $siteId, $staff, ['from' => 'active', 'to' => 'suspended', ...$meta])
            : null;
    }

    /** @param  array<string, mixed>  $meta */
    private function toOpen(int $siteId, User $staff, array $meta, bool $idleDaysAnew): ?string
    {
        return DB::update("update sites set status = 'active'".($idleDaysAnew ? ', last_admin_seen_at = now()' : '')." where id = ? and status = 'suspended' and deleted_at is null", [$siteId]) === 1
            ? $this->record(self::OPENED, $siteId, $staff, ['from' => 'suspended', 'to' => 'active', ...$meta])
            : null;
    }

    /**
     * Ends the suspension of a website the trial's rules refuse ($refusal, TrialSiteGuard's) and pauses it: what
     * the staff member did goes on record first, then the pause with its reason.
     *
     * @param  array<string, mixed>  $meta
     */
    private function toPaused(int $siteId, User $staff, array $meta, string $refusal): ?string
    {
        if (DB::select("select s.id from sites s where s.id = ? and s.status = 'suspended' and s.deleted_at is null for no key update of s", [$siteId]) === []) {
            return null;
        }
        $record = $this->record(self::OPENED, $siteId, $staff, ['from' => 'suspended', 'to' => 'paused', ...$meta]);
        $this->guard->pause($siteId, $refusal, from: 'suspended');

        return $record;
    }

    /** @param  array<string, mixed>  $meta */
    private function record(string $action, int $siteId, User $staff, array $meta): string
    {
        $record = Audit::recordOrFail($action, ['actor_id' => $staff->getKey(), 'actor_label' => $staff->email, 'site_id' => $siteId, 'meta' => $meta]);
        event(new PublicSiteChanged($siteId));

        return $record;
    }

    /**
     * Runs one change in its transaction. A fault after the commit (the caches, the queue) undoes nothing: its
     * record is there, so it is reported and the change answered as made.
     *
     * @param  callable(): (string|null)  $change
     */
    private function change(callable $change): ?string
    {
        $record = null;
        try {
            DB::transaction(static function () use ($change, &$record): void {
                $record = $change();
            });
        } catch (Throwable $e) {
            if ($record === null || ! AuditLog::query()->where('ulid', $record)->exists()) {
                throw $e;
            }
            report($e);
        }

        return $record;
    }

    /** @param  list<string>  $actions */
    private static function newest(int $siteId, array $actions): ?AuditLog
    {
        return AuditLog::query()->where('site_id', $siteId)->whereIn('action', $actions)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first(['ulid', 'action', 'meta']);
    }

    /** The reason as it goes on record: trimmed, in words, as long as the one a paused website is opened with. */
    private static function reason(string $reason): string
    {
        $reason = Str::trim($reason);
        if (! ResumeIdleSite::saysSomething($reason) || mb_strlen($reason) > ResumeIdleSite::REASON_MAX) {
            throw new InvalidArgumentException('A staff member suspends or opens a website with a reason in words, of at most '.ResumeIdleSite::REASON_MAX.' characters.');
        }

        return $reason;
    }
}
