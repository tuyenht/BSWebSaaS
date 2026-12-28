<?php

use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
 * P0.2 — TOTP two-factor (design.md §29). Secret + recovery codes encrypted at rest;
 * enable requires proving possession of the secret; recovery codes are single-use.
 */

it('verifies a valid TOTP code and rejects an invalid one', function (): void {
    $service = app(TwoFactorService::class);
    $user = User::factory()->create();
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));
    $wrong = collect(['000000', '111111', '222222', '333333'])->first(fn (string $c): bool => ! totpFits($secret, $c));

    expect($wrong)->toBeString()
        ->and($service->verifyOnce($user->refresh(), (string) $wrong))->toBeFalse()
        ->and($service->verifyOnce($user, totpCode($secret)))->toBeTrue();
});

it('enables 2FA and stores the secret + recovery codes encrypted at rest', function (): void {
    $service = app(TwoFactorService::class);
    $user = User::factory()->create();
    $secret = $service->generateSecret();

    expect($service->enable($user, $secret, (new Google2FA)->getCurrentOtp($secret)))->toBeTrue();

    $user->refresh();
    expect($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->two_factor_secret)->toBe($secret)               // decrypted via cast
        ->and($user->two_factor_recovery_codes)->toHaveCount(8);

    // Raw column is ciphertext, not the plaintext secret.
    $raw = DB::table('users')->where('id', $user->id)->value('two_factor_secret');
    expect($raw)->toBeString()->not->toBe($secret);
});

it('keeps when the secret in use was put in place, which a move changes and the date two-step sign-in was turned on does not', function (): void {
    $this->freezeSecond();
    $service = app(TwoFactorService::class);
    $user = User::factory()->create();
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));
    $on = now();
    expect($user->fresh()->two_factor_secret_set_at?->equalTo($on))->toBeTrue()
        ->and($user->fresh()->toArray())->not->toHaveKey('two_factor_secret_set_at');

    $this->travel(5)->days();
    $other = $service->generateSecret();
    expect($service->moveTo($user, $service->fingerprint($user), $other, totpCode($other, -1), null))->toBe(TwoFactorService::MOVED);

    // stored, and on the member the caller holds
    foreach ([$user, $user->fresh()] as $member) {
        expect($member->two_factor_secret_set_at?->equalTo(now()))->toBeTrue()
            ->and($member->two_factor_confirmed_at?->equalTo($on))->toBeTrue()
            ->and($member->authenticatorSetAt()?->equalTo(now()))->toBeTrue()
            ->and($member->isDirty())->toBeFalse();
    }
    // an app from before that time was kept
    $user->forceFill(['two_factor_secret_set_at' => null])->save();
    expect($user->fresh()->authenticatorSetAt()?->equalTo($on))->toBeTrue();
});

it('refuses to enable 2FA with a bad code', function (): void {
    $service = app(TwoFactorService::class);
    $user = User::factory()->create();

    expect($service->enable($user, $service->generateSecret(), '000000'))->toBeFalse()
        ->and($user->refresh()->two_factor_confirmed_at)->toBeNull();
});

it('consumes a recovery code exactly once', function (): void {
    $service = app(TwoFactorService::class);
    $user = User::factory()->create();
    $secret = $service->generateSecret();
    $service->enable($user, $secret, (new Google2FA)->getCurrentOtp($secret));

    $code = $user->refresh()->two_factor_recovery_codes[0];

    expect($service->consumeRecoveryCode($user, $code))->toBeTrue()
        ->and($service->consumeRecoveryCode($user->refresh(), $code))->toBeFalse();
});

it('takes a recovery code typed in small letters, with spaces or without its dash, once', function (): void {
    [$user, $codes] = recoveryMember();
    $service = app(TwoFactorService::class);

    expect($service->consumeRecoveryCode($user, '  '.strtolower(str_replace('-', ' ', $codes[0])).' '))->toBeTrue()
        ->and($service->consumeRecoveryCode($user->fresh(), $codes[0]))->toBeFalse()
        ->and(storedRecoveryCodes($user))->not->toContain($codes[0])
        ->and($service->consumeRecoveryCode($user->fresh(), '   '))->toBeFalse();
});

/** A member with the app on; returns the member (fresh) and their recovery codes. */
function recoveryMember(): array
{
    $service = app(TwoFactorService::class);
    $user = User::factory()->create();
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));
    $user = $user->fresh();

    return [$user, $user->two_factor_recovery_codes];
}

/** The member's recovery codes as stored now. */
function storedRecoveryCodes(User $user): array
{
    return User::query()->findOrFail($user->id)->two_factor_recovery_codes;
}

