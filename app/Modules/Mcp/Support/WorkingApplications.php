<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laravel\Passport\Passport;

/**
 * What an application needs so that it can still work: a token, or the renewal of one, that has neither ended
 * nor been ended. The one place that says so for every count of connections in use. Whether the application or
 * the website's row is stopped is asked beside it.
 */
final class WorkingApplications
{
    /**
     * The access tokens that keep an application working, each with its client_id and user_id.
     *
     * @return Builder<covariant Model>
     */
    public static function tokens(): Builder
    {
        $good = static fn (Builder $token): Builder => $token->where('revoked', false)->where('expires_at', '>', now());

        return Passport::token()->newQuery()->where(static fn (Builder $either): Builder => $either
            ->where($good)
            ->orWhereExists($good(Passport::refreshToken()->newQuery())->whereColumn('access_token_id', 'oauth_access_tokens.id')));
    }
}
