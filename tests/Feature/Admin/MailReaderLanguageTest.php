<?php

use App\Modules\Admin\Listeners\TellSiteAboutDomain;
use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Notifications\DomainHelpRequestNotification;
use App\Modules\Admin\Notifications\DomainNoticeNotification;
use App\Modules\Admin\Notifications\NewWebsiteRequestedNotification;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Notifications\ServiceQuoteRequestedNotification;
use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Admin\Notifications\TrackingHelpRequestNotification;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Notifications\VerifyEmailLinkNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\SignInVerificationMail;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Finder\Finder;

/*
 * A mail is written by a queue worker, whose own language is the app default and says nothing about
 * the person reading it. Every notice to a person is in the language they use: the one on their screen
 * when they did the thing themselves, else the one they saved, else their website's default.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    seedTenancy();
    config(['queue.default' => 'sync', 'mail.default' => 'array']);
});

/** The site's default language, as an operator set it. */
function mrlSiteLanguage(string $code): void
{
    $rows = DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1);
    $rows->clone()->update(['is_default' => false]);
    DB::connection('pgsql_admin')->table('site_locales')->updateOrInsert(
        ['site_id' => 1, 'locale' => $code],
        ['is_default' => true, 'enabled' => true],
    );
}

/** @return list<string> the subjects of the mails sent while $do runs, the worker's own language being English */
function mrlSubjects(Closure $do): array
{
    $subjects = [];
    Event::listen(MessageSending::class, function (MessageSending $event) use (&$subjects): void {
        $subjects[] = (string) $event->message->getSubject();
    });
    app()->setLocale('en');
    app(Tenancy::class)->enter(1, $do);

    return $subjects;
}

it('writes a notice to somebody else in the language they saved, else in their website’s', function (?string $saved, string $site, string $want): void {
    mrlSiteLanguage($site);
    $user = User::factory()->create();
    if ($saved !== null) {
        UserPreferences::set($user, ['locale'], $saved);
    }
    $user = $user->fresh();

    $subjects = mrlSubjects(fn () => $user->notify((new SupportSignInNotification('Hoa', 'Lan', 'Sửa menu', '24/12/2026 10:53'))->forCurrentSite()));

    expect($user)->toBeInstanceOf(HasLocalePreference::class)
        ->and($subjects)->toBe([__('notifications.mail.support_sign_in_subject', [], $want)])
        ->and(app()->getLocale())->toBe('en');
})->with([
    'nothing saved, a Vietnamese website' => [null, 'vi', 'vi'],
    'nothing saved, an English website' => [null, 'en', 'en'],
    'Japanese saved, a Vietnamese website' => ['ja', 'vi', 'ja'],
    'a saved language the admin does not ship' => ['xx', 'vi', 'vi'],
    'a saved value that is no language' => ['../vi', 'vi', 'vi'],
]);

it('writes the request for a further website in the account owner’s own language', function (): void {
    mrlSiteLanguage('vi');
    $owner = User::factory()->create();
    UserPreferences::set($owner, ['locale'], 'ja');
    $owner = $owner->fresh();

    $subjects = mrlSubjects(fn () => $owner->notify(new NewWebsiteRequestedNotification(['by_platform' => false, 'actor' => 'Lan'], 'A', null)));

    expect($subjects)->toBe([__('notifications.mail.new_website_asked_subject', [], 'ja')]);
});

it('writes a notice about one’s own account in the language of the screen, whatever was saved', function (): void {
    Notification::fake();
    $user = User::factory()->create();
    UserPreferences::set($user, ['locale'], 'ja');
    app()->setLocale('zh');

    app(Tenancy::class)->enter(1, function () use ($user): void {
        (new ReflectionMethod(AccountPasskeys::class, 'tell'))->invoke(app(AccountPasskeys::class), $user, true, (new Passkey)->forceFill(['rp_id' => 'site-a.test']));
    });
    SignInVerificationMail::send($user);

    Notification::assertSentTo($user, TwoFactorDisabledNotification::class, fn (TwoFactorDisabledNotification $n): bool => $n->locale === 'zh');
    Notification::assertSentTo($user, VerifyEmailLinkNotification::class, fn (VerifyEmailLinkNotification $n): bool => $n->locale === 'zh');
});

it('writes the reset link in the language of the screen that asked for it', function (): void {
    Notification::fake();
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'mrl-member', []);
        app()->setLocale('ja');
        ForgotPassword::sendLink($user->email);
    });

    Notification::assertSentTo($user, ResetPasswordLinkNotification::class, fn (ResetPasswordLinkNotification $n): bool => $n->locale === 'ja');
});

