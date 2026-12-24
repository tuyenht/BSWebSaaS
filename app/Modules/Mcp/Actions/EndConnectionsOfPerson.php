<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * Ends every connection a person allowed, on every website, for good. The applications and their tokens are
 * platform-wide, so no website is entered; the websites' own rows and logs stay as they are, and a connection
 * whose application was stopped counts as ended everywhere. The caller holds the person's row: a consent or an
 * exchange on its way has written its code or token by then, or finds the application stopped.
 */
final readonly class EndConnectionsOfPerson
{
    public function __construct(private EndTokens $tokens) {}

    public function handle(int $userId): void
    {
        DB::transaction(function () use ($userId): void {
            $theirs = Passport::client()->newQuery()->where('revoked', false)
                ->where(static fn (Builder $given): Builder => $given
                    ->whereIn('id', Passport::token()->newQuery()->select('client_id')->where('user_id', $userId))
                    ->orWhereIn('id', Passport::authCode()->newQuery()->select('client_id')->where('user_id', $userId)))
                ->orderBy('id')->lockForUpdate()->pluck('id')->all();
            if ($theirs === []) {
                return;
            }

            Passport::client()->newQuery()->whereKey($theirs)->update(['revoked' => true]);
            $this->tokens->of(array_values(array_filter($theirs, is_string(...))));
        });
    }
}
