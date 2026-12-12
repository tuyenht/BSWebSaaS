<?php

use App\Modules\Billing\Models\TrialClaim;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaimNormaliser;
use App\Modules\Billing\Support\TrialClaimNormaliserV1;
use App\Modules\Billing\Support\TrialClaims;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * One free trial per person (issue #1312): TrialClaims normalises each email or phone and stores an
 * HMAC of it under a key of its own (never the value, never APP_KEY or the pepper), inside the
 * transaction that creates the trial website. Only a verified claim refuses a second trial, and a
 * claim made under the previous key, or under an older normalisation still listed, still counts. A key
 * version stays held to the key it was first used with (trial_claim_keys): a key changed under the same
 * version is refused, never a silent loss of every claim made under it.
 */

/** A stand-in second normalisation version: version 1, and dots dropped from every email name. */
final class TrialClaimsTestNormaliserV2 implements TrialClaimNormaliser
{
    public function normalise(TrialClaimKind $kind, string $value): ?string
    {
        $v1 = (new TrialClaimNormaliserV1)->normalise($kind, $value);
        if ($v1 === null || $kind !== TrialClaimKind::Email) {
            return $v1;
        }
        [$local, $domain] = explode('@', $v1, 2);

        return str_replace('.', '', $local).'@'.$domain;
    }
}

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
    return DB::transaction(fn (): bool => app(TrialClaims::class)->claim($kind, $value, $site, $verified));
}

/** @return list<array{kind: string, hmac: string, key_version: int, norm_version: int, site_id: int|null, verified: bool}> */
function tcRows(): array
{
    return array_map(static fn (object $row): array => [
        'kind' => $row->kind, 'hmac' => $row->hmac, 'key_version' => (int) $row->key_version, 'norm_version' => (int) $row->norm_version,
        'site_id' => $row->site_id === null ? null : (int) $row->site_id, 'verified' => (bool) $row->verified,
    ], DB::connection('pgsql_admin')->select("select kind, encode(value_hmac, 'hex') as hmac, key_version, norm_version, site_id, verified from trial_claims order by id"));
}

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys restart identity');
    tcKeys(1, tcKey('a'));
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys restart identity');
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
        'norm_version' => 1,
        'site_id' => 1,
        'verified' => true,
    ]]);

    // the kind is part of what is keyed (the "email\n" above); another address is another value
    expect(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an2@example.com'))->toBeFalse();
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
    expect(tcClaim(TrialClaimKind::Phone, '+84901234567', 1, verified: false))->toBeTrue()
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Phone, '+84901234567'))->toBeFalse()
        ->and(tcClaim(TrialClaimKind::Phone, '+84901234567', 2, verified: false))->toBeTrue();

    expect(array_map(static fn (array $row): array => [$row['site_id'], $row['verified']], tcRows()))->toBe([[1, false]]);

    expect(tcClaim(TrialClaimKind::Phone, '+84901234567', 2))->toBeTrue()
        ->and(array_map(static fn (array $row): array => [$row['site_id'], $row['verified']], tcRows()))->toBe([[2, true]])
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Phone, '+84901234567'))->toBeTrue()
        ->and(tcClaim(TrialClaimKind::Phone, '+84901234567', 1))->toBeFalse()
        // an unverified claim of a verified value is never refused, and changes nothing
        ->and(tcClaim(TrialClaimKind::Phone, '+84901234567', 1, verified: false))->toBeTrue()
        ->and(array_map(static fn (array $row): array => [$row['site_id'], $row['verified']], tcRows()))->toBe([[2, true]]);
});

it('writes only inside the caller\'s transaction, and goes when it rolls back', function (): void {
    expect(fn () => app(TrialClaims::class)->claim(TrialClaimKind::Email, 'an@example.com', 1, true))
        ->toThrow(LogicException::class, 'inside the transaction');

    try {
        DB::transaction(function (): void {
            app(TrialClaims::class)->claim(TrialClaimKind::Email, 'an@example.com', 1, true);
            throw new RuntimeException('the website could not be made');
        });
    } catch (RuntimeException) {
    }

    expect(tcRows())->toBe([])
        ->and(TrialClaim::query()->count())->toBe(0);
});

