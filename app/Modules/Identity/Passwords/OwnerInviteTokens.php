<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passwords;

use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Contracts\Auth\CanResetPassword;

/**
 * The tokens of website owner invitations, kept in the reset token table (one row per email, as a
 * reset token: a new reset request for that email replaces a pending invitation, and the other way
 * round) but hashed apart: the stored hash is of the token with a prefix only this class adds.
 *
 * A reset token therefore never passes here, so a reset link never gets an invitation's longer life,
 * and the token an invitation mails never passes the reset broker as it is. The reset broker does
 * accept that token with the prefix written before it (the stored hash is of exactly that), but only
 * within its own hour from when the invitation was made: it reads the row's age against its own
 * expiry. Only the holder of the mailed token can do so, and it gets no more than the invitation link
 * already gives: setting that account's password.
 */
final class OwnerInviteTokens extends DatabaseTokenRepository
{
    private const string DOMAIN = 'owner-invite|';

    /**
     * @param  string  $email
     * @param  string  $token
     * @return array<mixed>
     */
    protected function getPayload($email, #[\SensitiveParameter] $token)
    {
        return parent::getPayload($email, self::DOMAIN.$token);
    }

    /**
     * @param  string  $token
     */
    public function exists(CanResetPassword $user, #[\SensitiveParameter] $token)
    {
        return parent::exists($user, self::DOMAIN.$token);
    }
}