it('lets a recovery code through once when two requests loaded the member before either used it', function (): void {
    [$user, $codes] = recoveryMember();
    $first = User::query()->findOrFail($user->id);  // two requests, each with the member as it
    $second = User::query()->findOrFail($user->id); // was when the request started
    $service = app(TwoFactorService::class);

    expect($service->consumeRecoveryCode($first, $codes[0]))->toBeTrue()
        ->and($service->consumeRecoveryCode($second, $codes[0]))->toBeFalse()
        ->and(storedRecoveryCodes($user))->toBe(array_slice($codes, 1));
});

it('removes both of two recovery codes used side by side, so neither works again', function (): void {
    [$user, $codes] = recoveryMember();
    $first = User::query()->findOrFail($user->id);
    $second = User::query()->findOrFail($user->id);
    $service = app(TwoFactorService::class);

    expect($service->consumeRecoveryCode($first, $codes[0]))->toBeTrue()
        ->and($service->consumeRecoveryCode($second, $codes[1]))->toBeTrue()
        ->and(storedRecoveryCodes($user))->toBe(array_slice($codes, 2));

    $later = User::query()->findOrFail($user->id);
    expect($service->consumeRecoveryCode($later, $codes[0]))->toBeFalse()
        ->and($service->consumeRecoveryCode($later, $codes[1]))->toBeFalse()
        ->and($service->consumeRecoveryCode($first, $codes[1]))->toBeFalse()
        ->and($service->consumeRecoveryCode($second, $codes[0]))->toBeFalse()
        ->and(storedRecoveryCodes($user))->toHaveCount(6);
});

it('changes nothing for a wrong or empty recovery code', function (): void {
    [$user, $codes] = recoveryMember();
    $row = fn (): array => (array) DB::connection('pgsql_admin')->table('users')->where('id', $user->id)
        ->first(['two_factor_recovery_codes', 'updated_at']);
    $before = $row();
    $service = app(TwoFactorService::class);

    expect($service->consumeRecoveryCode($user, 'aaaaa-bbbbb'))->toBeFalse()
        ->and($service->consumeRecoveryCode($user, ''))->toBeFalse()
        ->and($service->consumeRecoveryCode($user, substr($codes[0], 0, -1)))->toBeFalse()
        ->and($service->consumeRecoveryCode($user, $codes[0].'x'))->toBeFalse()
        ->and($row())->toBe($before)
        ->and($user->two_factor_recovery_codes)->toBe($codes);
});

it('brings the member it was given up to date with the codes stored', function (): void {
    [$user, $codes] = recoveryMember();
    $stale = User::query()->findOrFail($user->id);
    app(TwoFactorService::class)->consumeRecoveryCode(User::query()->findOrFail($user->id), $codes[0]);

    expect(app(TwoFactorService::class)->consumeRecoveryCode($stale, $codes[1]))->toBeTrue()
        ->and($stale->two_factor_recovery_codes)->toBe(array_slice($codes, 2))
        ->and($stale->isDirty())->toBeFalse()
        ->and($stale->updated_at?->toJSON())->toBe(User::query()->findOrFail($user->id)->updated_at?->toJSON());
});

it('takes a recovery code inside a transaction the request already holds', function (): void {
    [$user, $codes] = recoveryMember();
    $service = app(TwoFactorService::class);

    $ok = DB::transaction(fn (): bool => $service->consumeRecoveryCode($user, $codes[0]));

    expect($ok)->toBeTrue()
        ->and(storedRecoveryCodes($user))->toBe(array_slice($codes, 1));
});

it('refuses a move for a member loaded before the secret changed, reading the row again under its lock', function (): void {
    [$user] = recoveryMember();
    $service = app(TwoFactorService::class);
    $stale = User::query()->findOrFail($user->id); // the request loaded the member here
    $from = $service->fingerprint($stale);

    // meanwhile another request moved the app (or turned it off and on again)
    $changed = $service->generateSecret();
    User::query()->findOrFail($user->id)->forceFill(['two_factor_secret' => $changed])->save();

    $new = $service->generateSecret();
    expect($service->moveTo($stale, $from, $new, totpCode($new), null))->toBe(TwoFactorService::MOVE_CHANGED)
        ->and(User::query()->findOrFail($user->id)->two_factor_secret)->toBe($changed);
});

it('refuses a move with a recovery code used after the member was loaded, reading the row again under its lock', function (): void {
    [$user, $codes] = recoveryMember();
    $service = app(TwoFactorService::class);
    $stale = User::query()->findOrFail($user->id);
    $from = $service->fingerprint($stale);

    // the same code signs in elsewhere meanwhile
    expect($service->consumeRecoveryCode(User::query()->findOrFail($user->id), $codes[0]))->toBeTrue();
    $secret = User::query()->findOrFail($user->id)->two_factor_secret;

    $new = $service->generateSecret();
    expect($service->moveTo($stale, $from, $new, totpCode($new), TwoFactorService::recoveryDigest($codes[0])))
        ->toBe(TwoFactorService::MOVE_RECOVERY_GONE)
        ->and(User::query()->findOrFail($user->id)->two_factor_secret)->toBe($secret)
        ->and(storedRecoveryCodes($user))->toBe(array_slice($codes, 1));
});

