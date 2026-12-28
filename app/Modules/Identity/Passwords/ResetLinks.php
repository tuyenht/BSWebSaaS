<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passwords;

use App\Modules\Shared\Support\Cast;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\DatabaseManager;

/**
 * What the reset page may say about an ordinary reset link (the default `auth.passwords` broker)
 * beyond «it does not work»: how long such a link lives, and whether a link the broker turned down
 * is this account's latest one, refused only for its age.
 *
 * Only the holder of the mailed token can learn the second, so it tells nobody whether an address
 * has an account. Nothing here marks a link as used: a reset deletes its row, which leaves a used
 * link looking like a wrong one.
 */
final readonly class ResetLinks
{
    public function __construct(
        private Repository $config,
        private DatabaseManager $db,
        private Hasher $hasher,
    ) {}

    /** How long an ordinary reset link is valid, in minutes. */
    public function minutes(): int
    {
        return max(1, Cast::int($this->config->get('auth.passwords.'.$this->broker().'.expire'), 60));
    }

    /**
     * The token is the one this account's link row was made with: read only, never spends it.
     * Asked after the broker refused the token, a match means the row's age refused it.
     */
    public function onlyAgeRefuses(CanResetPassword $user, #[\SensitiveParameter] string $token): bool
    {
        $stored = $this->db->connection()
            ->table(Cast::string($this->config->get('auth.passwords.'.$this->broker().'.table'), 'password_reset_tokens'))
            ->where('email', $user->getEmailForPasswordReset())
            ->value('token');

        return is_string($stored) && $token !== '' && $this->hasher->check($token, $stored);
    }

    private function broker(): string
    {
        return Cast::string($this->config->get('auth.defaults.passwords'), 'users');
    }
}
