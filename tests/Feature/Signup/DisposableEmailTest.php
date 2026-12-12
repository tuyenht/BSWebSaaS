<?php

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Signup\Support\DisposableEmail;
use Illuminate\Support\Facades\DB;

/*
 * Throw-away mail services are refused at sign-up: the pinned CC0 snapshot of the
 * disposable-email-domains project plus the domains staff add, matched on the domain and every
 * parent domain of it.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
});

it('holds the pinned snapshot byte for byte (the source file rebuilds to the recorded hash)', function (): void {
    $snapshot = DisposableEmail::snapshot();
    $rebuilt = implode("\n", array_keys($snapshot))."\n";

    expect(hash('sha256', $rebuilt))->toBe(DisposableEmail::SNAPSHOT_SHA256)
        ->and(count($snapshot))->toBe(11098)
        ->and(file_get_contents(app_path('Modules/Signup/Data/disposable-email-domains.php')))
        ->toContain(DisposableEmail::SNAPSHOT_COMMIT)
        ->toContain(DisposableEmail::SNAPSHOT_SHA256)
        ->toContain('CC0 1.0');
});

it('matches a listed domain and any subdomain of it, never a parent of it', function (string $email, bool $disposable): void {
    expect(app(DisposableEmail::class)->matches($email))->toBe($disposable);
})->with([
    'listed' => ['an@mailinator.com', true],
    'listed, upper case' => ['An@MAILINATOR.COM', true],
    'one level under a listed domain' => ['an@x.mailinator.com', true],
    'two levels under' => ['an@a.b.mailinator.com', true],
    'a listed subdomain' => ['an@0-mailer.dynv6.net', true],
    'the unlisted parent of a listed subdomain' => ['an@dynv6.net', false],
    'a lookalike, not a subdomain' => ['an@xmailinator.com', false],
    'the listed name under another suffix' => ['an@mailinator.com.vn', false],
    'an ordinary provider' => ['an@gmail.com', false],
    'a business domain' => ['an@cokhitanphat.vn', false],
    'a bare domain' => ['x.mailinator.com', true],
    'not an address' => ['nobody', false],
]);

it('adds the domains staff list in the platform settings, with their subdomains', function (): void {
    $check = app(DisposableEmail::class);
    expect($check->matches('an@rac.example'))->toBeFalse();

    app(PlatformSettings::class)->put(DisposableEmail::SETTINGS_GROUP, DisposableEmail::SETTINGS_KEY, [
        'domains' => ['  @Rac.Example ', 'thư-rác.vn', 42, ''],
    ]);

    expect($check->matches('an@rac.example'))->toBeTrue()
        ->and($check->matches('an@sub.rac.example'))->toBeTrue()
        ->and($check->matches('an@thư-rác.vn'))->toBeTrue()
        ->and($check->matches('an@example'))->toBeFalse()
        ->and($check->matches('an@cokhitanphat.vn'))->toBeFalse();
});
