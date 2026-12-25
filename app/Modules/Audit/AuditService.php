<?php

namespace App\Modules\Audit;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\ConcurrencyError;
use App\Modules\Shared\Support\OpenTransaction;
use App\Modules\Shared\Support\RequestId;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Auth;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Audit trail (design.md §29). Best-effort: records every sensitive action
 * (role/permission/entitlement/domain/billing) and does not let its own failure break the
 * business flow, but for the two cases below. Actor + site + request-id are resolved from context, and during a
 * support session the staff member behind the member's account (impersonator_*) and the
 * session's code (support_session_ulid).
 *
 * The insert runs in its own savepoint: every tenant request is one PostgreSQL transaction,
 * and a failed statement aborts it — swallowing the error alone would leave the caller's next
 * query failing, or its COMMIT silently rolling back everything the request wrote.
 *
 * Two failures it does not swallow inside a transaction. One is a lost connection, which takes the
 * transaction with it (OpenTransaction). The other is a concurrency error (deadlock,
 * serialization failure, a transaction already aborted — Shared\Support\ConcurrencyError). A lock
 * conflict on the insert is rolled back to the savepoint, so the caller's transaction could go on,
 * but swallowing it would keep the change with no row. Rethrown, neither stays: a scheduled sweep takes
 * the unit up again on its next run, and in a web request the person sees a fault and tries again. An aborted
 * transaction was aborted before the insert, and hiding that would let the caller report success
 * with nothing to commit.
 *
 * A row about something done goes with the request when that is rolled back. A row about something
 * refused (REFUSALS) stays: the refusal happened, whatever the rest of the request came to.
 */
final class AuditService
{
    /** The console row that issues a support sign-in link: the only row whose caller names the session code. */
    public const string SUPPORT_SESSION_ISSUED = 'support.session.issued';

    /**
     * The end of a support session. Inside the session it carries the session's own code; written
     * from outside any support session (the console's "Kết thúc phiên ngay", a newer session of the
     * same staff member) the caller names the session it ends.
     */
    public const string SUPPORT_SESSION_ENDED = 'support.session.ended';

    /**
     * In `meta`, true: the platform's staff did this to a website from the console. Said when the row is
     * written, because it stays true after the person leaves the staff: the website's own log then still
     * names the platform and not the person. Nobody but staff is ever signed in on the console's host;
     * a command that acts for a staff member says it with the context key of this name.
     * Never taken from a caller's `meta`, which may hold what somebody typed.
     * Not said on a support session's rows: the website is told who that was.
     */
    public const string BY_PLATFORM = 'by_platform';

    /**
     * Tries the app refused: record() keeps these rows when the transaction they were written in rolls
     * back. The other mails that could not be sent are recorded after the commit or by the queue worker.
     */
    public const array REFUSALS = [
        'auth.2fa.locked',
        'auth.login.captcha_failed',
        'auth.login.failed',
        'auth.login.platform_denied',
        'auth.login.throttled',
        'auth.otp.locked',
        'auth.otp.throttled',
        'auth.password.forgot_throttled',
        'auth.password.reset_send_failed',
        'identity.email.change_locked',
        'identity.email.code_throttled',
    ];

    /**
     * @param  array<string, mixed>  $context  optional overrides: site_id, actor_id,
     *                                         actor_label, auditable_type, auditable_id, meta,
     *                                         by_platform (BY_PLATFORM: true from a command run by staff),
     *                                         support_session_ulid (read only on SUPPORT_SESSION_ISSUED,
     *                                         and on SUPPORT_SESSION_ENDED outside a support session)
     */
    public function record(string $action, array $context = []): void
    {
        $open = OpenTransaction::now();
        try {
            $entry = $this->entry($action, $context);
            if (in_array($action, self::REFUSALS, true)) {
                $this->keepAfterRollback($entry);
            }
            $entry->getConnection()->transaction(fn (): bool => $entry->save());
        } catch (Throwable $e) {
            // Inside a transaction its owner hears of a lock conflict, so that no change is kept without
            // its row, of a transaction already aborted, and of one that went with the connection: all of
            // it is undone, and what came after would be saved on its own. At level 0 no change waits on
            // the insert: stay best-effort there.
            $open->goneThrows($e);
            if (ConcurrencyError::is($e) && (new AuditLog)->getConnection()->transactionLevel() > 0) {
                throw $e;
            }

            report($e); // best-effort — swallow so the caller's flow is never blocked
        }
    }

    /**
     * Records the row or throws: for a change that must not happen unaudited, run inside the same
     * transaction as the change, so a failed insert rolls the change back too. Same context as
     * record().
     *
     * @param  array<string, mixed>  $context
     * @return string the row's ulid
     */
    public function recordOrFail(string $action, array $context = []): string
    {
        $entry = $this->entry($action, $context);
        $entry->saveOrFail();

        return $entry->ulid;
    }

