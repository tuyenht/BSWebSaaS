<?php

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\FocusesAuthField;
use App\Modules\Admin\Livewire\Concerns\SwitchesLocale;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\ClientAddress;
use App\Modules\Admin\Support\SignInBotCheck;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\ResetLinks;
use App\Modules\Rbac\Http\Middleware\EnsureTenantMember;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterGiveBack;
use App\Modules\Shared\Support\LimiterTake;
use App\Modules\Tenancy\Context\CurrentSite;
use Closure;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Throwable;

/**
 * Tenant admin "forgot password" request. Validates the email and always replies with
 * the same generic confirmation to avoid account enumeration. Actual reset-link delivery
 * (mailer + token broker) is wired separately — this screen is the request entry point.
 *
 * Abuse-throttled like Login: reset mail carries the website's sender name and counts on its
 * mail log, so an un-throttled spray would weaponise its identity. Two hourly ceilings (per
 * email+IP, per IP) bound it, and a third bounds the mails one account receives, whatever address
 * or host asks; a throttled request returns the SAME generic message so the cap itself leaks nothing.
 *
 * On a website's host a link goes only to someone who may enter that website's admin (the same
 * rule as EnsureTenantMember); anyone else gets the same reply and no mail. The account is shared
 * by every website, so a website must never be able to start a reset of an account it does not
 * hold. The link itself always leaves through the platform's outbox (TenantMailer::applyPlatform()).
 * The platform console (no website) serves every account, as before.
 */
#[Layout('admin::layouts.auth')]
final class ForgotPassword extends Component
{
    use FocusesAuthField;
    use SwitchesLocale;

    private const int MAX_PER_EMAIL = 5;   // reset requests per email+IP per hour

    /** Every reply waits at least this long (microseconds); see submit(). */
    public const int REPLY_FLOOR_US = 1_000_000;

    /** Every ask also spends at least this long after its commit (microseconds); see sendLink(). */
    public const int QUEUE_FLOOR_US = 100_000;

    /** Sends one source address may make per minute, for each count tooFast() is asked with. */
    public const int FLOORS_PER_IP_MINUTE = 10;

    private const int MAX_PER_IP = 20;     // reset requests per source IP per hour (spray guard)

    private const int MAX_PER_ACCOUNT = 6; // reset mails per account per hour, whoever asks from wherever

    public string $email = '';

    /** The background check's answer, sent through a hidden wire:model field (send-check partial): only counted. */
    public ?string $botCheck = '';

    /** The uniform "link sent" line shows; the view words it, so it follows a language switch. */
    public bool $sent = false;

    public function submit(): void
    {
        // The field is labelled "Account", not "Email": name it the same way in its error message.
        // A new request: the last "link sent" line no longer applies.
        $this->sent = false;
        $this->validateOrFocus(['email' => 'required|email'], ['email' => Str::lower(__('auth.email_label'))]);

        // Every way out below (capped, unknown address, not a member here, a repeated ask inside the
        // broker's throttle, a link made) answers after the same floor, so the reply time tells nobody
        // whether an address has an account or belongs to this website. The floor sits well above the
        // slowest way (one Argon2id hash of the token, its row, and the broker's own 200 ms box); the
        // queue push waits for the commit, behind a floor of its own (sendLink).
        if (self::tooFast('admin-forgot-ip-minute:')) {
            $this->addError('email', __('auth.too_many_attempts', ['seconds' => self::fastWait('admin-forgot-ip-minute:')]));

            return;
        }

        app(Timebox::class)->call(fn () => $this->answer(), self::REPLY_FLOOR_US);
    }

    /**
     * The floor holds a server worker for its whole length, so one address may not start more than a
     * few in a minute. The key is the address alone (never the account), so this quick refusal tells
     * nothing about who has an account.
     */
    public static function tooFast(string $prefix): bool
    {
        return ! LimiterTake::one(self::fastKey($prefix), self::FLOORS_PER_IP_MINUTE, 60);
    }

    /** Seconds until tooFast() lets this address on again; one at least, as the minute may end just after the refusal. */
    public static function fastWait(string $prefix): int
    {
        return max(1, RateLimiter::availableIn(self::fastKey($prefix)));
    }

    public static function fastKey(string $prefix): string
    {
        return $prefix.sha1(ClientAddress::current());
    }

    private function answer(): void
    {
        // Counted, never decides; inside the reply floor, so it does not show in the reply time.
        SignInBotCheck::observe($this->botCheck, SignInBotCheck::RESET);
        $this->botCheck = '';
        $this->dispatch('bs-check-spent');

        self::sendLink($this->email);
        $this->sentResponse();
    }

    /**
     * Sends a reset link to $email when this page would: under both hourly caps (shared by every page
     * that asks for one, per email+IP and per IP), to an account that may enter this website, with a
     * safe host for the link. Every other way out sends nothing and returns the same, so a caller's
     * reply says nothing about the address. The caller wraps it in the reply floor.
     *
     * The mail is queued once the request commits (at once with no open transaction): a link whose token
     * was rolled back would open nothing. That push falls after the caller's floor, so every ask, mail
     * or not, spends the same short floor there: it would otherwise tell an account by its extra time.
     */
    public static function sendLink(string $email): void
    {
        $queue = self::prepareLink($email);

        DB::afterCommit(static function () use ($queue): void {
            app(Timebox::class)->call(static function () use ($queue): void {
                $queue?->__invoke();
            }, self::QUEUE_FLOOR_US);
        });
    }

