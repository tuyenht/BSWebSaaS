<?php

use App\Modules\Admin\Livewire\Login;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * A platform operator signs in on the console only. On a website's own sign-in page (a platform
 * subdomain or a customer's domain, where no bot check may be asked) the operator's right password
 * is answered exactly like a wrong one: the same line, the same audit action, the same counters, no
 * code mailed. So a website's page can neither be used to guess an operator's password nor to
 * confirm one, and the console's own bot check cannot be side-stepped.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config([
        'services.turnstile.site_key' => '',
        'services.turnstile.secret_key' => '',
        'tenancy.base_domains' => ['baoson.net'],
        'tenancy.primary_base' => 'baoson.net',
        'tenancy.platform_host' => 'website.baoson.net',
    ]);
    Notification::fake();
    Http::fake();
});

function operatorAccount(): User
{
    $operator = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    return $operator;
}

function operatorSignIn(string $host, User $user, string $password): Testable
{
    URL::forceRootUrl('https://'.$host);

    return Livewire::test(Login::class)->set('email', $user->email)->set('password', $password)->call('login');
}

it('answers an operator\'s right password on a website\'s page exactly like a wrong one', function (string $host): void {
    $operator = operatorAccount();

    $wrong = operatorSignIn($host, $operator, 'not-the-password');
    $right = operatorSignIn($host, $operator, 'correct-horse');

    expect($right->errors()->get('email'))->toBe($wrong->errors()->get('email'))
        ->and($right->errors()->get('email'))->toBe([__('auth.invalid_credentials')]);
    $right->assertNoRedirect();
    $this->assertGuest();
    Notification::assertNothingSent();

    $actions = DB::connection('pgsql_admin')->table('audit_logs')->orderBy('id')->pluck('action')->all();
    expect($actions)->toBe(['auth.login.failed', 'auth.login.failed']);
})->with(['a platform subdomain' => 'av1.baoson.net', 'a customer domain' => 'ckanvinh.vn']);

it('counts an operator\'s right password on a website\'s page toward the lockout like a wrong one', function (): void {
    $operator = operatorAccount();

    foreach (range(1, 5) as $i) {
        operatorSignIn('ckanvinh.vn', $operator, 'correct-horse')->assertHasErrors('email');
    }

    $locked = operatorSignIn('ckanvinh.vn', $operator, 'correct-horse');
    expect($locked->errors()->first('email'))->not->toBe(__('auth.invalid_credentials'));
    $this->assertGuest();
});

it('still lets an operator sign in on the console', function (): void {
    $operator = operatorAccount();

    operatorSignIn('website.baoson.net', $operator, 'correct-horse')->assertHasNoErrors()->assertRedirect();
});

it('still lets a website member sign in on the website\'s page', function (): void {
    $member = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    operatorSignIn('ckanvinh.vn', $member, 'correct-horse')->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'));
});
