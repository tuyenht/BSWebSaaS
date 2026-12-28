<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use App\Modules\Mcp\Exceptions\TokenReused;
use App\Modules\Shared\Support\Cast;
use Laravel\Passport\Bridge\AuthCodeRepository as PassportAuthCodeRepository;
use Laravel\Passport\Passport;

/** One-time codes. The row is held until the exchange commits: a second exchange waits, then finds it used. */
final class AuthCodeRepository extends PassportAuthCodeRepository
{
    /** @throws TokenReused */
    #[\Override]
    public function isAuthCodeRevoked(string $codeId): bool
    {
        $code = Passport::authCode()->newQuery()->whereKey($codeId)->lockForUpdate()->first(['id', 'client_id', 'revoked']);
        if ($code === null) {
            return true;
        }

        return $code->getAttribute('revoked') === true ? throw new TokenReused(Cast::string($code->getAttribute('client_id'))) : false;
    }
}
