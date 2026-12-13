<?php

use App\Modules\Signup\Support\SignupTurnstile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/*
 * The bot check on sign-up fails closed: no keys outside a developer's machine or the tests, a missing
 * or rejected token, or Cloudflare unreachable all refuse. Sign-in may let a Cloudflare outage
 * through; sign-up never does.
 */

beforeEach(function (): void {
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret-key']);
});

afterEach(function (): void {
    app()->detectEnvironment(fn (): string => 'testing');
});

it('refuses every sign-up in production when the keys are missing', function (string $missing): void {
    config(["services.turnstile.{$missing}" => '']);
    app()->detectEnvironment(fn (): string => 'production');

    expect(app(SignupTurnstile::class)->passes('any-token', '203.0.113.7'))->toBeFalse()
        ->and(app(SignupTurnstile::class)->active())->toBeFalse();
})->with(['secret key' => ['secret_key'], 'site key' => ['site_key']]);

it('refuses on a staging server with no keys too: only a developer machine or the tests may skip it', function (): void {
    config(['services.turnstile.secret_key' => '']);
    app()->detectEnvironment(fn (): string => 'staging');

    expect(app(SignupTurnstile::class)->passes('any-token'))->toBeFalse();

    app()->detectEnvironment(fn (): string => 'local');
    expect(app(SignupTurnstile::class)->passes(null))->toBeTrue();
});

it('passes a token Cloudflare accepts and refuses one it rejects or that is missing', function (): void {
    Http::fake(['*' => Http::sequence()->push(['success' => true, 'hostname' => 'signup.test'])->push(['success' => false])]);
    $check = app(SignupTurnstile::class);

    expect($check->active())->toBeTrue()
        ->and($check->passes('good-token', '203.0.113.7'))->toBeTrue()
        ->and($check->passes('bad-token', '203.0.113.7'))->toBeFalse()
        ->and($check->passes(null))->toBeFalse()
        ->and($check->passes(''))->toBeFalse();
});

it('refuses when Cloudflare cannot be reached, never letting the sign-up through', function (): void {
    Http::fake(fn () => throw new ConnectionException('Cloudflare unreachable'));

    expect(app(SignupTurnstile::class)->passes('token'))->toBeFalse();
});

it('refuses when Cloudflare answers with a server error, even one claiming success', function (): void {
    Http::fake(['*' => Http::response(['success' => true], 503)]);

    expect(app(SignupTurnstile::class)->passes('token'))->toBeFalse();
});

it('refuses a token solved on another host than the sign-up host, or with no host reported', function (array $answer, bool $passes): void {
    Http::fake(['*' => Http::response($answer)]);

    expect(app(SignupTurnstile::class)->passes('token', '203.0.113.7'))->toBe($passes);
})->with([
    'the sign-up host' => [['success' => true, 'hostname' => 'signup.test'], true],
    'the sign-up host in capitals' => [['success' => true, 'hostname' => 'SIGNUP.test'], true],
    'a website sharing the site key' => [['success' => true, 'hostname' => 'shop.example.vn'], false],
    'no host reported' => [['success' => true], false],
]);