it('normalises what it is given, so the forms of one inbox or one number are one claim', function (): void {
    expect(tcClaim(TrialClaimKind::Email, ' A.N+shop@GoogleMail.com ', 1))->toBeTrue()
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@gmail.com'))->toBeTrue()
        ->and(tcClaim(TrialClaimKind::Email, 'a.n@gmail.com', 2))->toBeFalse()
        ->and(tcClaim(TrialClaimKind::Phone, '0901 234 567', 1))->toBeTrue()
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Phone, '+84 90 123 4567'))->toBeTrue()
        // dots count outside Gmail
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'a.n@example.com'))->toBeFalse();

    expect(array_column(tcRows(), 'hmac'))->toBe([
        hash_hmac('sha256', "email\nan@gmail.com", str_repeat('a', 32)),
        hash_hmac('sha256', "phone\n+84901234567", str_repeat('a', 32)),
    ]);
});

it('normalises idempotently, so a normalised value given again is the same claim', function (TrialClaimKind $kind, string $typed, string $form): void {
    $v1 = new TrialClaimNormaliserV1;

    expect($v1->normalise($kind, $typed))->toBe($form)
        ->and($v1->normalise($kind, $form))->toBe($form);
})->with([
    'a tag after a dot' => [TrialClaimKind::Email, 'john.+promo@example.com', 'john@example.com'],
    'Gmail, a tag after a dot' => [TrialClaimKind::Email, ' Jo.hn.+promo@GoogleMail.com', 'john@gmail.com'],
    'a name that is only a tag' => [TrialClaimKind::Email, '+shop@Example.vn', '+shop@example.vn'],
    'an internationalised domain' => [TrialClaimKind::Email, 'An+1@BảoSơn.vn', 'an@xn--bosn-ngb7665b.vn'],
    'a national phone number' => [TrialClaimKind::Phone, '0901 234 567', '+84901234567'],
]);

it('claims the dotted, tagged form of an inbox as that inbox', function (): void {
    expect(tcClaim(TrialClaimKind::Email, 'john.+promo@example.com', 1))->toBeTrue()
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'john@example.com'))->toBeTrue()
        ->and(tcClaim(TrialClaimKind::Email, 'john@example.com', 2))->toBeFalse();
});

it('refuses a value the newest normalisation does not take', function (TrialClaimKind $kind, string $value): void {
    expect(fn () => DB::transaction(fn () => app(TrialClaims::class)->claim($kind, $value, 1, true)))
        ->toThrow(InvalidArgumentException::class, 'the newest normalisation refused the value')
        ->and(fn () => app(TrialClaims::class)->isClaimed($kind, $value))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [TrialClaimKind::Email, ''],
    'no address' => [TrialClaimKind::Email, 'an at example.com'],
    'no phone' => [TrialClaimKind::Phone, 'abc'],
]);

it('still finds a claim made under normalisation version 1 once a version 2 is added, and writes under the newest', function (): void {
    expect(tcClaim(TrialClaimKind::Email, 'a.n@example.com', 1))->toBeTrue();

    $both = new TrialClaims([1 => TrialClaimNormaliserV1::class, 2 => TrialClaimsTestNormaliserV2::class]);
    expect($both->isClaimed(TrialClaimKind::Email, 'a.n@example.com'))->toBeTrue()
        ->and(DB::transaction(fn (): bool => $both->claim(TrialClaimKind::Email, 'a.n@example.com', 2, true)))->toBeFalse()
        ->and(DB::transaction(fn (): bool => $both->claim(TrialClaimKind::Email, 'b.inh@example.com', 2, true)))->toBeTrue()
        // written under version 2: the dotless form is that person too
        ->and($both->isClaimed(TrialClaimKind::Email, 'binh@example.com'))->toBeTrue();

    expect(array_map(static fn (array $row): array => [$row['norm_version'], $row['hmac']], tcRows()))->toBe([
        [1, hash_hmac('sha256', "email\na.n@example.com", str_repeat('a', 32))],
        [2, hash_hmac('sha256', "email\nbinh@example.com", str_repeat('a', 32))],
    ]);

    // once version 1 is no longer listed, what only it wrote is out of reach
    $newest = new TrialClaims([2 => TrialClaimsTestNormaliserV2::class]);
    expect($newest->isClaimed(TrialClaimKind::Email, 'a.n@example.com'))->toBeFalse();
});

