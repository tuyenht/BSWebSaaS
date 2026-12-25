<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Events\PasswordChanged;
use App\Modules\Identity\Models\EmailChangeReversal;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Rbac\Actions\WithdrawSentPlatformInvitations;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\OpenTransaction;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * «It was not me» for a changed sign-in email: for TTL_HOURS after a change, whoever holds that
 * change's token can take the account back to the address it had before, once.
 *
 * Who calls what: EmailChange::confirm() calls issue() with every change and mails the token to the
 * old address, as a link to the page NotMe. That page calls find() when it opens (it only reads) and
 * use() on the press of its button (never for opening a link: mail scanners open links).
 * `email-reversals:prune` calls purge().
 *
 * What was added to the account in the LOOKBACK_HOURS before the change is as doubtful as what came
 * after it: whoever changes the email of an account that is not theirs may well have added a way in
 * first. One line, LOOKBACK_HOURS before the change, decides for passkeys, Google/Facebook links,
 * the authenticator app and the invitations to the platform's staff the account sent alike: at or after
 * it they go.
 *
 * The token is 256 random bits, given out once by issue() and stored only as its SHA-256, by which it
 * is looked up in one indexed read. A wrong, used or expired token and one whose account is gone are
 * the same null.
 *
 * Locks are taken in one order everywhere: the member's row first (as a change of email, a new
 * passkey, a recovery code and a password reset do), then the request's row, then reset tokens. A
 * second use of the same token waits on the member and then finds the request used. The invitations to
 * the staff are written with the member's row held: whoever holds one of those rows waits for no lock on
 * the account that sent it.
 *
 * Holds no request state (Octane).
 */