    /**
     * Writes the token and composes its mail when sendLink() should send one.
     *
     * @return (Closure(): void)|null queues the mail; null when nothing is to be sent
     */
    private static function prepareLink(string $email): ?Closure
    {
        $ip = ClientAddress::current();
        $key = 'admin-forgot:'.sha1(Str::lower($email).'|'.$ip);
        $ipKey = 'admin-forgot-ip:'.sha1($ip);

        // Over the cap → same generic reply (no enumeration, no throttle signal), just no send.
        $emailCapped = ! LimiterTake::one($key, self::MAX_PER_EMAIL, 3600);
        $endsBy = LimiterGiveBack::endsBy(3600);
        if ($emailCapped || ! LimiterTake::one($ipKey, self::MAX_PER_IP, 3600)) {
            if (! $emailCapped) {
                // refused for the network address: the ask is not held against this email too
                LimiterGiveBack::apply($key, 1, $endsBy);
            }
            Audit::record('auth.password.forgot_throttled', ['actor_label' => $email]);

            return null;
        }

        // An unknown address, or not a member here → the same reply, no token made (an existing link
        // of theirs stays valid).
        $user = Password::broker()->getUser(['email' => $email]);
        if (! $user instanceof User || ! self::mayResetHere($user)) {
            return null;
        }

        // The link is composed HERE, in the request — the queued notification runs in a worker
        // with no request host, which could pick neither the right plane (admin ↔ platform route
        // names) nor the website. On a website it points at the platform's own address for the site,
        // not the host asked on (see AdminPlane::accountRoute). Queuing also keeps the SMTP send out
        // of the reply time, under the floor above.
        // Asked before the broker writes a token: with no safe host for the link, the member's
        // earlier link stays valid and the refusal is recorded; the reply is the same as everyone's.
        if (! AdminPlane::hasAccountHost()) {
            Log::error('Account link refused: the website has no verified platform subdomain.', [
                'site_id' => app(CurrentSite::class)->id(),
                'host' => request()->getHost(),
            ]);
            Audit::record('auth.password.reset_send_failed', ['actor_label' => $email]);

            return null;
        }

        // The account's own hour, shared by every address and host: counted before the broker is asked
        // (one atomic increment, so two asks at once cannot both take the last mail) and given back on
        // every way out that sends nothing (past the cap, an ask the broker holds back inside its minute,
        // a send that throws, a request that is rolled back), so only mails sent count. Keyed on the account, however its address was
        // typed; past it, the same reply and no new token (the last link stays valid).
        $accountKey = 'admin-forgot-account:'.sha1('user|'.Cast::int($user->getKey()));
        $accountCount = RateLimiter::hit($accountKey, 3600);
        $accountEndsBy = LimiterGiveBack::endsBy(3600);
        if ($accountCount > self::MAX_PER_ACCOUNT) {
            LimiterGiveBack::apply($accountKey, 1, $accountEndsBy);
            Audit::record('auth.password.forgot_throttled', ['actor_label' => $email]);

            return null;
        }

        $queue = null;
        try {
            $status = Password::sendResetLink(['email' => $email], static function (User $user, string $token) use (&$queue, $accountKey, $accountEndsBy): void {
                $notification = (new ResetPasswordLinkNotification(AdminPlane::accountRoute('password.reset', [
                    'token' => $token,
                    'email' => $user->getEmailForPasswordReset(),
                ])))->validUntil(now()->addMinutes(app(ResetLinks::class)->minutes()))->forCurrentSite();
                $notification->actorId = $user->id;
                $notification->locale(app()->getLocale()); // the language of the screen that asked

                $queue = static function () use ($user, $notification, $accountKey, $accountEndsBy): void {
                    try {
                        $user->notify($notification);
                    } catch (Throwable $e) {
                        // the same reply as for every other address; the failure is in the log
                        report($e);
                        rescue(static fn () => LimiterGiveBack::apply($accountKey, 1, $accountEndsBy));
                    }
                };
                LimiterGiveBack::onRollBack($accountKey, $accountEndsBy);
            });
        } catch (Throwable $e) {
            LimiterGiveBack::apply($accountKey, 1, $accountEndsBy);

            throw $e;
        }
        if ($status !== PasswordBroker::RESET_LINK_SENT) {
            LimiterGiveBack::apply($accountKey, 1, $accountEndsBy);

            return null;
        }

        return $queue;
    }

    /** No website (the platform console) serves every account; a website only its members. */
    private static function mayResetHere(User $user): bool
    {
        return ! app(CurrentSite::class)->hasId() || app(EnsureTenantMember::class)->admits($user);
    }

    /** Uniform "sent" reply — identical whether the address exists or the request was capped. */
    private function sentResponse(): void
    {
        $this->sent = true;
        $this->reset('email');
    }

    public function render(): View
    {
        $view = view('admin::livewire.forgot-password');
        $view->title(__('auth.forgot_title'));

        return $view;
    }
}
