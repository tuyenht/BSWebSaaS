<?php

use App\Modules\Admin\Notifications\VerifyEmailLinkNotification;
use App\Modules\Admin\Support\SignInVerificationMail;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

/*
 * An email-verification link names the account by its ulid, never by the raw bigint id (a mail
 * that carries the id lets anyone who gets one guess how many accounts exist). A link signed
 * before the change still opens until it expires; a key that names no account is refused.
 */

function verifyLinkFor(string $route, string $key, User $user): string
{
    return URL::temporarySignedRoute($route, now()->addMinutes(30), [
        'id' => $key,
        'hash' => sha1($user->getEmailForVerification()),
    ]);
}

it('mails a link that names the account by its ulid, not its id', function (): void {
    seedTenancy();
    URL::forceRootUrl('http://a.test');
    $user = User::factory()->unverified()->create();

    Notification::fake();
    SignInVerificationMail::send($user);
    $sent = Notification::sent($user, VerifyEmailLinkNotification::class)->sole();
    $url = Cast::string((new ReflectionProperty($sent, 'verifyUrl'))->getValue($sent));

    expect($url)->toContain('/email/verify/'.$user->ulid.'/')
        ->and($url)->not->toContain('/email/verify/'.$user->id.'/');
    // a worker that comes to the mail after its link has ended sends none
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($sent->validUntil)->toBe((int) $query['expires']);

    $this->get($url)->assertRedirect();
    expect($user->fresh()?->hasVerifiedEmail())->toBeTrue();
});

it('verifies through a ulid link on a website and on the platform console', function (string $route, string $root, string $login): void {
    seedTenancy();
    URL::forceRootUrl($root);
    $user = User::factory()->unverified()->create();

    $this->get(verifyLinkFor($route, $user->ulid, $user))->assertRedirect(route($login));

    expect($user->fresh()?->hasVerifiedEmail())->toBeTrue();
})->with([
    'website' => ['admin.verification.verify', 'http://a.test', 'admin.login'],
    'platform' => ['platform.verification.verify', 'http://platform.bswebsaas.test', 'platform.login'],
]);

it('still opens a link signed with the numeric id before the change', function (string $route, string $root, string $login): void {
    seedTenancy();
    URL::forceRootUrl($root);
    $user = User::factory()->unverified()->create();

    $this->get(verifyLinkFor($route, (string) $user->id, $user))->assertRedirect(route($login));

    expect($user->fresh()?->hasVerifiedEmail())->toBeTrue();
})->with([
    'website' => ['admin.verification.verify', 'http://a.test', 'admin.login'],
    'platform' => ['platform.verification.verify', 'http://platform.bswebsaas.test', 'platform.login'],
]);

it('refuses a signed ulid link whose hash is of another address', function (): void {
    seedTenancy();
    URL::forceRootUrl('http://a.test');
    $user = User::factory()->unverified()->create();

    $link = URL::temporarySignedRoute('admin.verification.verify', now()->addMinutes(30), [
        'id' => $user->ulid,
        'hash' => sha1('someone-else@example.com'),
    ]);
    $this->get($link)->assertForbidden();

    expect($user->fresh()?->hasVerifiedEmail())->toBeFalse();
});

it('refuses a signed link whose key names no account, without a server error', function (string $key): void {
    seedTenancy();
    URL::forceRootUrl('http://a.test');
    $user = User::factory()->unverified()->create();

    $this->get(verifyLinkFor('admin.verification.verify', $key, $user))->assertForbidden();

    expect($user->fresh()?->hasVerifiedEmail())->toBeFalse();
})->with([
    'unknown ulid' => ['01JZZZZZZZZZZZZZZZZZZZZZZZ'],
    'not a key' => ['abc'],
    'past bigint' => ['99999999999999999999'],
    'zero' => ['0'],
]);

it('refuses a signed link whose numeric key is the account\'s id written another way', function (Closure $key): void {
    seedTenancy();
    URL::forceRootUrl('http://a.test');
    $user = User::factory()->unverified()->create();

    $this->get(verifyLinkFor('admin.verification.verify', $key($user->id), $user))->assertForbidden();

    expect($user->fresh()?->hasVerifiedEmail())->toBeFalse();
})->with([
    'leading zero' => [fn (int $id): string => '0'.$id],
    'trailing newline' => [fn (int $id): string => $id."\n"],
]);

it('refuses a signed numeric link that names another account with this one\'s hash', function (): void {
    seedTenancy();
    URL::forceRootUrl('http://a.test');
    $user = User::factory()->unverified()->create();
    $other = User::factory()->unverified()->create();

    $this->get(verifyLinkFor('admin.verification.verify', (string) $other->id, $user))->assertForbidden();

    expect($user->fresh()?->hasVerifiedEmail())->toBeFalse()
        ->and($other->fresh()?->hasVerifiedEmail())->toBeFalse();
});

it('refuses a ulid link whose signature was not made by the platform', function (): void {
    seedTenancy();
    URL::forceRootUrl('http://a.test');
    $user = User::factory()->unverified()->create();

    // an unsigned request is refused before the accounts are read
    $read = 0;
    DB::listen(function (QueryExecuted $query) use (&$read): void {
        $read += preg_match('/\bfrom\s+"?users"?/i', $query->sql);
    });
    $this->get(route('admin.verification.verify', ['id' => $user->ulid, 'hash' => sha1($user->getEmailForVerification())]))->assertForbidden();

    expect($read)->toBe(0)
        ->and($user->fresh()?->hasVerifiedEmail())->toBeFalse();
});