    /**
     * recordOrFail() for a caller writing many rows in a transaction it holds open (a file import):
     * the insert runs in that transaction with no savepoint of its own, as a savepoint per row would
     * pile up subtransactions in it. A failed insert throws and leaves the caller's transaction
     * aborted: the caller rolls it back. Same context as record().
     *
     * @param  array<string, mixed>  $context
     * @return string the row's ulid
     */
    public function recordInTransaction(string $action, array $context = []): string
    {
        $entry = $this->entry($action, $context);
        if ($entry->getConnection()->transactionLevel() === 0) {
            throw new LogicException('recordInTransaction() needs a transaction the caller holds open.');
        }
        if (! $entry->save()) {
            throw new RuntimeException("The audit row {$action} was not written.");
        }

        return $entry->ulid;
    }

    /**
     * Writes the row again, as it was, when the open transaction rolls back (nothing to do with none
     * open). The table is platform-wide, so this needs no website context.
     */
    private function keepAfterRollback(AuditLog $entry): void
    {
        $values = $entry->getAttributes();
        $connection = $entry->getConnection();
        $kept = false;

        $connection->afterRollBack(function () use ($values, $connection, &$kept): void {
            // Once: when the insert below is the first to find the connection gone, Laravel connects again
            // and ends the transaction a second time while doing so, which runs these callbacks again.
            if ($kept) {
                return;
            }
            $kept = true;
            rescue(fn () => $this->writeAgain((new AuditLog)->setRawAttributes($values), $connection));
        });
    }

    private function writeAgain(AuditLog $again, Connection $connection): void
    {
        if ($connection->transactionLevel() > 0) {
            // only a savepoint rolled back: the transaction around it may still do the same
            $this->keepAfterRollback($again);
            // A savepoint Laravel does not know of: it still stands on the one that rolled back, and
            // a failed insert under transaction() would run these same callbacks again, without end.
            $connection->unprepared('savepoint audit_kept');
            try {
                $again->save();
                $connection->unprepared('release savepoint audit_kept');
            } catch (Throwable $e) {
                $connection->unprepared('rollback to savepoint audit_kept');

                throw $e;
            }

            return;
        }

        // One plain insert, never a transaction: while these callbacks run Laravel still holds the
        // after-commit work of the transaction that rolled back, and a commit here would run it.
        // A connection lost half-way ends the transaction while the website is still set, and a
        // website's query outside one is refused.
        $current = app(CurrentSite::class);
        $siteId = $current->hasId() ? $current->id() : null;
        $current->clear();
        try {
            $again->save();
        } finally {
            if ($siteId !== null) {
                $current->setId($siteId);
            }
        }
    }

    /** @param  array<string, mixed>  $context */
    private function entry(string $action, array $context): AuditLog
    {
        $user = Auth::user();
        $current = app(CurrentSite::class);
        $request = request();
        // Signed in as a member for support: the member is the actor, the staff member stands behind.
        $support = app(SupportSession::class)->current();
        // A caller that names the site (even none) is taken at its word; only an unnamed one
        // falls back to the site of the request.
        $siteId = array_key_exists('site_id', $context) ? $context['site_id'] : ($current->hasId() ? $current->id() : null);
        $actorId = $context['actor_id'] ?? $user?->getAuthIdentifier();
        $meta = is_array($context['meta'] ?? null) ? $context['meta'] : [];
        unset($meta[self::BY_PLATFORM]);
        $byStaff = $user !== null && $actorId === $user->getAuthIdentifier() && $request->getHost() === config('tenancy.platform_host');
        if ($siteId !== null && $support === null && ! str_starts_with($action, 'support.') && ($byStaff || ($context[self::BY_PLATFORM] ?? false) === true)) {
            $meta[self::BY_PLATFORM] = true;
        }

        return new AuditLog([
            // Kept only when it looks like one (uuid, ray id…): it comes from the client.
            'request_id' => RequestId::accept($request->headers->get(RequestId::HEADER)),
            'actor_id' => $actorId,
            'actor_label' => $context['actor_label'] ?? ($user instanceof User ? $user->email : null),
            'impersonator_id' => $support['staff_id'] ?? null,
            'impersonator_label' => $support['staff_label'] ?? null,
            // The caller names the code only on the console's "issued" row and on an "ended" row
            // written outside any support session; everywhere else it comes from the session itself,
            // so no caller can stamp a row of a session with another session's code.
            'support_session_ulid' => match (true) {
                $action === self::SUPPORT_SESSION_ISSUED => $context['support_session_ulid'] ?? $support['session_ulid'] ?? null,
                $action === self::SUPPORT_SESSION_ENDED && $support === null => $context['support_session_ulid'] ?? null,
                default => $support['session_ulid'] ?? null,
            },
            'site_id' => $siteId,
            'action' => $action,
            'auditable_type' => $context['auditable_type'] ?? null,
            'auditable_id' => $context['auditable_id'] ?? null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'meta' => $meta,
            'created_at' => now(),
        ]);
    }
}