final readonly class EmailChangeReversals
{
    /** How long after the change the previous address may take the account back. */
    public const int TTL_HOURS = 72;

    /** How long before the change a way to sign in must have been there already to outlive the undo. */
    public const int LOOKBACK_HOURS = 72;

    /** Days an expired request is kept before the daily purge removes it. */
    public const int KEEP_DAYS = 7;

    /** What giveAddress() did. */
    public const string GIVEN = 'given';

    public const string HAS_ADDRESS = 'has_address';

    public const string IN_USE = 'in_use';

    /** Hashed before the app's secret, so the stored hash matches no other hash of that secret. */
    private const string AUTHENTICATOR_PREFIX = 'email-change-authenticator|';

    public function __construct(
        private PasskeyService $passkeys,
        private SignedInDevices $devices,
        private EmailOtp $signInCodes,
        private EmailChange $emailChanges,
        private SupportSignIn $support,
        private PlatformAccess $platform,
        private WithdrawSentPlatformInvitations $staffInvitations,
        private SentInvitations $sentInvitations,
    ) {}

    /**
     * A request for the change of $user from $oldEmail to $newEmail, made in the transaction that
     * makes the change (which holds the member's row lock), so neither is ever stored without the
     * other. $user carries the authenticator app as that locked row has it: a hash of its secret is
     * kept, to tell later whether the app is still this one, and only when the app was put in place
     * before the line (LOOKBACK_HOURS). With no hash no app outlives the undo. Returns the plain
     * token, this once.
     *
     * Null, with no request made, for a change that takes the account back to the old address of one
     * of its open requests: the member undoing the change by hand, on the account page. The address
     * left behind is then the one the account was moved to, so it gets no right to undo that, and the
     * rights given to other addresses since that request end. What was given to the address itself
     * stays open until it expires, for the rest of what use() does. An expired request says nothing
     * about who left which address: it neither withholds this right nor ends one.
     */
    public function issue(User $user, string $oldEmail, string $newEmail): ?string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A reversal request is made in the transaction that changes the email.');
        }

        $changedAt = now();
        // compared by the database, whose addresses ignore case
        $open = EmailChangeReversal::query()->where('user_id', $user->id)->whereNull('used_at')->where('expires_at', '>', $changedAt);
        $left = $open->clone()->where('old_email', $newEmail)->min('id');
        if ($left !== null) {
            $open->where('id', '>', $left)->where('old_email', '<>', $newEmail)->update(['used_at' => $changedAt]);

            return null;
        }

        $token = bin2hex(random_bytes(32));
        EmailChangeReversal::query()->create([
            'user_id' => $user->id,
            'old_email' => $oldEmail,
            'new_email' => $newEmail,
            'token_hash' => self::hash($token),
            'authenticator_hash' => self::trustedAuthenticatorHash($user, $changedAt),
            'changed_at' => $changedAt,
            'expires_at' => $changedAt->copy()->addHours(self::TTL_HOURS),
        ]);

        return $token;
    }

    /** The request $token still opens, or null (never why). Reads only. */
    public function find(#[\SensitiveParameter] string $token): ?EmailChangeReversal
    {
        return $this->usable($token)->first();
    }

    /**
     * Take the account back, in one transaction. Null, with nothing done, when find() would say null
     * or another use came first. Otherwise, whatever becomes of the address:
     *
     *  - the password stops working: it becomes the hash of random characters nobody sees, made by
     *    the configured hasher like any other;
     *  - with the password ends what was given out in the member's name, such as the connections of
     *    outside applications (PasswordChanged);
     *  - every session of the account ends, a support session included (on record), and the remember
     *    token changes. The new password hash alone signs every one of them out at its next request,
     *    so trouble in the device index never holds the rest back;
     *  - every support session the account started as another member ends, on record, and a support
     *    link it issued before no longer opens one (SupportSignIn::staffOf());
     *  - passkeys added from LOOKBACK_HOURS before the change on go, older ones stay for step two and
     *    replace the password only after passing it again. One added in the very second of that line goes
     *    too (times are kept to the second);
     *  - Google/Facebook links made or pointed at another profile from that line on go, older ones
     *    stay (counted to the second, as passkeys are);
     *  - the authenticator app stays when its secret is the one the account had at the change and was
     *    put in place before that line (issue() keeps no hash of a later one), and is asked for at the
     *    next sign-in as before. Any other app (added or moved to another phone from the line on, or
     *    with a secret that can no longer be read) goes completely, and sign-in then asks for a code
     *    mailed to the account's address;
     *  - the recovery codes always go: nothing tells who has seen them. A member whose app stayed signs
     *    in with it and makes new ones;
     *  - an invitation to the platform's staff the account sent, or sent again, from that line on and that
     *    nobody has accepted is withdrawn, on record; older ones stay. How many it sent from that line on
     *    were accepted by now, to the staff and to the websites it still has a role on, is on this undo's own
     *    record: whoever accepted stays, and is for a person to look at;
     *  - a sign-in code, a reset or invitation link and an email change waiting on the account go;
     *  - this request is used, and so are those of the account's LATER changes: their «old» address is
     *    one the account was moved to after this change, and must not take it back again. Requests of
     *    earlier changes keep working until they expire.
     *
     * Platform staff left without an app of their own (it goes this way, or was off already) do not get
     * the address back: whoever reads that mailbox would hold an account that opens every website. No
     * reset token is made, the account gets an address no mail can reach, its other requests end too,
     * and support gives it an address again.
     *
     * The address goes back unless another account holds it now (the unique users.email decides, so an
     * account taking it at this very moment is caught too). Then the account does not keep the changed
     * address either: it gets one no mail can reach (User::unreachableEmail()), so no reset link and no
     * sign-in code goes to anyone, and support gives it an address again. Only when the address went
     * back is a password reset token made for it, for the step that sets a new password.
     */
    public function use(#[\SensitiveParameter] string $token): ?EmailReversalResult
    {
        $found = $this->find($token);
        if ($found === null) {
            return null;
        }
        // Hashed before any lock: it is slow on purpose. The reset token's hash is not: the broker makes
        // it as it stores the token, in the same transaction as the rest, so the account never comes back
        // without one; it holds this one member's row for one hash longer.
        $password = Hash::make(Str::random(64));

        return DB::transaction(function () use ($token, $found, $password): ?EmailReversalResult {
            $user = User::query()->whereKey($found->user_id)->lockForUpdate()->first();
            $request = $user instanceof User ? $this->usable($token)->lockForUpdate()->first() : null;
            if (! $user instanceof User || $request === null) {
                return null;
            }

            $previousEmail = $user->email;
            $hadApp = $user->two_factor_confirmed_at !== null;
            $keepsApp = $this->sameAuthenticator($user, $request);
            // asked of the database now: a role given since an earlier answer in this process counts
            $staffWithoutApp = ! $keepsApp && $this->platform->hasAnyPlatformRole($user, PermissionRegistry::platformRoleNames());

            EmailChangeReversal::query()
                ->where('user_id', $user->id)
                ->when(! $staffWithoutApp, static fn (Builder $later): Builder => $later->where('id', '>=', $request->id))
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            // counted while the index still knows the password those devices signed in with
            $ended = $this->endSessions($user);
            // on record or not at all: nothing else ends these, they are signed in as other members
            $this->support->endOthers($user, null, 'staff_taken_back');

            $user->forceFill([
                'password' => $password,
                'two_factor_recovery_codes' => null,
                ...($keepsApp ? [] : ['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_secret_set_at' => null]),
            ]);
            $user->setRememberToken(Str::random(60));
            $user->save();
            event(new PasswordChanged($user));
            $since = self::doubtfulSince($request->changed_at);
            $passkeys = $this->passkeys->removeAddedSince($user, $since);
            $this->passkeys->requirePasswordFirst($user);
            $links = $this->removeLinkedSince($user, $since);

            if ($staffWithoutApp) {
                $this->withholdAddress($user);
            }
            $outcome = match (true) {
                $staffWithoutApp => EmailReversalOutcome::StaffWithoutApp,
                $this->giveBack($user, $request->old_email) => EmailReversalOutcome::Restored,
                default => EmailReversalOutcome::AddressTaken,
            };

            // an account that did not get its address back is found by the one it had until now
            $label = $outcome === EmailReversalOutcome::Restored ? $user->email : $previousEmail;
            $this->staffInvitations->handle($user, $label, $since);
            // after the withdrawal, which waits for an acceptance to the staff that is under way; one to a website
            // not committed yet is not counted
            $staffJoined = $this->quietly(fn (): int => $this->staffInvitations->accepted($user, $since));
            $websitesJoined = $this->quietly(fn (): array => $this->sentInvitations->accepted($user, $since));
            // They stay as they are; staff find each one in the activity log of this person (the owner's
            // address is in its row, not on the screen). One whose making is not finished is not counted.
            $websitesMade = $this->quietly(fn (): int => AuditLog::query()
                ->where('actor_id', $user->id)
                ->where('action', 'provisioning.site.provisioned')
                ->where('created_at', '>=', $since)
                ->distinct()
                ->count('site_id'));

            // Only the addresses this account had and has: another one may belong to someone else now.
            DB::table(Cast::string(config('auth.passwords.users.table'), 'password_reset_tokens'))
                ->whereIn('email', [$previousEmail, $user->email])
                ->delete();
            $this->dropCodes($user);
            // again once this is committed, for a request that made one in between
            DB::afterCommit(fn () => $this->dropCodes($user));

            Audit::record('identity.email.reversed', [
                'actor_id' => $user->id,
                'actor_label' => $label,
                'meta' => [
                    'outcome' => $outcome->value,
                    'passkeys_removed' => $passkeys,
                    'social_links_removed' => $links,
                    'authenticator_removed' => $hadApp && ! $keepsApp,
                    // null: not all could be ended (endSessions())
                    'devices_signed_out' => $ended,
                    // null: could not be read; 0 websites: none on those the account still has a role on.
                    // websites_created: those whose making was finished since the line, as is said above
                    'staff_invitations_accepted' => $staffJoined,
                    'website_invitations_accepted' => $websitesJoined['count'] ?? null,
                    'websites_created' => $websitesMade,
                    // the account is on more websites than were read: there may be more
                    ...($websitesJoined['moreSites'] ?? false ? ['website_invitations_accepted_partial' => true] : []),
                ],
            ]);

            return new EmailReversalResult(
                $outcome,
                $user,
                $previousEmail,
                $request->changed_at,
                $outcome === EmailReversalOutcome::Restored ? $this->resetToken($user) : null,
            );
        });
    }

    /**
     * Support gives an account use() left without an address one again, in one transaction and under
     * the same lock. Whoever asks proved who they are to support, and the address counts as verified.
     * The account is then as after use(): the password is one nobody knows, what was given out in the
     * member's name ends with it (PasswordChanged) and no passkey replaces it, every session of the account
     * and every support session it started ends, and every sign-in code, reset link, email change and
     * reversal request waiting on it goes. The member sets a password with «Quên mật khẩu». What use()
     * decided by its line (passkeys, links, the app, invitations to the staff) went then and is not
     * asked again.
     *
     * $record is the audit row's context (who did it and why); the row is written or nothing is.
     *
     * @param  array<string, mixed>  $record
     * @return string GIVEN, HAS_ADDRESS (it has an address by now) or IN_USE (another account holds $email);
     *                nothing is changed but on GIVEN
     */
    public function giveAddress(User $account, string $email, array $record): string
    {
        $password = Hash::make(Str::random(64));

        try {
            return DB::transaction(function () use ($account, $email, $record, $password): string {
                $user = User::query()->whereKey($account->getKey())->lockForUpdate()->first();
                if (! $user instanceof User || ! $user->hasNoAddress()) {
                    return self::HAS_ADDRESS;
                }

                $previousEmail = $user->email;
                // first, so a refused address ends nothing outside the database either
                $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save();

                // while the index still knows the password those devices signed in with
                $this->endSessions($user);
                $this->support->endOthers($user, null, 'staff_taken_back');
                $user->forceFill(['password' => $password]);
                $user->setRememberToken(Str::random(60));
                $user->save();
                event(new PasswordChanged($user));
                $this->passkeys->requirePasswordFirst($user);

                EmailChangeReversal::query()->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
                DB::table(Cast::string(config('auth.passwords.users.table'), 'password_reset_tokens'))
                    ->whereIn('email', [$previousEmail, $email])
                    ->delete();
                $this->dropCodes($user);
                DB::afterCommit(fn () => $this->dropCodes($user));
                Audit::recordOrFail('identity.email.given_back', $record);

                return self::GIVEN;
            });
        } catch (UniqueConstraintViolationException) {
            return self::IN_USE;
        }
    }

    /** Remove the requests that expired more than KEEP_DAYS ago, used or not. Returns how many. */
    public function purge(): int
    {
        return Cast::int(EmailChangeReversal::query()->where('expires_at', '<', now()->subDays(self::KEEP_DAYS))->delete());
    }

    /**
     * @return Builder<EmailChangeReversal>
     */
    private function usable(#[\SensitiveParameter] string $token): Builder
    {
        return EmailChangeReversal::query()
            ->where('token_hash', self::hash($token))
            ->whereNull('used_at')
            ->where('expires_at', '>', now());
    }

    private static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /** The line for a change made at $changedAt: what was added at it or later goes with the undo. */
    public static function doubtfulSince(CarbonInterface $changedAt): CarbonInterface
    {
        return $changedAt->copy()->subHours(self::LOOKBACK_HOURS);
    }

    /** authenticatorHash() of an app that was in place before the line of a change made at $changedAt; null for a later one. */
    private static function trustedAuthenticatorHash(User $user, CarbonInterface $changedAt): ?string
    {
        $setAt = $user->authenticatorSetAt();

        return $setAt !== null && $setAt->lessThan(self::doubtfulSince($changedAt)) ? self::authenticatorHash($user) : null;
    }

    /** SHA-256 of the secret of $user's confirmed app; null without one, or when it cannot be read. */
    private static function authenticatorHash(User $user): ?string
    {
        $secret = $user->two_factor_confirmed_at === null ? '' : ($user->authenticatorSecret() ?? '');

        return $secret === '' ? null : hash('sha256', self::AUTHENTICATOR_PREFIX.$secret);
    }

    /** Whether $user's app is the one $request keeps a hash of: the account's at the change, in place before the line. */
    private function sameAuthenticator(User $user, EmailChangeReversal $request): bool
    {
        $now = self::authenticatorHash($user);

        return $now !== null && $request->authenticator_hash !== null && hash_equals($request->authenticator_hash, $now);
    }

    /**
     * Removes the member's Google/Facebook links made at $since or later. Linking another profile of
     * the same provider rewrites the member's one row for it and leaves created_at, so a row rewritten
     * since counts too. Returns how many.
     */
    private function removeLinkedSince(User $user, CarbonInterface $since): int
    {
        return Cast::int(SocialIdentity::query()
            ->where('user_id', $user->id)
            ->where(static fn (Builder $link): Builder => $link->where('created_at', '>=', $since)->orWhere('updated_at', '>=', $since))
            ->delete());
    }

    /**
     * The address back to $email. False when another account holds it: the account then has an address
     * no mail can reach, unverified.
     */
    private function giveBack(User $user, string $email): bool
    {
        try {
            // its own savepoint: a refused address must not undo what was already done
            DB::transaction(static fn (): bool => $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save());

            return true;
        } catch (UniqueConstraintViolationException) {
            // forgets the refused address, which a later save would try to store again
            $this->withholdAddress($user->refresh());

            return false;
        }
    }

    /** Leaves the account an address no mail can reach, unverified. */
    private function withholdAddress(User $user): void
    {
        $user->forceFill(['email' => User::unreachableEmail(), 'email_verified_at' => null])->save();
    }

    /**
     * End every session the device index knows, the asking browser's own included. How many of the
     * member's devices that was; null when the index could not be read, or when one of them failed and the
     * rest ended (reported). Thrown on when the caller's own transaction went with it (OpenTransaction).
     */
    private function endSessions(User $user): ?int
    {
        $open = OpenTransaction::now();
        try {
            // a failed statement or a lock conflict there undoes its own savepoint alone
            return $this->devices->signOutOthers($user, '')['members'];
        } catch (Throwable $e) {
            $open->goneThrows($e);
            report($e);

            return null;
        }
    }

    /**
     * $work in its own savepoint, so a failed statement or a lock conflict there does not undo the rest;
     * null when it fails (reported): a number for the record is never worth leaving the account with whoever
     * changed its email. Whatever fails there, a query for another website too: the savepoint gives the
     * database its setting back, and SentInvitations leaves the website it entered. Only a failure that took
     * the caller's own transaction with it is thrown on.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T|null
     */
    private function quietly(Closure $work): mixed
    {
        $open = OpenTransaction::now();
        try {
            return DB::transaction($work);
        } catch (Throwable $e) {
            $open->goneThrows($e);
            report($e);

            return null;
        }
    }

    private function dropCodes(User $user): void
    {
        $this->signInCodes->invalidate($user);
        $this->emailChanges->drop($user);
    }

    private function resetToken(User $user): string
    {
        $broker = Password::broker();
        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('The reset broker is not a token password broker.');
        }

        return $broker->createToken($user);
    }
}
