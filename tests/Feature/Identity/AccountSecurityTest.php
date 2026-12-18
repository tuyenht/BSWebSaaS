<?php

use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Security\AccountSecurity;
use App\Modules\Identity\Security\SecurityCheck;
use App\Modules\Identity\Security\SecurityTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The account's security tasks, safest first — the one source the account menu's reminder and
 * «Tài khoản của tôi › Bảo mật › Kiểm tra bảo mật» both read: a passkey on this address, the
 * authenticator app in place of the emailed code, a new set of recovery codes below three.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
});

/** A member: with or without the authenticator app (and $codes recovery codes left), with or without a passkey on $host. */
function secMember(bool $passkey, bool $app, int $codes = 8, string $host = 'a.test'): User
{
    $user = User::factory()->create();
    if ($app) {
        $user->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => array_map(fn (int $i): string => 'CODE-'.$i, $codes > 0 ? range(1, $codes) : []),
        ])->save();
    }
    if ($passkey) {
        Passkey::query()->create(['user_id' => $user->id, 'rp_id' => $host, 'credential_id' => Str::random(22), 'credential' => [], 'name' => 'Máy']);
    }

    return $user->fresh();
}

it('lists the tasks safest first for each combination, and warns only on the emailed code or few codes', function (bool $passkey, bool $app, int $codes, array $todo, bool $warns): void {
    $check = app(AccountSecurity::class)->check(secMember($passkey, $app, $codes), 'a.test');

    expect(array_map(fn (SecurityTask $t): string => $t->value, $check->todo()))->toBe($todo)
        ->and($check->warns())->toBe($warns);
})->with([
    'no passkey · emailed code' => [false, false, 0, ['passkey', 'app'], true],
    'passkey · emailed code' => [true, false, 0, ['app'], true],
    'no passkey · app · 8 codes' => [false, true, 8, ['passkey'], false],
    'no passkey · app · 3 codes' => [false, true, 3, ['passkey'], false],
    'no passkey · app · 2 codes' => [false, true, 2, ['passkey', 'codes'], true],
    'passkey · app · 8 codes' => [true, true, 8, [], false],
    'passkey · app · 3 codes' => [true, true, 3, [], false],
    'passkey · app · 2 codes' => [true, true, 2, ['codes'], true],
    'passkey · app · no code left' => [true, true, 0, ['codes'], true],
]);

it('counts only a passkey on the address the page is open on', function (): void {
    $user = secMember(passkey: true, app: true, host: 'b.test');

    expect(app(AccountSecurity::class)->check($user, 'a.test')->todo())->toBe([SecurityTask::Passkey])
        ->and(app(AccountSecurity::class)->check($user, 'b.test')->todo())->toBe([]);
});

it('counts only the member\'s own passkey, not another member\'s on the same address', function (): void {
    $member = secMember(passkey: false, app: true);
    $other = secMember(passkey: true, app: true);

    expect(app(AccountSecurity::class)->check($member, 'a.test')->todo())->toBe([SecurityTask::Passkey])
        ->and(app(AccountSecurity::class)->check($other, 'a.test')->todo())->toBe([]);
});

it('asks the database one question: whether the member holds a passkey here', function (): void {
    $user = secMember(passkey: false, app: true, codes: 2);

    expect(countQueries(fn () => app(AccountSecurity::class)->check($user, 'a.test')))->toBe(1);
});

it('reads the recovery codes only while the app is on', function (): void {
    $user = new User;
    $user->forceFill(['two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => ['A']]);

    $check = SecurityCheck::of($user, true);

    expect($check->codesLeft)->toBe(0)->and($check->fewCodes())->toBeFalse()->and($check->todo())->toBe([SecurityTask::AuthenticatorApp]);
});
