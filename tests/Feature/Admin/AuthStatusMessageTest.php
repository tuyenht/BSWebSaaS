<?php

use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/*
 * A finished auth step says so — otherwise the user never learns the step worked and, typically,
 * starts it over. A password reset ends on its own page; a verified email redirects to the login page
 * with a one-shot `status` flash, which that page must show.
 */

it('confirms a completed password reset on the reset page, with the way to sign in', function (): void {
    seedTenancy();
    fakePwnedVerifier(); // breach check: treat the new password as not compromised
    $user = User::factory()->create();
    // The website's reset page serves its members only.
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'reset-member', []));
    $token = Password::createToken($user);

    app(Tenancy::class)->enter(1, function () use ($user, $token): void {
        Livewire::withQueryParams(['token' => $token, 'email' => $user->email])->test(ResetPassword::class)
            ->set('password', 'a-fresh-secure-pass')->set('password_confirmation', 'a-fresh-secure-pass')
            ->call('resetPassword')
            ->assertNoRedirect()
            ->assertSee(__('auth.reset_done'))->assertSee(__('auth.reset_done_next'))
            ->assertSeeHtml('role="status"')
            ->assertSeeHtml('<a href="'.route('admin.login').'" class="auth-submit"');
    });
});

it('keeps a confirmation on the login page over a wrong password', function (): void {
    seedTenancy();
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        session()->flash('status', __('auth.email_verified'));
        Livewire::test(Login::class)
            ->assertSee(__('auth.email_verified'))
            ->assertSeeHtml('role="status"')
            // a wrong password re-renders the page after the flash is gone: the notice keeps its words
            ->set('email', $user->email)->set('password', 'not-the-password')->call('login')
            ->assertSee(__('auth.email_verified'))
            ->assertDontSee(__('errors.warn.wiped'));
    });
});

it('lands a verified email on the login page with its confirmation', function (): void {
    seedTenancy();
    $user = User::factory()->unverified()->create();

    URL::forceRootUrl('http://a.test');
    $link = URL::temporarySignedRoute('admin.verification.verify', now()->addMinutes(30), [
        'id' => $user->ulid,
        'hash' => sha1($user->getEmailForVerification()),
    ]);

    $this->get($link)->assertRedirect(route('admin.login'));

    $this->get('http://a.test/admin/login')->assertSee(__('auth.email_verified'));
    expect($user->fresh()?->hasVerifiedEmail())->toBeTrue();
});
