<?php

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Support\MailHostGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Illuminate\Support\Timebox;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * One account gets at most six reset mails an hour, whoever asks and from wherever: every source
 * address and every host (the platform console, a website's admin) shares the account's count. The
 * ask past it sends nothing and answers exactly like a sent one, and like an ask for an address with
 * no account, so the ceiling tells nobody whether an account exists. Only mails actually sent count:
 * an ask the broker holds back (a second one inside its minute) uses none of the six.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['93.184.216.34']));
    // The reply floor is a second; the tests count mails, not time.
    app()->instance(Timebox::class, new class extends Timebox
    {
        public function call(callable $callback, int $microseconds): mixed
        {
            return $callback($this);
        }
    });
    $this->freezeSecond();
    Notification::fake();
});

/** A site-1 member: the website's «Quên mật khẩu» serves only them. */
function rmcMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'rmc-member', []));
    app(TeamContext::class)->forget();

    return $user;
}

/**
 * Asks «Quên mật khẩu» for $email on the platform console ($site null) or a website, a minute after the
 * last ask (past the broker's own one-a-minute hold). With $ip, the ask comes from that address through
 * the page's sending step (a Livewire test call always comes from 127.0.0.1); without, through the page
 * itself, whose answered state is returned.
 */
function rmcAsk(string $email, ?string $ip = null, ?int $site = null, bool $nextMinute = true): ?Testable
{
    if ($nextMinute) {
        test()->travel(61)->seconds();
    }
    $ask = $ip === null
        ? fn (): Testable => Livewire::test(ForgotPassword::class)->set('email', $email)->call('submit')
        : function () use ($email, $ip): null {
            app()->instance('request', Request::create(request()->getSchemeAndHttpHost().'/admin/forgot-password', 'POST', server: ['REMOTE_ADDR' => $ip]));
            ForgotPassword::sendLink($email);

            return null;
        };

    return $site === null ? $ask() : app(Tenancy::class)->enter($site, $ask);
}

/** The account's own hourly count of reset mails. */
function rmcCount(User $user): int
{
    return (int) RateLimiter::attempts('admin-forgot-account:'.sha1('user|'.$user->id));
}

/** What the visitor sees and the state they are left in, without Livewire's per-render ids. */
function rmcReply(?Testable $page): array
{
    expect($page)->not->toBeNull();
    assert($page instanceof Testable);
    $page->assertStatus(200)->assertHasNoErrors()->assertSet('sent', true)->assertSet('email', '');

    return [
        'html' => preg_replace('/\s(wire:snapshot|wire:effects|wire:id|wire:name)="[^"]*"/', '', $page->html()),
        'sent' => $page->get('sent'),
        'email' => $page->get('email'),
    ];
}

it('sends the sixth reset mail of the hour to an account but not the seventh, whatever address asks, with the same reply', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 5) as $i) {
        rmcAsk($user->email, '203.0.113.'.$i);
    }
    $replies = [6 => rmcReply(rmcAsk($user->email)), 7 => rmcReply(rmcAsk($user->email))];

    Notification::assertSentToTimes($user, ResetPasswordLinkNotification::class, 6);
    expect($replies[7])->toBe($replies[6])
        // An address with no account answers the same way: the ceiling reveals nothing.
        ->and(rmcReply(rmcAsk('nobody-'.Str::random(8).'@example.test')))->toBe($replies[7]);

    // The hour over, the account may ask again.
    $this->travel(1)->hours();
    rmcAsk($user->email, '203.0.113.50');
    Notification::assertSentToTimes($user, ResetPasswordLinkNotification::class, 7);
});

it('counts the account the same on every host and however its address is typed', function (): void {
    $member = rmcMember();

    foreach (range(1, 3) as $i) {
        rmcAsk($member->email, '198.51.100.'.$i);                       // the platform console
        rmcAsk(Str::upper($member->email), '2001:db8:'.$i.'::1', site: 1); // the website's admin
    }
    Notification::assertSentToTimes($member, ResetPasswordLinkNotification::class, 6);

    rmcReply(rmcAsk($member->email, site: 1));
    Notification::assertSentToTimes($member, ResetPasswordLinkNotification::class, 6);
});

it('leaves another account\'s mails alone', function (): void {
    $capped = User::factory()->create();
    $other = User::factory()->create();

    foreach (range(1, 7) as $i) {
        rmcAsk($capped->email, '203.0.113.'.$i);
    }
    rmcReply(rmcAsk($other->email));

    Notification::assertSentToTimes($capped, ResetPasswordLinkNotification::class, 6);
    Notification::assertSentToTimes($other, ResetPasswordLinkNotification::class, 1);
});

it('uses none of the six for an ask the broker holds back inside its minute', function (): void {
    $user = User::factory()->create();

    rmcAsk($user->email, '203.0.113.1');
    rmcReply(rmcAsk($user->email, nextMinute: false)); // held back: no mail
    Notification::assertSentToTimes($user, ResetPasswordLinkNotification::class, 1);

    foreach (range(3, 7) as $i) {
        rmcAsk($user->email, '203.0.113.'.$i);
    }
    Notification::assertSentToTimes($user, ResetPasswordLinkNotification::class, 6);
});

