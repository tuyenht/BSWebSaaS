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
use App\Modules\Tenancy\Context\SiteTime;

/**
 * Adding and removing a passkey from «Tài khoản của tôi», on the host the page is open on, with the
 * change on record (`auth.passkey.added` / `auth.passkey.removed`, the host as detail) and told to
 * the member in the bell and by mail (the locked security notice the app's changes use), so a new
 * way to sign in is never added quietly.
 *
 * Adding starts with the member's password (ConfirmIdentity, with its own try limit), as turning
 * the app off does: only then is a challenge made, and add() accepts nothing without one, so a
 * session left open is not enough to plant a passkey. A member with no password (Google/Facebook
 * only) sets one first. Removing works on this host's passkeys only. Called once the owner's
 * design for the passkey section exists.
 */
final readonly class AccountPasskeys
{
    public function __construct(private PasskeyService $passkeys) {}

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

    public function add(User $user, string $response, ?string $name = null): ?Passkey
    {
        $passkey = $this->passkeys->register($user, request()->getHost(), $response, $name);
        if ($passkey !== null) {
            Audit::record('auth.passkey.added', [
                'actor_id' => $user->getKey(),
                'actor_label' => $user->email,
                'meta' => ['hostname' => $passkey->rp_id],
            ]);
            $this->tell($user, true, $passkey->rp_id);
        }

        return $passkey;
    }

    public function remove(User $user, string $ulid): bool
    {
        $passkey = $this->passkeys->remove($user, request()->getHost(), $ulid);
        if ($passkey === null) {
            return false;
        }

        Audit::record('auth.passkey.removed', [
            'actor_id' => $user->getKey(),
            'actor_label' => $user->email,
            'meta' => ['hostname' => $passkey->rp_id],
        ]);
        $this->tell($user, false, $passkey->rp_id);

        return true;
    }

    private function tell(User $user, bool $added, string $host): void
    {
        $user->notify((new TwoFactorDisabledNotification(
            app(SiteTime::class)->now()->format('d/m/Y H:i'),
            passkeyAdded: $added,
            host: $host,
        ))->forCurrentSite());
    }
}
