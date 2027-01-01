<?php

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\Users\Index;
use App\Modules\Admin\Notifications\MemberInvitationNotification;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\MailHostGuard;
use App\Modules\Admin\Support\SignInVerificationMail;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Timebox;
use Livewire\Livewire;
use Tests\Fixtures\RecordingQueue;
use Tests\Fixtures\SoftPasskey;

/*
 * Mail about a row the request writes (an invitation's or a reset link's token, a passkey)
 * is queued only once that row is committed: a request that ends in a fault sends nobody a dead
 * link or news of something that did not happen. With no open transaction it leaves at once. The reset
 * mail's later push must not tell an address with an account from one without.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableMembers();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, invitations, invitation_roles, users, audit_logs, site_settings, platform_settings restart identity cascade');
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['93.184.216.34']));
    $this->queue = RecordingQueue::install();
});

/** Records each floor it is asked for and returns at once (no sleeping in tests). */
function mailCommitTimebox(): Timebox
{
    $box = new class extends Timebox
    {
        /** @var list<int> */
        public array $floors = [];

        public function call(callable $callback, int $microseconds): mixed
        {
            $this->floors[] = $microseconds;

            return $callback($this);
        }
    };
    app()->instance(Timebox::class, $box);

    return $box;
}

/**
 * Does $work in a real request of site 1 that then ends as usual or in a fault. Returns what was queued
 * before the request was over.
 */
function mailCommitRequest(Closure $work, bool $fails): int
{
    $early = 0;
    Route::middleware(['web', SetCurrentSite::class])->get('/_mail', function () use ($work, $fails, &$early): string {
        $work();
        $early = count(test()->queue->pushed);
        if ($fails) {
            throw new RuntimeException('broken');
        }

        return 'done';
    });
    test()->get('http://a.test/_mail')->assertStatus($fails ? 500 : 200);

    return $early;
}

