<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;

/**
 * Adding and removing a passkey from «Tài khoản của tôi», on the host the page is open on, with the
 * change on record (`auth.passkey.added` / `auth.passkey.removed`, the host as detail).
 *
 * The screen that calls this must first ask for the member's password, as it does before the
 * authenticator app is turned off or its recovery codes are renewed: a session left open must not be
 * enough to plant a passkey. Called once the owner's design for the passkey section exists.
 */
final readonly class AccountPasskeys
{
    public function __construct(private PasskeyService $passkeys) {}

    public function options(User $user): string
    {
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
        }

        return $passkey;
    }

    public function remove(User $user, string $ulid): bool
    {
        $passkey = $this->passkeys->remove($user, $ulid);
        if ($passkey === null) {
            return false;
        }

        Audit::record('auth.passkey.removed', [
            'actor_id' => $user->getKey(),
            'actor_label' => $user->email,
            'meta' => ['hostname' => $passkey->rp_id],
        ]);

        return true;
    }
}
