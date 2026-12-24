<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use Laravel\Passport\Bridge\RefreshTokenRepository as PassportRefreshTokenRepository;
use Laravel\Passport\Passport;

/** Refresh tokens. The row is held until the renewal commits: a second renewal waits, then finds it used. */
final class RefreshTokenRepository extends PassportRefreshTokenRepository
{
    private const int TOGETHER_SECONDS = 60;

    /** A row that is gone was used too: the daily purge removes a renewed one before it would have lapsed. */
    #[\Override]
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        $token = Passport::refreshToken()->newQuery()->whereKey($tokenId)->lockForUpdate()->first(['id', 'revoked']);

        return $token === null || $token->getAttribute('revoked') === true;
    }

    /** Whether a used token was used in the last minute. The renewal marks its access token's row, which has the time. */
    public function justRenewed(string $tokenId): bool
    {
        return Passport::token()->newQuery()
            ->whereIn('id', Passport::refreshToken()->newQuery()->select('access_token_id')->whereKey($tokenId))
            ->where('updated_at', '>', now()->subSeconds(self::TOGETHER_SECONDS))
            ->exists();
    }
}
