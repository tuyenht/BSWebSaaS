<?php

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\ClientAddress;
use App\Modules\Shared\Support\LimiterGiveBack;
use App\Modules\Shared\Support\LimiterTake;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Fixtures\LastPlaceTaken;

/*
 * A ceiling counts first and compares after: of two requests at the same moment only the one within the
 * number passes, and a counter that did not decide gives back what it counted.
 */

/** @return array{0: string, 1: string} the two counters of a mailed sign-in code: the account's, the address's */
function limTakeCodeKeys(User $user): array
{
    return ['email-otp-send:'.$user->id, 'email-otp-send-ip:'.sha1(ClientAddress::current())];
}

/** @return array{0: string, 1: string} the two counters of a reset link: the email's, the address's */
function limTakeLinkKeys(User $user): array
{
    $ip = ClientAddress::current();

    return ['admin-forgot:'.sha1(strtolower($user->email).'|'.$ip), 'admin-forgot-ip:'.sha1($ip)];
}

/** A member of website 1. */
function limTakeMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'limit-member', []));

    return $user;
}

/** @return list<int> what each counter stands at */
function limTakeCounts(array $keys): array
{
    return array_map(static fn (string $key): int => (int) RateLimiter::attempts($key), $keys);
}

beforeEach(function (): void {
    seedTenancy();
    Notification::fake();
});

it('lets as many through as the number says, and starts again when the window is over', function (): void {
    $take = fn (): bool => LimiterTake::one('lt-plain', 2, 60);
    expect([$take(), $take(), $take(), $take()])->toBe([true, true, false, false])
        // a full counter is left as it is
        ->and(limTakeCounts(['lt-plain']))->toBe([2]);

    $this->travel(61)->seconds();
    expect([$take(), $take(), $take()])->toBe([true, true, false]);
});

it('refuses the one that finds the last place taken at the same moment', function (int $max): void {
    LastPlaceTaken::on('lt-race', $max);

    expect(LimiterTake::one('lt-race', $max, 3600))->toBeFalse();
})->with([1, 5]);

it('mails no sign-in code when another request takes the last place of a ceiling, and the account keeps its own', function (int $cap, int $max, array $left): void {
    $user = limTakeMember();
    $keys = limTakeCodeKeys($user);
    LastPlaceTaken::on($keys[$cap], $max);

    $sent = app(Tenancy::class)->enter(1, fn (): bool => app(EmailOtp::class)->send($user));

    expect($sent)->toBeFalse()->and(limTakeCounts($keys))->toBe($left)
        ->and(app(EmailOtp::class)->opensAt($user))->toBeGreaterThan(now()->getTimestamp());
    Notification::assertNotSentTo($user, EmailOtpNotification::class);
})->with([
    'the account\'s' => [0, 6, [7, 0]],
    'the address\'s' => [1, 20, [0, 21]],
]);

it('mails no reset link when another request takes the last place of a ceiling, and the email keeps its own', function (int $cap, string $max, array $left): void {
    $user = limTakeMember();
    $keys = limTakeLinkKeys($user);
    LastPlaceTaken::on($keys[$cap], (int) (new ReflectionClassConstant(ForgotPassword::class, $max))->getValue());

    app(Tenancy::class)->enter(1, fn () => ForgotPassword::sendLink($user->email));

    expect(limTakeCounts($keys)[1 - $cap])->toBe($left[1 - $cap]);
    Notification::assertNotSentTo($user, ResetPasswordLinkNotification::class);
})->with([
    'the email\'s' => [0, 'MAX_PER_EMAIL', [null, 0]],
    'the address\'s' => [1, 'MAX_PER_IP', [0, null]],
]);

it('opens no hour of the account for a code the network address refuses', function (): void {
    $user = limTakeMember();
    [$account, $address] = limTakeCodeKeys($user);
    RateLimiter::increment($address, 3600, 20);

    expect(app(Tenancy::class)->enter(1, fn (): bool => app(EmailOtp::class)->send($user)))->toBeFalse()
        ->and(limTakeCounts([$account, $address]))->toBe([0, 20])
        ->and(LimiterGiveBack::windowEnd($account))->toBeNull();
});

it('holds the page that sends a link to its number when another request takes the last place', function (): void {
    LastPlaceTaken::on(ForgotPassword::fastKey('lt-fast:'), ForgotPassword::FLOORS_PER_IP_MINUTE, 60);

    expect(ForgotPassword::tooFast('lt-fast:'))->toBeTrue();
});

it('takes nothing off a new hour when a link counted in the one before is not sent', function (): void {
    $user = limTakeMember();
    $hour = 'admin-forgot-account:'.sha1('user|'.$user->id);
    $over = false;
    DB::listen(function (QueryExecuted $query) use (&$over, $hour): void {
        if (! $over && str_contains($query->sql, 'password_reset_tokens')) {
            $over = true;
            $this->travel(3601)->seconds();
            RateLimiter::hit($hour, 3600); // the first link of the new hour
            throw new RuntimeException('no token');
        }
    });

    expect(fn () => app(Tenancy::class)->enter(1, fn () => ForgotPassword::sendLink($user->email)))->toThrow(RuntimeException::class)
        ->and($over)->toBeTrue()
        ->and(limTakeCounts([$hour]))->toBe([1]);
});
