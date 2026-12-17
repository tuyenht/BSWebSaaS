<?php

declare(strict_types=1);

namespace App\Modules\Identity\Security;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * Where a member's account stands on the three security steps, from data already on hand: whether
 * they hold a passkey on this address, whether step two is the authenticator app (otherwise the
 * emailed code) and how many recovery codes are left. The one source the account menu's reminder
 * and «Tài khoản của tôi › Bảo mật» both read (AccountSecurity builds it); nothing here asks the
 * database.
 */
final readonly class SecurityCheck
{
    /** Below this many recovery codes left, a new set is recommended. */
    public const int FEW_CODES = 3;

    public function __construct(
        public bool $hasPasskey,
        public bool $appOn,
        public int $codesLeft,
    ) {}

    /** The member's state, given whether they hold a passkey on this address (the only fact read elsewhere). */
    public static function of(User $user, bool $hasPasskey): self
    {
        $appOn = $user->two_factor_confirmed_at !== null;

        return new self($hasPasskey, $appOn, $appOn ? self::codesLeft($user) : 0);
    }

    /**
     * Recovery codes left. A stored set that no longer decrypts (an app key changed without the old
     * one kept) counts as none: those codes cannot be used, so a new set is the right advice, and the
     * reminder every admin page draws must never turn that into an error page.
     */
    private static function codesLeft(User $user): int
    {
        try {
            return count(Cast::strings($user->two_factor_recovery_codes));
        } catch (DecryptException) {
            return 0;
        }
    }

    /**
     * What is left to do, safest first.
     *
     * @return list<SecurityTask>
     */
    public function todo(): array
    {
        $todo = [];
        if (! $this->hasPasskey) {
            $todo[] = SecurityTask::Passkey;
        }
        if (! $this->appOn) {
            $todo[] = SecurityTask::AuthenticatorApp;
        }
        if ($this->fewCodes()) {
            $todo[] = SecurityTask::RecoveryCodes;
        }

        return $todo;
    }

    /** Whether $task is still to do. */
    public function needs(SecurityTask $task): bool
    {
        return in_array($task, $this->todo(), true);
    }

    /** The authenticator app is on and fewer than FEW_CODES recovery codes are left. */
    public function fewCodes(): bool
    {
        return $this->appOn && $this->codesLeft < self::FEW_CODES;
    }

    /**
     * Whether the account still leans on something weak (warning level): step two is the emailed
     * code, or recovery codes are running out. A missing passkey alone is a tip, not a warning.
     */
    public function warns(): bool
    {
        return ! $this->appOn || $this->fewCodes();
    }
}
