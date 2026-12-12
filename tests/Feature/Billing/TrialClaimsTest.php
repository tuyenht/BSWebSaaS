<?php

use App\Modules\Billing\Models\TrialClaim;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use Illuminate\Support\Facades\DB;

/*
 * One free trial per person (issue #1312): TrialClaims stores an HMAC of each normalised email or
 * phone under a key of its own (never the value, never APP_KEY or the pepper), inside the
 * transaction that creates the trial website. Only a verified claim refuses a second trial, and a
 * claim made under the previous key still counts after a rotation.
 */

/** A key as config holds it: `base64:` and 32 bytes of $byte. */
function tcKey(string $byte): string
{
    return 'base64:'.base64_encode(str_repeat($byte, 32));
}

function tcKeys(int $version, string $key, int $previousVersion = 0, string $previousKey = ''): void
{
    config(['billing.trial_claim_keys' => [
        'current' => ['version' => $version, 'key' => $key],
        'previous' => ['version' => $previousVersion, 'key' => $previousKey],
    ]]);
}

/** A claim inside its own transaction, as the sign-up makes it. */
function tcClaim(TrialClaimKind $kind, string $value, ?int $site, bool $verified = true): bool
{
    return DB::transaction(fn (): bool => app(TrialClaims::class)->claim($kind, $value, 1, $site, $verified));
}

/** @return list<array{kind: string, hmac: string, key_version: int, site_id: int|null, verified: bool}> */
function tcRows(): array
{
    return array_map(static fn (object $row): array => [
        'kind' => $row->kind, 'hmac' => $row->hmac, 'key_version' => (int) $row->key_version,
        'site_id' => $row->site_id === null ? null : (int) $row->site_id, 'verified' => (bool) $row->verified,
    ], DB::connection('pgsql_admin')->select("select kind, encode(value_hmac, 'hex') as hmac, key_version, site_id, verified from trial_claims order by id"));
}

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate trial_claims restart identity');
    tcKeys(1, tcKey('a'));
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate trial_claims restart identity');
});

it('records a verified email under the current key, never the email itself, and refuses it a second time', function (): void {
    expect(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@example.com'))->toBeFalse()
        ->and(tcClaim(TrialClaimKind::Email, 'an@example.com', 1))->toBeTrue()
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@example.com'))->toBeTrue()
        ->and(tcClaim(TrialClaimKind::Email, 'an@example.com', 2))->toBeFalse();

    expect(tcRows())->toBe([[
        'kind' => 'email',
        'hmac' => hash_hmac('sha256', "email\nan@example.com", str_repeat('a', 32)),
        'key_version' => 1,
        'site_id' => 1,
        'verified' => true,
    ]]);

    // the kind is part of what is keyed: the same string as a phone is another value
    expect(app(TrialClaims::class)->isClaimed(TrialClaimKind::Phone, 'an@example.com'))->toBeFalse()
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an2@example.com'))->toBeFalse();
});

it('finds a claim made under the previous key after a rotation, and only while that key is live', function (): void {
    tcClaim(TrialClaimKind::Email, 'an@example.com', 1);

    tcKeys(2, tcKey('b'), 1, tcKey('a'));
    expect(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@example.com'))->toBeTrue()
        ->and(tcClaim(TrialClaimKind::Email, 'an@example.com', 2))->toBeFalse()
        ->and(tcRows())->toHaveCount(1);

    // new claims go under the new key
    expect(tcClaim(TrialClaimKind::Email, 'binh@example.com', 2))->toBeTrue()
        ->and(array_column(tcRows(), 'key_version'))->toBe([1, 2]);

    // once the previous key is dropped, its claims are out of reach
    tcKeys(2, tcKey('b'));
    expect(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@example.com'))->toBeFalse()
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'binh@example.com'))->toBeTrue();
});

it('stores an unverified phone without refusing anyone, and the first verified claim takes the row over', function (): void {
    expect(tcClaim(TrialClaimKind::Phone, '84901234567', 1, verified: false))->toBeTrue()
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Phone, '84901234567'))->toBeFalse()
        ->and(tcClaim(TrialClaimKind::Phone, '84901234567', 2, verified: false))->toBeTrue();

    expect(array_map(static fn (array $row): array => [$row['site_id'], $row['verified']], tcRows()))->toBe([[1, false]]);

    expect(tcClaim(TrialClaimKind::Phone, '84901234567', 2))->toBeTrue()
        ->and(array_map(static fn (array $row): array => [$row['site_id'], $row['verified']], tcRows()))->toBe([[2, true]])
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Phone, '84901234567'))->toBeTrue()
        ->and(tcClaim(TrialClaimKind::Phone, '84901234567', 1))->toBeFalse()
        // an unverified claim of a verified value is never refused, and changes nothing
        ->and(tcClaim(TrialClaimKind::Phone, '84901234567', 1, verified: false))->toBeTrue()
        ->and(array_map(static fn (array $row): array => [$row['site_id'], $row['verified']], tcRows()))->toBe([[2, true]]);
});

it('writes only inside the caller\'s transaction, and goes when it rolls back', function (): void {
    expect(fn () => app(TrialClaims::class)->claim(TrialClaimKind::Email, 'an@example.com', 1, 1, true))
        ->toThrow(LogicException::class, 'inside the transaction');

    try {
        DB::transaction(function (): void {
            app(TrialClaims::class)->claim(TrialClaimKind::Email, 'an@example.com', 1, 1, true);
            throw new RuntimeException('the website could not be made');
        });
    } catch (RuntimeException) {
    }

    expect(tcRows())->toBe([])
        ->and(TrialClaim::query()->count())->toBe(0);
});

it('takes only a normalised value and a valid normalisation version', function (string $value, int $normVersion): void {
    expect(fn () => DB::transaction(fn () => app(TrialClaims::class)->claim(TrialClaimKind::Email, $value, $normVersion, 1, true)))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => ['', 1],
    'spaces around it' => [' an@example.com', 1],
    'version 0' => ['an@example.com', 0],
    'version past smallint' => ['an@example.com', 32768],
]);

it('refuses a key that is missing, short, broken, or not its own', function (Closure $configure, string $message): void {
    $configure();

    expect(fn () => app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@example.com'))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'missing' => [fn () => tcKeys(1, ''), 'TRIAL_CLAIM_KEY is not set'],
    'short' => [fn () => tcKeys(1, 'base64:'.base64_encode(str_repeat('a', 31))), 'at least 32 bytes'],
    'broken base64' => [fn () => tcKeys(1, 'base64:***'), 'at least 32 bytes'],
    'the app key' => [fn () => tcKeys(1, (string) config('app.key')), 'not APP_KEY or the password pepper'],
    'the pepper' => [function (): void {
        config(['hashing.pepper' => str_repeat('p', 40)]);
        tcKeys(1, str_repeat('p', 40));
    }, 'not APP_KEY or the password pepper'],
    'version 0' => [fn () => tcKeys(0, tcKey('a')), 'TRIAL_CLAIM_KEY_VERSION must be'],
    'previous key with the current version' => [fn () => tcKeys(1, tcKey('a'), 1, tcKey('b')), "the current key's version"],
    'previous key short' => [fn () => tcKeys(2, tcKey('a'), 1, 'short'), 'TRIAL_CLAIM_PREVIOUS_KEY must be at least 32 bytes'],
]);
