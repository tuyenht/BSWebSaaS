<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passwords;

use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Contracts\Auth\CanResetPassword;

/**
 * The tokens of website owner invitations, kept in the reset token table (one row per email, as a
 * reset token) but hashed apart: the stored hash is of the token with a prefix only this class adds.
 * A reset token therefore never passes here, and an invitation token never passes the reset broker,
 * so the longer life of an invitation never reaches a reset link.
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