it('keeps when a claim was made when a verified claim takes an unverified row over, and stamps when it was verified', function (): void {
    tcClaim(TrialClaimKind::Email, 'an@example.com', 1, verified: false);
    DB::connection('pgsql_admin')->table('trial_claims')->update(['created_at' => '2026-12-01 08:00:00+00']);
    $row = static fn (): object => DB::connection('pgsql_admin')->table('trial_claims')->first(['created_at', 'verified_at', 'verified', 'site_id']);
    expect($row()->verified_at)->toBeNull();

    tcClaim(TrialClaimKind::Email, 'an@example.com', 2);

    $after = $row();
    expect((bool) $after->verified)->toBeTrue()
        ->and((int) $after->site_id)->toBe(2)
        ->and(strtotime((string) $after->created_at))->toBe(strtotime('2026-12-01 08:00:00+00'))
        ->and($after->verified_at)->not->toBeNull();
});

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
    'previous key the same as the current' => [fn () => tcKeys(2, tcKey('a'), 1, tcKey('a')), 'the same key as TRIAL_CLAIM_KEY'],
    'previous key the same bytes, written plain' => [fn () => tcKeys(2, tcKey('a'), 1, str_repeat('a', 32)), 'the same key as TRIAL_CLAIM_KEY'],
]);

it('holds each key version to the key it was first used with, the current and the previous alike', function (): void {
    $checks = static fn (): array => array_map(
        static fn (object $row): array => [(int) $row->key_version, $row->check_hex],
        DB::connection('pgsql_admin')->select("select key_version, encode(check_value, 'hex') as check_hex from trial_claim_keys order by key_version"),
    );
    $check = static fn (string $byte): string => hash_hmac('sha256', "trial_claims key check\n1", str_repeat($byte, 32));

    // a read records the version on its first use too
    expect(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@example.com'))->toBeFalse()
        ->and($checks())->toBe([[1, $check('a')]]);
    tcClaim(TrialClaimKind::Email, 'an@example.com', 1);

    // TRIAL_CLAIM_KEY changed under the same version: refused, never a silent miss
    tcKeys(1, tcKey('z'));
    expect(fn () => app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@example.com'))
        ->toThrow(RuntimeException::class, 'TRIAL_CLAIM_KEY is not the key that key version 1 was first used with')
        ->and(fn () => tcClaim(TrialClaimKind::Email, 'binh@example.com', 2))
        ->toThrow(RuntimeException::class, 'TRIAL_CLAIM_KEY is not the key that key version 1 was first used with');
    expect(Artisan::call('billing:trial-claim-keys'))->toBe(1)
        ->and(Artisan::output())->toContain('TRIAL_CLAIM_KEY is not the key that key version 1 was first used with');

    // a proper rotation records the new version; the previous key is checked as well
    tcKeys(2, tcKey('b'), 1, tcKey('a'));
    expect(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@example.com'))->toBeTrue()
        ->and($checks())->toBe([[1, $check('a')], [2, $check('b')]]);
    tcKeys(2, tcKey('b'), 1, tcKey('z'));
    expect(fn () => app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'an@example.com'))
        ->toThrow(RuntimeException::class, 'TRIAL_CLAIM_PREVIOUS_KEY is not the key that key version 1 was first used with');
    expect(Artisan::call('billing:trial-claim-keys'))->toBe(1)
        ->and(Artisan::output())->toContain('TRIAL_CLAIM_PREVIOUS_KEY is not the key that key version 1 was first used with');

    // nothing was written under a refused key, and no check value was replaced
    expect(tcRows())->toHaveCount(1)
        ->and($checks())->toBe([[1, $check('a')], [2, $check('b')]]);
});

it('checks without recording: a version not used yet is reported, not stored', function (): void {
    tcKeys(4, tcKey('d'));

    expect(Artisan::call('billing:trial-claim-keys'))->toBe(0)
        ->and(Artisan::output())->toContain('Key version 4 has not been used yet')
        ->and((int) DB::connection('pgsql_admin')->scalar('select count(*) from trial_claim_keys'))->toBe(0);
});

it('counts the claims per key version, and fails on claims under a key that is no longer set', function (): void {
    tcClaim(TrialClaimKind::Email, 'an@example.com', 1);
    tcKeys(2, tcKey('b'), 1, tcKey('a'));
    tcClaim(TrialClaimKind::Email, 'binh@example.com', 1);

    expect(Artisan::call('billing:trial-claim-keys'))->toBe(0)
        ->and(Artisan::output())->toContain('Every claim is under a live key');

    // the key of version 1 dropped: its claim no longer counts
    tcKeys(3, tcKey('c'), 2, tcKey('b'));
    expect(Artisan::call('billing:trial-claim-keys'))->toBe(1)
        ->and(Artisan::output())->toContain('1 claim(s) are under key version 1');

    // a refused key is a failure too, never a count
    tcKeys(3, tcKey('c'), 2, tcKey('c'));
    expect(Artisan::call('billing:trial-claim-keys'))->toBe(1)
        ->and(Artisan::output())->toContain('the same key as TRIAL_CLAIM_KEY');

    expect(tcRows())->toHaveCount(2);
});
