<?php

use App\Modules\Admin\Livewire\Login;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\ClientAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The sign-in page's bot check follows the host it is opened on. A host the platform's Turnstile
 * widget serves (a platform base domain or a name under it) shows the widget and asks for a token
 * solved on that very host; a customer's own domain (never through our Cloudflare, where the widget
 * answers with error 110200) shows no widget and asks for no token: the per-address limits and the
 * second step still guard it.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    config([
        'services.turnstile.site_key' => 'test-site',
        'services.turnstile.secret_key' => 'test-secret',
        'tenancy.base_domains' => ['baoson.net'],
        'tenancy.primary_base' => 'baoson.net',
    ]);
    Notification::fake();
});

function signInOn(string $host, string $token, string $password = 'correct-horse'): Testable
{
    URL::forceRootUrl('https://'.$host);
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    return Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', $password)
        ->set('turnstileToken', $token)
        ->call('login');
}

it('shows no widget on a customer domain and signs in without a token', function (): void {
    Http::fake();
    URL::forceRootUrl('https://ckanvinh.vn');

    Livewire::test(Login::class)->assertDontSeeHtml('cf-turnstile')->assertDontSeeHtml('data-bs-turnstile-token');

    signInOn('ckanvinh.vn', '')->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'));
    Http::assertNothingSent();
});

it('shows the widget on a platform host and refuses a sign-in without a token', function (): void {
    URL::forceRootUrl('https://av1.baoson.net');

    Livewire::test(Login::class)->assertSeeHtml('cf-turnstile');

    signInOn('av1.baoson.net', '')->assertHasErrors('email')->assertNoRedirect();
    $this->assertGuest();
});

it('takes a token solved on the same platform host and refuses one solved on another', function (string $solvedOn, bool $passes): void {
    Http::fake(['*siteverify*' => Http::response(['success' => true, 'hostname' => $solvedOn])]);

    $test = signInOn('av1.baoson.net', 'a-token');

    $passes
        ? $test->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'))
        : $test->assertHasErrors('email')->assertNoRedirect();
})->with([
    'same host' => ['av1.baoson.net', true],
    'another site of the platform' => ['shop.baoson.net', false],
    'a customer domain' => ['ckanvinh.vn', false],
]);

it('refuses a try whose ceiling is used up before asking Cloudflare anything', function (string $ceiling): void {
    Http::fake(['*siteverify*' => Http::response(['success' => true, 'hostname' => 'av1.baoson.net'])]);
    $email = 'someone@example.test';
    $bucket = ClientAddress::bucket('127.0.0.1');
    [$key, $max] = $ceiling === 'email+address'
        ? ['admin-login:'.sha1($email.'|'.$bucket), 5]
        : ['admin-login-ip:'.sha1($bucket), 30];
    foreach (range(1, $max) as $i) {
        RateLimiter::hit($key, 900);
    }

    URL::forceRootUrl('https://av1.baoson.net');
    Livewire::test(Login::class)->set('email', $email)->set('password', 'whatever')->set('turnstileToken', 'a-token')->call('login')
        ->assertHasErrors('email')->assertNoRedirect();

    Http::assertNothingSent();
})->with(['email+address', 'address']);
