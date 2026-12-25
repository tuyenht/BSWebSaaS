<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyCheck;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Str;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Signing in with a passkey INSTEAD of the password and the second step: the passkey is something the
 * person has, and the device checked who is using it (PIN, fingerprint or face; required in the options
 * and read from the signed answer). A passkey at step two is PasskeySignIn, unchanged by this.
 *
 * Two ways in, one challenge: with no email typed (the browser offers the passkeys it holds for this
 * host), or with an email typed first. The options are the same for both, and for every email: they list
 * no passkeys and nothing is looked up, so neither the answer nor its timing tells whether an email has
 * an account or a passkey here. The email is kept with the challenge and compared once the passkey has
 * proved whose it is. A passkey its device did not store as discoverable (some security keys) is
 * therefore not offered here; it keeps working at step two.
 *
 * The caller (Livewire\Concerns\PasskeyInsteadOfPassword) checks the switch, the ceilings and the bot
 * check first, as the password form does, takes the challenge and counts the try. Here, in the password
 * form's order and with its answers:
 * - on the console, whoever is not platform staff is refused like a wrong passkey, on record as there;
 * - on a website, platform staff are refused like a wrong passkey;
 * - platform staff with a passkey that may be copied to another device are told so;
 * - a passkey that has not passed step two since the account got its password, or whose device had never checked
 *   the person when it was made or at step two, is told to sign in the ordinary way first; this answer's own
 *   check does not count (PasskeyService::verifyPrimary());
 * - the ceilings are cleared only after those four;
 * - an email not verified yet signs nobody in (PasskeyFirstResult::EmailUnverified).
 * Wrong codes at step two (SecondFactorGuesses) neither pause this way, as a passkey cannot be guessed,
 * nor are forgotten by it.
 * Whether the person may enter this website is asked where it is after a password (EnsureTenantMember).
 *
 * Whether a passkey may be copied is told by a flag in the signed answer, which must equal the one kept
 * since the passkey was made, if one is kept.
 */
final readonly class PasskeyFirstSignIn
{
    public const string FACTOR = 'passkey_primary';

    public function __construct(
        private PasskeyService $passkeys,
        private PlatformAccess $platform,
    ) {}

    /** The options for the browser's prompt, whoever $email belongs to (null: none typed). */
    public function options(?string $email): string
    {
        return $this->passkeys->primaryOptions(request()->getHost(), $email);
    }

    /** The email typed before the pending prompt, or null. */
    public function typedEmail(): ?string
    {
        return $this->passkeys->primaryEmail();
    }

    /** Takes the challenge of the pending prompt, which attempt() needs; null when it is no longer good. */
    public function takeChallenge(): ?PublicKeyCredentialRequestOptions
    {
        return $this->passkeys->takePrimaryChallenge(request()->getHost());
    }

    /** Checks the browser's answer to $challenge; $ceilings already counted this try. */
    public function attempt(PublicKeyCredentialRequestOptions $challenge, string $response, ?string $email, SignInCeilings $ceilings): PasskeyFirstOutcome
    {
        $host = request()->getHost();
        $proof = $this->passkeys->verifyPrimary($host, $challenge, $response);
        $user = $proof->user;

        if ($proof->check === PasskeyCheck::Unknown) {
            $this->failed($email, 'passkey_unknown');

            return new PasskeyFirstOutcome(PasskeyFirstResult::RemovedKey, rpId: $host, credentialId: $this->passkeys->credentialIdOf($response));
        }
        if ($proof->check === PasskeyCheck::NotUserVerified) {
            $this->failed($email, 'passkey_not_user_verified');

            return new PasskeyFirstOutcome(PasskeyFirstResult::NotUserVerified);
        }
        if ($proof->check !== PasskeyCheck::Passed || ! $user instanceof User) {
            return $this->refused($email);
        }
        if ($email !== null && Str::lower($email) !== Str::lower($user->email)) {
            return $this->refused($email, 'passkey_other_account', $user);
        }

        $staff = $this->platform->isOperator($user);
        if (AdminPlane::isPlatform() && ! $staff) {
            Audit::record('auth.login.platform_denied', [
                'actor_label' => $user->email,
                'meta' => ['user_id' => $user->getAuthIdentifier()],
            ]);

            return new PasskeyFirstOutcome(PasskeyFirstResult::Refused);
        }
        if (! AdminPlane::isPlatform() && $staff) {
            return $this->refused($email, holder: $user);
        }
        if ($staff && ! $proof->deviceBound) {
            $this->failed($user->email, 'passkey_synced');

            return new PasskeyFirstOutcome(PasskeyFirstResult::SyncedKey);
        }
        if (! $proof->firstFactor) {
            $this->failed($user->email, 'passkey_needs_password');

            return new PasskeyFirstOutcome(PasskeyFirstResult::NeedsPassword);
        }

        $ceilings->passed();

        if (! $user->hasVerifiedEmail()) {
            $this->failed($user->email, 'email_unverified');
            SignInVerificationMail::send($user);

            return new PasskeyFirstOutcome(PasskeyFirstResult::EmailUnverified);
        }

        // A step begun earlier in this session (a password, Google or Facebook) had no part in this one.
        PassedFirstStep::end();
        SignInFinish::complete($user, self::FACTOR);

        return new PasskeyFirstOutcome(PasskeyFirstResult::SignedIn);
    }

    /** $holder: whose passkey it proved to be, for the platform's record alone; the browser is never told. */
    private function refused(?string $label, string $reason = 'passkey_refused', ?User $holder = null): PasskeyFirstOutcome
    {
        $this->failed($label, $reason, $holder);

        return new PasskeyFirstOutcome(PasskeyFirstResult::Refused);
    }

    private function failed(?string $label, string $reason, ?User $holder = null): void
    {
        Audit::record('auth.login.failed', [
            'actor_label' => $label,
            'meta' => ['reason' => $reason, ...($holder === null ? [] : ['user_id' => $holder->getAuthIdentifier()])],
        ]);
    }
}
