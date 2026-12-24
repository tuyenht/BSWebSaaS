<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Support\PauseReason;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\MailSafeText;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * To the customer's owner when their free-trial website was paused because nobody opened its admin: what
 * happened, that nothing is lost, how it opens again and where to get help. Its link is the website's own
 * admin sign-in page (no sign-in token in it).
 *
 * One mail per pause: it is not sent when, by the time the job runs, the website is open again or its
 * newest pause is another one than an idle pause, and a job run again after the mail left sends nothing.
 * «Signing in opens it» is said only when that is so now for this person; otherwise the mail says what
 * holds it, or that signing in shows how.
 *
 * Leaves through the platform's outbox only, waits for the next day once its share of the platform's
 * daily ceiling is used (MailKinds::PLATFORM_CAPPED), is tried again like the account mails, and is encrypted on
 * the queue (it names the person and the website). The names are the customer's own: the subject and the
 * sentences leave out one that could carry a link or markup.
 */
final class PausedSiteNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /** An owner whose account is gone by the time the job runs gets nothing, and no fault. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        int $siteId,
        private readonly string $name,
        private readonly string $siteName,
        private readonly int $days,
        private readonly string $pause,
    ) {
        $this->tenantSiteId = $siteId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Read when the job runs, inside the website's context. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return ! Cache::has($this->sentKey())
            && DB::table('sites')->where('id', $this->siteId())->whereNull('deleted_at')->value('status') === 'paused'
            && app(PauseReason::class)->newestIsIdle($this->siteId());
    }

    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        try {
            Cache::put($this->sentKey(), true, now()->addDays(7));
        } catch (Throwable $e) {
            report($e); // the mail has left: failing the job here would send it again
        }
    }

    public function failed(Throwable $e): void
    {
        $this->recordMailFailure($e);
    }

    protected function platformOutboxOnly(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyPlatformMailer();

        // the platform's own address first: a customer's domain may have lapsed by the time the mail is read
        $addresses = app(SiteResolver::class);
        $host = $addresses->platformSubdomainFor($this->siteId()) ?? $addresses->primaryHostFor($this->siteId());
        if ($host === null) {
            throw new RuntimeException('The paused website has no verified address to sign in at.');
        }
        $name = MailSafeText::of($this->name);
        $site = MailSafeText::of($this->siteName, 120);
        [$opens, $how] = $this->reopening($notifiable);

        $mail = (new MailMessage)
            ->subject($site === null ? __('notifications.paused_mail.subject_plain') : __('notifications.paused_mail.subject', ['site' => $site]))
            ->greeting($name === null ? __('signup.code_mail.greeting_plain') : __('signup.code_mail.greeting', ['name' => $name]))
            ->line($site === null
                ? __('notifications.paused_mail.because_plain', ['days' => $this->days])
                : __('notifications.paused_mail.because', ['days' => $this->days, 'site' => $site]))
            ->line(__('notifications.paused_mail.kept').' '.$how)
            ->action(
                __($opens ? 'notifications.paused_mail.action' : 'notifications.paused_mail.action_plain'),
                'https://'.$host.'/'.trim(Cast::string(config('admin.prefix', 'admin')), '/').'/login',
            );

        // the address chosen for support, never SupportChannels' fallback to the sender: here that is the outbox's own address
        $mailbox = app(PlatformBrand::class)->chosenSupportEmail();
        $contacts = implode(' · ', array_filter([
            SupportChannels::all()['phone'],
            filter_var($mailbox, FILTER_VALIDATE_EMAIL) !== false ? $mailbox : '',
        ]));

        return $mail->line(__('notifications.paused_mail.ignore')
            .($contacts === '' ? '' : ' '.__('notifications.paused_mail.help', ['contacts' => $contacts])));
    }

    /**
     * Whether signing in would open the website for this person, judged now and leaving nothing behind,
     * and the sentence that says so or says what holds it.
     *
     * @return array{bool, string}
     */
    private function reopening(object $notifiable): array
    {
        $neutral = [false, Cast::string(__('notifications.paused_mail.neutral'))];
        try {
            // a savepoint: a failed read must not abort the job's transaction
            return DB::transaction(function () use ($notifiable, $neutral): array {
                $resume = app(ResumeIdleSite::class);
                $refusal = $resume->refusal($this->siteId());
                if ($refusal === null) {
                    $promised = (! $notifiable instanceof User || ResumePausedSite::mayReopen($notifiable, $this->siteId()))
                        && $resume->opensWithTheOthers($this->siteId());

                    return ! $promised
                        ? $neutral
                        : [true, Cast::string(__('notifications.paused_mail.opens'))];
                }
                $why = match ($refusal) {
                    ResumeOutcome::OverLimit => $this->overLimit(),
                    ResumeOutcome::TrialUsed => Cast::string(__('errors.paused.used_owner')),
                    default => null,
                };

                return $why === null ? $neutral : [false, $why.' '.Cast::string(__('notifications.paused_mail.see_how'))];
            });
        } catch (Throwable $e) {
            report($e);

            return $neutral;
        }
    }

    /** As the paused page says it: with the number of trial websites the customer's plan allows. */
    private function overLimit(): string
    {
        $max = app(SiteLimit::class)->max(Cast::int(Site::query()->whereKey($this->siteId())->value('tenant_id')));

        return Cast::string($max < 1 ? __('errors.paused.admin') : __('errors.paused.other_owner', ['max' => $max]));
    }

    private function siteId(): int
    {
        return Cast::int($this->tenantSiteId);
    }

    private function sentKey(): string
    {
        return 'paused-site-mail:'.$this->siteId().':'.$this->pause;
    }
}