it('tells each manager about a domain in their own language', function (): void {
    mrlSiteLanguage('vi');
    [$plain, $english] = User::factory()->count(2)->create()->all();
    UserPreferences::set($english, ['locale'], 'en');
    app()->setLocale('ja');
    Notification::fake();

    app(Tenancy::class)->enter(1, function () use ($plain, $english): void {
        Notification::send([$plain, $english->fresh()], new DomainNoticeNotification('lost', ['shop.test'], null));

        Notification::assertSentTo($plain, DomainNoticeNotification::class, fn ($n, $channels, $to, ?string $locale): bool => $locale === 'vi');
        Notification::assertSentTo($english, DomainNoticeNotification::class, fn ($n, $channels, $to, ?string $locale): bool => $locale === 'en');
    });
});

it('sends each manager of a website’s domain a mail in their own language, from a worker that is on no website', function (string $site): void {
    mrlSiteLanguage($site);
    truncateRbac(); // nobody else manages it
    test()->artisan('rbac:sync')->assertSuccessful();
    [$plain, $japanese] = User::factory()->count(2)->create()->all();
    UserPreferences::set($japanese, ['locale'], 'ja');
    app(Tenancy::class)->enter(1, function () use ($plain, $japanese): void {
        grantRole($plain, 'mrl-domains', ['domains.manage']);
        grantRole($japanese, 'mrl-domains', ['domains.manage']);
    });
    $sent = [];
    Event::listen(MessageSending::class, function (MessageSending $event) use (&$sent): void {
        $sent[$event->message->getTo()[0]->getAddress()] = (string) $event->message->getSubject();
    });
    app()->setLocale('zh');

    app(TellSiteAboutDomain::class)->handle(new DomainNeedsAttention(1, 'lost', ['shop.test']));

    $subject = static fn (string $code): string => __('notifications.mail.domain_lost_subject', ['domains' => 'shop.test'], $code);
    expect($sent)->toEqualCanonicalizing([$plain->email => $subject($site), $japanese->email => $subject('ja')])
        ->and($sent[$plain->email])->toBe($subject($site))
        ->and(app()->getLocale())->toBe('zh');
})->with(['vi', 'en']);

it('writes a request for help in the support team’s language, not the worker’s', function (Closure $notice, string $key): void {
    $subjects = mrlSubjects(fn () => Notification::route('mail', 'support@platform.test')->notify($notice()));

    expect($subjects)->toHaveCount(1)
        ->and($subjects[0])->toBe(__($key, ['site' => 'A', 'domain' => 'shop.test', 'address' => 'shop.test', 'name' => 'Lan', 'email' => 'lan@shop.test', 'website' => 'A'], 'vi'));
})->with([
    'pointing a domain' => [fn () => new DomainHelpRequestNotification('A', 'shop.test', 'Lan', 'lan@shop.test', []), 'notifications.mail.domain_help_subject'],
    'setting up tracking' => [fn () => new TrackingHelpRequestNotification('A', 'shop.test', 'Lan', 'lan@shop.test'), 'notifications.mail.tracking_help_subject'],
    'quoting services' => [fn () => new ServiceQuoteRequestedNotification('Lan', 'lan@shop.test', 'A', 'shop.test', []), 'notifications.mail.service_quote_subject'],
]);

it('names the reader’s language on every mail sent to a bare address', function (): void {
    // A bare address has no saved language: whoever sends to one says which language it is.
    expect(new AnonymousNotifiable)->not->toBeInstanceOf(HasLocalePreference::class);

    $silent = [];
    $sends = 0;
    foreach (Finder::create()->files()->name('*.php')->in(app_path()) as $file) {
        $code = $file->getContents();
        // each send on its own: the statement itself, and the code that made its notice in the same method
        foreach (array_slice(explode("Notification::route('mail'", $code), 1) as $n => $after) {
            $sends++;
            $before = implode("Notification::route('mail'", array_slice(explode("Notification::route('mail'", $code), 0, $n + 1));
            $method = substr($before, (int) strrpos($before, ' function ')).substr($after, 0, (int) strpos($after, ';'));
            if (str_contains($method, '->locale(')) {
                continue;
            }
            preg_match_all('/new (\w+)\(/', $code, $made);
            $notices = 0;
            foreach (array_unique($made[1]) as $class) {
                foreach (glob(app_path("Modules/*/Notifications/{$class}.php")) ?: [] as $path) {
                    $notices++;
                    if (! str_contains((string) file_get_contents($path), '$this->locale = ')) {
                        $silent[] = $file->getFilename().': '.$class;
                    }
                }
            }
            // No notice made in this file: the send must name the language itself. (A file that makes one notice and
            // sends another one built elsewhere is not told apart; no send does that.)
            if ($notices === 0) {
                $silent[] = $file->getFilename().': no language named';
            }
        }
    }
    expect($sends)->toBeGreaterThan(5)
        ->and($silent)->toBe([]);
});