it('issues 8 recovery codes of 8 capitals and digits, without 0, O, 1 or I', function (): void {
    [, $codes] = recoveryMember();

    expect($codes)->toHaveCount(8)
        ->and(array_unique($codes))->toHaveCount(8);
    foreach ($codes as $code) {
        expect($code)->toMatch('/^[ABCDEFGHJKLMNPQRSTUVWXYZ2-9]{4}-[ABCDEFGHJKLMNPQRSTUVWXYZ2-9]{4}$/');
    }
});

it('still takes a recovery code issued earlier as 10 small letters and digits, however it is typed, once', function (): void {
    [$user] = recoveryMember();
    $user->forceFill(['two_factor_recovery_codes' => ['abcde-12345', 'fghij-67890']])->save();
    $service = app(TwoFactorService::class);

    expect($service->hasRecoveryCode($user->fresh(), 'ABCDE12345'))->toBeTrue()
        ->and(TwoFactorService::recoveryDigest('abcde-12345'))->toBe(TwoFactorService::recoveryDigest(' ABCDE 12345 '))
        ->and($service->consumeRecoveryCode($user->fresh(), 'ABCDE-12345'))->toBeTrue()
        ->and($service->consumeRecoveryCode($user->fresh(), 'abcde-12345'))->toBeFalse()
        ->and(storedRecoveryCodes($user))->toBe(['fghij-67890'])
        ->and($service->hasRecoveryCode($user->fresh(), 'fghij67890'))->toBeTrue();
});

it('tells a recovery code by its shape, new or issued earlier', function (string $typed, bool $expected): void {
    expect(TwoFactorService::looksLikeRecoveryCode($typed))->toBe($expected);
})->with([
    'new' => ['ABCD-2345', true],
    'new in small letters without its dash' => ['abcd2345', true],
    'new with spaces' => [' ABCD 2345 ', true],
    'earlier' => ['abcde-12345', true],
    'earlier in capitals without its dash' => ['ABCDE12345', true],
    'too short' => ['ABC-2345', false],
    'six digits' => ['123456', false],
    'a dash in the wrong place' => ['ABCDE-234', false],
    'empty' => ['', false],
]);

it('finishes a move started before codes were compared in capitals, taking the earlier code once', function (): void {
    [$user] = recoveryMember();
    $user->forceFill(['two_factor_recovery_codes' => ['abcde-12345', 'fghij-67890']])->save();
    $service = app(TwoFactorService::class);
    $member = User::query()->findOrFail($user->id);
    $from = $service->fingerprint($member);
    // what such a move kept in its session: the keyed hash of the code in small letters
    $kept = hash_hmac('sha256', 'two-factor-recovery|abcde-12345', (string) config('app.key'));

    $new = $service->generateSecret();
    expect($service->moveTo($member, $from, $new, totpCode($new), $kept))->toBe(TwoFactorService::MOVED)
        ->and(storedRecoveryCodes($user))->toBe(['fghij-67890']);
});

it('refuses a move resumed with the earlier hash once that code was taken meanwhile', function (): void {
    [$user] = recoveryMember();
    $user->forceFill(['two_factor_recovery_codes' => ['abcde-12345', 'fghij-67890']])->save();
    $service = app(TwoFactorService::class);
    $member = User::query()->findOrFail($user->id);
    $from = $service->fingerprint($member);
    $kept = hash_hmac('sha256', 'two-factor-recovery|abcde-12345', (string) config('app.key'));

    expect($service->consumeRecoveryCode(User::query()->findOrFail($user->id), 'abcde-12345'))->toBeTrue();
    $new = $service->generateSecret();
    expect($service->moveTo($member, $from, $new, totpCode($new), $kept))->toBe(TwoFactorService::MOVE_RECOVERY_GONE)
        ->and(storedRecoveryCodes($user))->toBe(['fghij-67890']);
});

it('never takes a code of one shape for a stored code of the other', function (): void {
    [$user] = recoveryMember();
    $user->forceFill(['two_factor_recovery_codes' => ['abcde-12345', 'ABCD-2345']])->save();
    $service = app(TwoFactorService::class);

    expect($service->hasRecoveryCode($user->fresh(), 'ABCDE-2345'))->toBeFalse()
        ->and($service->hasRecoveryCode($user->fresh(), 'ABCD-12345'))->toBeFalse()
        ->and($service->consumeRecoveryCode($user->fresh(), 'abcd2345'))->toBeTrue()
        ->and(storedRecoveryCodes($user))->toBe(['abcde-12345']);
});