/** A member of site 1 holding the corporate role template $name, at its own level. */
function mailCommitMember(string $name): User
{
    $user = blockLibraryUser(1, $name);
    $level = PermissionRegistry::tenantRoleTemplates('corporate')[$name]['level'];
    app(Tenancy::class)->enter(1, fn () => Role::findByName($name, PermissionRegistry::GUARD)->forceFill(['level' => $level, 'is_system' => true])->save());
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

it('queues a member invitation only once its request commits', function (bool $fails): void {
    $owner = mailCommitMember('owner');
    mailCommitMember('viewer');

    // a component test makes requests of its own, so the answer the router would give is built here
    $early = app(Tenancy::class)->enter(1, function () use ($owner, $fails): Response {
        Livewire::actingAs($owner)->test(Index::class)
            ->set('inviteEmail', 'moi@example.test')->set('inviteRoles', ['viewer'])
            ->call('sendInvites')->assertHasNoErrors()->assertSet('inviteResults.0.ok', true);
        $answer = new Response((string) count($this->queue->pushed), $fails ? 500 : 200);

        return $fails ? $answer->withException(new RuntimeException('broken')) : $answer;
    });

    expect($early->getContent())->toBe('0')
        ->and($this->queue->notices(MemberInvitationNotification::class))->toBe($fails ? 0 : 1)
        ->and(DB::connection('pgsql_admin')->table('invitations')->where('email', 'moi@example.test')->count())->toBe($fails ? 0 : 1);
})->with(['fault' => [true], 'success' => [false]]);

it('queues a reset link only once its request commits', function (bool $fails): void {
    mailCommitTimebox();
    $member = mailCommitMember('viewer');

    $early = mailCommitRequest(fn () => ForgotPassword::sendLink($member->email), $fails);

    expect($early)->toBe(0)
        ->and($this->queue->notices(ResetPasswordLinkNotification::class))->toBe($fails ? 0 : 1)
        ->and(DB::connection('pgsql_admin')->table('password_reset_tokens')->where('email', $member->email)->count())->toBe($fails ? 0 : 1)
        // only mails sent count toward the account's hour
        ->and((int) RateLimiter::attempts('admin-forgot-account:'.sha1('user|'.$member->id)))->toBe($fails ? 0 : 1);
})->with(['fault' => [true], 'success' => [false]]);

it('queues a verification link only once its request commits', function (bool $fails): void {
    $member = mailCommitMember('viewer');
    $member->forceFill(['email_verified_at' => null])->save();

    $early = mailCommitRequest(fn () => SignInVerificationMail::send($member), $fails);

    expect($early)->toBe(0)
        ->and($this->queue->pushed)->toHaveCount($fails ? 0 : 1)
        // only mails queued count toward the account's hour
        ->and((int) RateLimiter::attempts('email-verify-send:'.$member->id))->toBe($fails ? 0 : 1);
})->with(['fault' => [true], 'success' => [false]]);

it('answers as usual when the verification link cannot be queued, and does not count it toward the hour', function (): void {
    Exceptions::fake();
    $member = mailCommitMember('viewer');
    $member->forceFill(['email_verified_at' => null])->save();
    $this->queue->fault = new RuntimeException('the queue is down');

    mailCommitRequest(fn () => SignInVerificationMail::send($member), false);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the queue is down');
    expect((int) RateLimiter::attempts('email-verify-send:'.$member->id))->toBe(0);
});

it('mails no seventh verification link of the hour when another sign-in takes the sixth place first, and does not count the refused one', function (): void {
    $member = mailCommitMember('viewer');
    $member->forceFill(['email_verified_at' => null])->save();
    $key = 'email-verify-send:'.$member->id;
    foreach (range(1, 5) as $_) {
        RateLimiter::hit($key, 3600);
    }
    // the other sign-in counts right after this one has looked at the counter
    $other = true;
    Event::listen(CacheHit::class, function (CacheHit $event) use (&$other, $key): void {
        if ($other && $event->key === $key) {
            $other = false;
            RateLimiter::hit($key, 3600);
        }
    });

    SignInVerificationMail::send($member);

    expect($other)->toBeFalse()
        ->and($this->queue->pushed)->toHaveCount(0)
        ->and((int) RateLimiter::attempts($key))->toBe(6);
});

it('queues a passkey notice only once its request commits', function (bool $fails): void {
    $member = mailCommitMember('viewer');
    $key = new SoftPasskey('a.test');

    $early = mailCommitRequest(function () use ($member, $key): void {
        app()->instance('request', Request::create('https://a.test/admin/account'));
        $passkeys = app(AccountPasskeys::class);
        expect($passkeys->add($member, $key->create($passkeys->options($member, 'password')), 'Điện thoại'))->not->toBeNull();
    }, $fails);

    // the bell and the mail
    expect($early)->toBe(0)
        ->and($this->queue->notices(TwoFactorDisabledNotification::class))->toBe($fails ? 0 : 2)
        ->and(DB::connection('pgsql_admin')->table('user_passkeys')->count())->toBe($fails ? 0 : 1);
})->with(['fault' => [true], 'success' => [false]]);

it('sends every notice of a changed sign-in factor after the commit', function (string $file, string $language): void {
    $code = (string) file_get_contents(app_path($file));

    expect(substr_count($code, 'new TwoFactorDisabledNotification('))->toBeGreaterThan(0)
        ->toBe(substr_count($code, "->forCurrentSite()->locale({$language})->tellAfterCommit(\$user)"));
})->with([
    ['Modules/Admin/Livewire/Account.php', 'app()->getLocale()'],
    ['Modules/Admin/Support/AccountPasskeys.php', 'ReaderLocale::of($user)'],
]);

it('answers as usual, and puts it on record, when the notice of a saved change cannot be queued', function (): void {
    Exceptions::fake();
    $member = mailCommitMember('viewer');
    $key = new SoftPasskey('a.test');
    $this->queue->fault = new RuntimeException('the queue is down');

    mailCommitRequest(function () use ($member, $key): void {
        app()->instance('request', Request::create('https://a.test/admin/account'));
        $passkeys = app(AccountPasskeys::class);
        expect($passkeys->add($member, $key->create($passkeys->options($member, 'password')), 'Điện thoại'))->not->toBeNull();
    }, false);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the queue is down');
    expect(DB::connection('pgsql_admin')->table('user_passkeys')->count())->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.2fa.passkey_added_notice_failed')->count())->toBe(1);
});

it('queues a verification link at once where no transaction is open', function (): void {
    SignInVerificationMail::send(User::factory()->unverified()->create());

    expect($this->queue->pushed)->toHaveCount(1);
});

it('queues a reset link and a passkey notice at once where no transaction is open', function (): void {
    mailCommitTimebox();
    $user = User::factory()->create();
    ForgotPassword::sendLink($user->email);
    expect($this->queue->notices(ResetPasswordLinkNotification::class))->toBe(1);

    app()->instance('request', Request::create('https://site-a.test/admin/account'));
    $passkeys = app(AccountPasskeys::class);
    $passkeys->add($user, new SoftPasskey('site-a.test')->create($passkeys->options($user, 'password')), 'Điện thoại');
    expect($this->queue->notices(TwoFactorDisabledNotification::class))->toBe(2);
});

it('spends the same floors after the commit for an address with an account, without one, or of another website', function (string $who): void {
    $email = match ($who) {
        'member' => mailCommitMember('viewer')->email,
        'stranger' => User::factory()->create()->email,
        default => 'nobody@example.test',
    };
    $box = mailCommitTimebox();

    app(Tenancy::class)->enter(1, function () use ($email, $box): void {
        Livewire::test(ForgotPassword::class)->set('email', $email)->call('submit')->assertSet('sent', true);
        expect($box->floors)->toBe([ForgotPassword::REPLY_FLOOR_US]);
    });

    expect($box->floors)->toBe([ForgotPassword::REPLY_FLOOR_US, ForgotPassword::QUEUE_FLOOR_US])
        ->and($this->queue->notices(ResetPasswordLinkNotification::class))->toBe($who === 'member' ? 1 : 0);
})->with(['member', 'stranger', 'nobody']);
