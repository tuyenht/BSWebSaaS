<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Listeners;

use App\Modules\Identity\Events\PasswordChanged;
use App\Modules\Mcp\Actions\EndTokens;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * A new password ends every connection the person allowed, on every website. The applications and their tokens
 * are platform-wide, so no website is entered; the websites' own rows stay as they are, and a connection whose
 * application was stopped counts as ended everywhere.
 */
final readonly class StopConnectionsOnPasswordChange
{
    public function __construct(private EndTokens $tokens) {}

    public function handle(PasswordChanged $event): void
    {
        DB::transaction(function () use ($event): void {
            $theirs = Passport::client()->newQuery()->where('revoked', false)
                ->where(static fn (Builder $given): Builder => $given
                    ->whereIn('id', Passport::token()->newQuery()->select('client_id')->where('user_id', $event->user->id))
                    ->orWhereIn('id', Passport::authCode()->newQuery()->select('client_id')->where('user_id', $event->user->id)))
                ->orderBy('id')->lockForUpdate()->pluck('id')->all();
            if ($theirs === []) {
                return;
            }

            Passport::client()->newQuery()->whereKey($theirs)->update(['revoked' => true]);
            $this->tokens->of(array_values(array_filter($theirs, is_string(...))));
        });
    }
}
