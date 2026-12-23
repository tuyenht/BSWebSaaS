<?php

use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailReversalOutcome;
use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Undoing an email change under real races. The member's row is locked first, as a change of email
 * does, and the request is read again under that lock: two uses at once run one after the other, and
 * a use at the same moment as another change of email waits for it, then undoes that one too.
 *
 * PHP runs one statement at a time, so a race is staged on two real connections: the first piece of
 * work runs on pgsql_admin in a transaction left open, the second on the app connection with a short
 * lock_timeout, where it waits on the member's row and times out; the statement it waited in says
 * which lock came first.
 */

beforeEach(function (): void {
    Notification::fake();
    DB::connection('pgsql_admin')->statement('truncate email_change_reversals restart identity');
});

/** Moves $user to a new address; the plain token that undoes it. */
function erraChange(User $user): string
{
    return DB::transaction(function () use ($user): string {
        $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $from = $locked->email;
        $to = 'erra-'.Str::lower(Str::random(12)).'@example.test';
        $locked->forceFill(['email' => $to])->save();

        return app(EmailChangeReversals::class)->issue($locked, $from, $to);
    });
}

/** A use on the app connection that gives up on a lock quickly: the outcome, 'nothing' or what it waited for. */
function erraUseOnApp(string $token): string
{
    try {
        return DB::connection('pgsql')->transaction(function () use ($token): string {
            DB::connection('pgsql')->statement("set local lock_timeout = '300ms'");

            return app(EmailChangeReversals::class)->use($token)->outcome->value ?? 'nothing';
        });
    } catch (QueryException $e) {
        $first = preg_match('/^select \* from "users" where .* for update$/', $e->getSql()) === 1 ? 'the member' : $e->getSql();

        return $e->getCode() === '55P03' ? 'waits for '.$first : $e->getMessage();
    }
}

/**
 * Runs $first on a second connection (the services' default one meanwhile), then $meanwhile on the
 * app connection while the first is still open, then commits the first.
 *
 * @return array{0: mixed, 1: mixed}
 */
function erraWhileOpen(Closure $first, Closure $meanwhile): array
{
    $default = DB::getDefaultConnection();
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    try {
        DB::setDefaultConnection('pgsql_admin');
        $done = $first();
        DB::setDefaultConnection($default);
        $seen = $meanwhile();
        $admin->commit();
    } catch (Throwable $e) {
        $admin->rollBack();
        throw $e;
    } finally {
        DB::setDefaultConnection($default);
    }

    return [$done, $seen];
}

it('lets only one of two uses at the same time through', function (): void {
    $user = User::factory()->create(['email' => 'erra-'.Str::lower(Str::random(12)).'@example.test', 'password' => Hash::make('old-password-123')]);
    $email = $user->email;
    $token = erraChange($user);

    [$first, $second] = erraWhileOpen(
        fn () => app(EmailChangeReversals::class)->use($token)?->outcome,
        fn () => erraUseOnApp($token),
    );
    $password = $user->fresh()->password;

    expect($first)->toBe(EmailReversalOutcome::Restored)
        ->and($second)->toBe('waits for the member')
        ->and(erraUseOnApp($token))->toBe('nothing')
        ->and($user->fresh()->email)->toBe($email)
        ->and($user->fresh()->password)->toBe($password);
});

it('waits for a change of email made at the same moment, then undoes that one too', function (): void {
    $user = User::factory()->create(['email' => 'erra-'.Str::lower(Str::random(12)).'@example.test']);
    $email = $user->email;
    $token = erraChange($user);

    [$laterToken, $use] = erraWhileOpen(fn (): string => erraChange($user), fn (): string => erraUseOnApp($token));

    expect($use)->toBe('waits for the member')
        ->and(erraUseOnApp($token))->toBe('restored')
        ->and($user->fresh()->email)->toBe($email)
        ->and(erraUseOnApp($laterToken))->toBe('nothing')
        ->and($user->fresh()->email)->toBe($email);
});

it('does nothing when the request was used between finding it and getting the member\'s lock', function (): void {
    $user = User::factory()->create(['email' => 'erra-'.Str::lower(Str::random(12)).'@example.test', 'password' => Hash::make('old-password-123')]);
    $token = erraChange($user);
    $moved = $user->fresh()->email;
    $used = false;
    DB::connection('pgsql')->beforeExecuting(function (string $sql) use ($user, &$used): void {
        if (! $used && str_contains($sql, 'from "users"') && str_ends_with($sql, 'for update')) {
            $used = true;
            DB::connection('pgsql_admin')->table('email_change_reversals')->where('user_id', $user->id)->update(['used_at' => now()]);
        }
    });

    $result = app(EmailChangeReversals::class)->use($token);

    expect($used)->toBeTrue()
        ->and($result)->toBeNull()
        ->and($user->fresh()->email)->toBe($moved)
        ->and(Hash::check('old-password-123', $user->fresh()->password))->toBeTrue();
});
