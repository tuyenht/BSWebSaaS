<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use App\Modules\Shared\Contracts\OutsideConnections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * Ends every connection a person allowed, on every website, for good. The applications and their tokens are
 * platform-wide, so no website is entered; the websites' own rows and logs stay as they are, and a connection
 * whose application was stopped counts as ended everywhere. The caller holds the person's row: a consent or an
 * exchange on its way has written its code or token by then, or finds the application stopped.
 */
final readonly class EndConnectionsOfPerson implements OutsideConnections
{
    public function __construct(private EndTokens $tokens) {}

    /**
     * An application counts while it is not stopped and holds a token, or the renewal of one, that has neither
     * ended nor been ended. One that only has a code it did not trade yet does not count, though it is ended too.
     * What merely refuses calls for a while (connections switched off, the authenticator app off) changes nothing here.
     */
    #[\Override]
    public function countOf(int $userId): int
    {
        $good = static fn (Builder $token): Builder => $token->where('revoked', false)->where('expires_at', '>', now());
        $held = Passport::token()->newQuery()->select('client_id')->where('user_id', $userId)
            ->where(static fn (Builder $either): Builder => $either
                ->where($good)
                ->orWhereExists($good(Passport::refreshToken()->newQuery())->whereColumn('access_token_id', 'oauth_access_tokens.id')));

        return Passport::client()->newQuery()->where('revoked', false)->whereIn('id', $held)->count();
    }

    #[\Override]
    public function endAllOf(int $userId): int
    {
        return DB::transaction(function () use ($userId): int {
            $theirs = Passport::client()->newQuery()->where('revoked', false)
                ->where(static fn (Builder $given): Builder => $given
                    ->whereIn('id', Passport::token()->newQuery()->select('client_id')->where('user_id', $userId))
                    ->orWhereIn('id', Passport::authCode()->newQuery()->select('client_id')->where('user_id', $userId)))
                ->orderBy('id')->lockForUpdate()->pluck('id')->all();
            if ($theirs === []) {
                return 0;
            }

            $worked = $this->countOf($userId);
            Passport::client()->newQuery()->whereKey($theirs)->update(['revoked' => true]);
            $this->tokens->of(array_values(array_filter($theirs, is_string(...))));

            return $worked;
        });
    }
}
