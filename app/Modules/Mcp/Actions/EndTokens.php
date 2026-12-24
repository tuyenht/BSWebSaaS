<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use Laravel\Passport\Passport;

/**
 * Ends every access and refresh token of some applications. The caller holds the applications' rows locked, so
 * an exchange running now has committed its tokens before they are looked for, or waits until this is done.
 */
final readonly class EndTokens
{
    /**
     * @param  list<string>  $clientIds
     * @return int how many still worked
     */
    public function of(array $clientIds): int
    {
        $tokens = Passport::token()->newQuery()->whereIn('client_id', $clientIds);

        return Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))->where('revoked', false)->update(['revoked' => true])
            + (clone $tokens)->where('revoked', false)->update(['revoked' => true]);
    }
}
