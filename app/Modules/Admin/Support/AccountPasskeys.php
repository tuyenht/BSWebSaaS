<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Actions\ConfirmIdentity;
use App\Modules\Identity\Actions\IdentityCheck;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\OutsideConnections;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Support\Facades\DB;

/**
 * Adding, renaming and removing a passkey, on the host the page is open on, with the change on
 * record (`auth.passkey.added` / `.renamed` / `.removed`, the host as detail). Adding and removing
 * are also told to the member in the bell and by mail (the locked security notice the app's
 * changes use), so a new way to sign in is never added quietly. So is the moment a passkey made without a
 * fingerprint, face or PIN comes to sign in alone (tellSignsInAlone()).
 *
 * Adding starts in one of two ways, and add() accepts nothing without one of their challenges, so
 * a session left open is not enough to plant a passkey:
 * - «Tài khoản của tôi»: options() asks for the member's password every time (ConfirmIdentity,
 *   with its own try limit), as turning the app off does. A member with no password sets one first.
 * - Right after sign-in: passing step two WITH A CODE (app, recovery or emailed code) leaves a
 *   one-time grant in the session (grantAfterSignIn(), FRESH_GRANT) for FRESH_SECONDS, bound to
 *   the member, their password and address of that moment, and the host; optionsAfterSignIn()
 *   spends it, so the offer to add a passkey needs no second password. A passkey sign-in leaves no
 *   grant. The add is on record with context `after_sign_in`.
 *
 * Nothing here works in a support session (staff signed in as the member): sign-in ways are
 * never changed on someone's behalf.
 */