it('keeps the sixth mail\'s link working after the seventh ask of the hour', function (): void {
    fakePwnedVerifier(); // breach check: treat the new password as not compromised
    $user = User::factory()->create();

    foreach (range(1, 6) as $i) {
        rmcAsk($user->email, '203.0.113.'.$i);
    }
    $sixth = Notification::sent($user, ResetPasswordLinkNotification::class)->last();
    assert($sixth instanceof ResetPasswordLinkNotification);
    $link = (new ReflectionProperty($sixth, 'resetUrl'))->getValue($sixth);
    parse_str((string) parse_url(is_string($link) ? $link : '', PHP_URL_QUERY), $query);
    $token = $query['token'] ?? null;
    expect($token)->toBeString()->not->toBe('');
    $row = fn (): array => (array) DB::table('password_reset_tokens')->where('email', $user->email)->first();
    $before = $row();

    rmcReply(rmcAsk($user->email)); // the seventh: capped, no mail

    Notification::assertSentToTimes($user, ResetPasswordLinkNotification::class, 6);
    expect($before)->not->toBe([])
        ->and($row())->toBe($before);

    Livewire::withQueryParams(['token' => $token, 'email' => $user->email])->test(ResetPassword::class)
        ->set('password', 'a-fresh-secure-pass')->set('password_confirmation', 'a-fresh-secure-pass')
        ->call('resetPassword')
        ->assertHasNoErrors()
        ->assertSet('done', true);
    expect(Hash::check('a-fresh-secure-pass', (string) $user->fresh()?->password))->toBeTrue();
});

it('counts no ask past the sixth mail, so the hour still holds exactly six', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 6) as $i) {
        rmcAsk($user->email, '203.0.113.'.$i);
    }
    expect(rmcCount($user))->toBe(6);
    $row = fn (): array => (array) DB::table('password_reset_tokens')->where('email', $user->email)->first();
    $before = $row();

    foreach (range(7, 9) as $i) {
        rmcAsk($user->email, '203.0.113.'.$i);
    }

    expect(rmcCount($user))->toBe(6)
        ->and($row())->toBe($before);
    Notification::assertSentToTimes($user, ResetPasswordLinkNotification::class, 6);
});

it('gives the count back when the mail cannot be queued, logs the failure and answers as usual', function (): void {
    $user = User::factory()->create();

    rmcAsk($user->email, '203.0.113.1');
    rmcAsk($user->email, '203.0.113.2');
    expect(rmcCount($user))->toBe(2);

    Exceptions::fake();
    $working = Notification::getFacadeRoot();
    Notification::swap(new class extends NotificationFake
    {
        public function send($notifiables, $notification): void
        {
            throw new RuntimeException('mail transport down');
        }
    });
    rmcReply(rmcAsk($user->email));
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'mail transport down');
    expect(rmcCount($user))->toBe(2);

    Notification::swap($working);
    rmcAsk($user->email, '203.0.113.4');
    expect(rmcCount($user))->toBe(3);
    Notification::assertSentToTimes($user, ResetPasswordLinkNotification::class, 3);
});

it('counts only mails sent when asks held back by the broker overlap asks past the cap', function (): void {
    $user = User::factory()->create();

    rmcAsk($user->email, '203.0.113.1'); // the one mail of the hour
    expect(rmcCount($user))->toBe(1);

    // Five asks inside the broker's minute arrive together: each is counted, then waits on the broker
    // while the next comes in. With all five in flight, five more asks arrive past the cap; then the
    // broker holds back each of the five and they give their counts back, innermost first.
    $ip = 10;
    $inFlight = [];
    foreach (range(1, 4) as $_) {
        $inFlight[] = function () use ($user, &$ip): void {
            rmcAsk($user->email, '203.0.113.'.$ip++, nextMinute: false);
        };
    }
    $inFlight[] = function () use ($user, &$ip): void {
        foreach (range(1, 5) as $_) {
            rmcAsk($user->email, '203.0.113.'.$ip++, nextMinute: false);
        }
    };
    $manager = Password::getFacadeRoot();
    assert($manager instanceof PasswordBrokerManager);
    Password::swap(new class($manager, $inFlight)
    {
        /** @param  list<Closure(): void>  $during */
        public function __construct(private PasswordBrokerManager $manager, private array $during) {}

        public function sendResetLink(array $credentials, ?Closure $callback = null): string
        {
            $next = array_shift($this->during);
            if ($next !== null) {
                $next();
            }

            return $this->manager->broker()->sendResetLink($credentials, $callback);
        }

        public function __call(string $method, array $parameters): mixed
        {
            return $this->manager->{$method}(...$parameters);
        }
    });

    rmcAsk($user->email, '203.0.113.9', nextMinute: false);

    Notification::assertSentToTimes($user, ResetPasswordLinkNotification::class, 1);
    expect(rmcCount($user))->toBe(1);
});