final readonly class AccountPasskeys
{
    /** The session key of the one-time grant to add a passkey right after sign-in. */
    public const string FRESH_GRANT = 'auth.fresh_passkey';

    /** How long the grant lasts after step two (seconds): the passkey challenge's own life. */
    public const int FRESH_SECONDS = PasskeyService::TTL;

    public const string AFTER_SIGN_IN = 'after_sign_in';

    public function __construct(private PasskeyService $passkeys, private OutsideConnections $connections) {}

    /**
     * Called by the second-step screens when a code passed: the member may add a passkey on this
     * host without typing the password again, once, within FRESH_SECONDS.
     */
    public static function grantAfterSignIn(User $user): void
    {
        session()->put(self::FRESH_GRANT, [
            'user' => $user->id,
            'account' => $user->signInFingerprint(),
            'host' => request()->getHost(),
            'until' => now()->getTimestamp() + self::FRESH_SECONDS,
        ]);
    }

    /** The options for navigator.credentials.create() once the password is right, else why not. */
    public function options(User $user, string $password): string|IdentityCheck
    {
        $check = app(ConfirmIdentity::class)->password($user, $password);
        if ($check !== IdentityCheck::Confirmed) {
            // a challenge made after an earlier right password does not outlive a wrong one
            session()->forget(PasskeyService::REGISTER);

            return $check;
        }

        return $this->passkeys->registrationOptions($user, request()->getHost());
    }

    /**
     * The options for navigator.credentials.create() right after sign-in, without the password:
     * only with this member's grant for this host, not run out, while the account signs in the way it
     * did then (User::signInFingerprint()), and never in a support session.
     * The grant is taken first, whatever the outcome, so it is used once. Null when refused.
     */
    public function optionsAfterSignIn(User $user): ?string
    {
        $grant = session()->pull(self::FRESH_GRANT);
        $host = request()->getHost();
        if (! is_array($grant)
            || ($grant['user'] ?? null) !== $user->id
            || ! $user->signsInAs(Cast::string($grant['account'] ?? null))
            || ($grant['host'] ?? null) !== $host
            || Cast::int($grant['until'] ?? null) < now()->getTimestamp()
            || app(SupportSession::class)->active()) {
            return null;
        }

        return $this->passkeys->registrationOptions($user, $host, self::AFTER_SIGN_IN);
    }

    /**
     * Keeps the passkey the browser made for one of the challenges above: $afterSignIn says which
     * one the caller began (the offer right after sign-in, or the account screen), and a challenge
     * of the other kind is refused. With no name, it is called after its provider, else after the
     * device the browser says it runs on.
     *
     * $discoverable is what the browser's script says of the new passkey: only true and false count, anything
     * else is «it did not say» (null) and refuses nothing.
     *
     * @throws PasswordReplaced the account no longer has the password $user was loaded with
     */
    public function add(User $user, string $response, ?string $name = null, bool $afterSignIn = false, mixed $discoverable = null): ?Passkey
    {
        if (app(SupportSession::class)->active()) {
            session()->forget(PasskeyService::REGISTER);

            return null;
        }

        // Each way in finishes only the challenge it began: the account screen (password, no
        // context) never spends a challenge the after-sign-in offer opened, nor one of any other kind.
        $context = $this->passkeys->registrationContext();
        if ($context !== ($afterSignIn ? self::AFTER_SIGN_IN : null)) {
            session()->forget(PasskeyService::REGISTER);

            return null;
        }

        $passkey = $this->passkeys->register($user, request()->getHost(), $response, $name, (string) request()->userAgent(), is_bool($discoverable) ? $discoverable : null);
        if ($passkey !== null) {
            Audit::record('auth.passkey.added', [
                'actor_id' => $user->getKey(),
                'actor_label' => $user->email,
                'meta' => array_filter([
                    'hostname' => $passkey->rp_id,
                    'context' => $context === self::AFTER_SIGN_IN ? $context : null,
                ]),
            ]);
            $this->tell($user, true, $passkey);
        }

        return $passkey;
    }

    /**
     * Renames one of the member's own passkeys on this host. The name is trimmed and must then be
     * 1 to 80 characters; false when it is not, or there is no such passkey.
     */
    public function rename(User $user, string $ulid, string $name): bool
    {
        $name = (string) preg_replace('/^\s+|\s+$/u', '', $name);
        $length = mb_strlen($name);
        if ($length < 1 || $length > 80 || preg_match('/\p{Cc}/u', $name) !== 0 || app(SupportSession::class)->active()) {
            return false;
        }

        $passkey = $this->passkeys->rename($user, request()->getHost(), $ulid, $name);
        if ($passkey === null) {
            return false;
        }

        Audit::record('auth.passkey.renamed', [
            'actor_id' => $user->getKey(),
            'actor_label' => $user->email,
            'meta' => ['hostname' => $passkey->rp_id],
        ]);

        return true;
    }

    /**
     * Removes one of the member's own passkeys on this host. Null when there is no such passkey;
     * else the passkeys this host still accepts for the member, for the browser's
     * signalAllAcceptedCredentials() (AcceptedPasskeys::toArray()).
     *
     * Every outside application the member let into a website stops with it, as with a new password: the
     * removal and the end of the connections are saved together or not at all. Its line in the log goes with
     * them, but a line that cannot be written (reported) does not keep the passkey of a lost device alive;
     * only a lock conflict there undoes all of it. The member's row is held first, as everywhere connections
     * end, so of two removals sent together one finds nothing.
     */
    public function remove(User $user, string $ulid): ?AcceptedPasskeys
    {
        $host = request()->getHost();
        if (app(SupportSession::class)->active()) {
            return null;
        }

        return DB::transaction(function () use ($user, $host, $ulid): ?AcceptedPasskeys {
            User::query()->whereKey($user->id)->lockForUpdate()->first(['id']);
            $passkey = $this->passkeys->remove($user, $host, $ulid);
            if ($passkey === null) {
                return null;
            }

            $ended = $this->connections->endAllOf($user->id);
            Audit::record('auth.passkey.removed', [
                'actor_id' => $user->getKey(),
                'actor_label' => $user->email,
                'meta' => ['hostname' => $passkey->rp_id, ...($ended > 0 ? ['connections_ended' => $ended] : [])],
            ]);
            $this->tell($user, false, $passkey);

            return new AcceptedPasskeys($host, PasskeyService::userHandle($user), $this->passkeys->credentialIds($user, $host), $ended);
        });
    }

    /**
     * Tells the member that $passkey, just raised at step two (PasskeyStepTwoProof::$raised), signs in without the
     * password from now on. Says nothing where it does not: the switch is off, or it is a synced one on the console.
     */
    public function tellSignsInAlone(User $user, Passkey $passkey): void
    {
        $this->tell($user, null, $passkey);
    }

    /** $added: the passkey was added (true), removed (false), or is one the member had that now signs in alone (null). */
    private function tell(User $user, ?bool $added, Passkey $passkey): void
    {
        $console = AdminPlane::isPlatform();
        // where the switch is on, the mail says the passkey signs in without the password, if this one may
        $alone = $added !== false && $passkey->mayReplacePassword($console) && app(PasskeyFirstSwitch::class)->on();
        if ($added === null && ! $alone) {
            return;
        }

        // at sign-in the page's language says little of the member's own; on the account page it is theirs
        $locale = $added === null ? $user->preferredLocale() : null;
        (new TwoFactorDisabledNotification(
            app(SiteTime::class)->now()->format('d/m/Y H:i'),
            passkeyAdded: $added,
            host: $passkey->rp_id,
            passkeyAlone: $alone,
            onConsole: $console,
            // after the commit: nobody is told of a passkey change that was rolled back
        ))->forCurrentSite()->locale($locale ?? app()->getLocale())->tellAfterCommit($user);
    }
}
