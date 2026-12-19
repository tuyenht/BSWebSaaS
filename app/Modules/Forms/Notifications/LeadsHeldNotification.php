<?php

declare(strict_types=1);

namespace App\Modules\Forms\Notifications;

use App\Modules\Forms\Support\LeadRetention;
use App\Modules\Forms\Support\NotifyRecipients;
use App\Modules\Shared\Contracts\MailFailureRecorder;
use App\Modules\Shared\Contracts\TenantMailConfigurator;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Jobs\WithinSite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * The one email a website's owner gets in an hour once its lead ceilings are reached (LeadMailCeiling):
 * more contacts are coming in than usual, every one is kept in «Khách liên hệ» (those past the
 * submission ceiling in its «Thư rác» group, marked «Bị giữ lại», until released or purged), and no email is sent per contact until the hour is over.
 * It carries nothing a visitor typed. Queued and sent like the lead notice: the worker re-enters the
 * website (WithinSite) and applies the website's mailer; a mail that failed for good shows in
 * «Thư gần đây». Its addresses are checked again when it is sent, as the lead notice's are.
 */
final class LeadsHeldNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public ?int $siteId = null;

    /** @var list<string> */
    public array $recipients = [];

    /**
     * Whether the lead that sends the digest is held in «Thư rác» (past the submission ceiling). False when only
     * its email was held back (past the mail ceiling): the lead is listed as «Mới» and the mail says so. A plain
     * property with a default, so a digest queued by the code before it still unserializes.
     */
    public bool $held = false;

    public function __construct(private readonly string $leadsUrl, bool $held = false)
    {
        $this->held = $held;
    }

    /**
     * @param  list<string>  $recipients
     */
    public function forCurrentSite(array $recipients): static
    {
        $current = app(CurrentSite::class);
        $this->siteId = $current->hasId() ? $current->id() : null;
        $this->recipients = $recipients;

        return $this;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(?object $notifiable = null, ?string $channel = null): array
    {
        return $this->siteId === null ? [] : [new WithinSite($this->siteId)];
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20];
    }

    public function failed(Throwable $e): void
    {
        if ($this->siteId === null) {
            return;
        }

        // only the addresses the mail was going to (on the trial, the website's verified members: narrow());
        // none left, no mail was going out and nothing is recorded
        $record = function () use ($e): void {
            $to = app(NotifyRecipients::class)->allowed($this->recipients);
            if ($to === [] && $this->recipients !== []) {
                return;
            }
            app(MailFailureRecorder::class)->mailFailed(self::class, $e, $to);
        };

        try {
            $current = app(CurrentSite::class);
            if ($current->hasId() && $current->id() === $this->siteId) {
                $record();
            } elseif (! $current->hasId()) {
                app(Tenancy::class)->enter($this->siteId, $record);
            }
        } catch (Throwable $failure) {
            report($failure);
        }
    }

    /**
     * Sent only to the addresses the website may mail now (NotifyRecipients::narrow: on the free trial,
     * verified emails of its members), the plan read here, at send time, inside the website the notice was
     * built for (NotifyRecipients::within): no website, or another one, sends nothing.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $recipients = app(NotifyRecipients::class);

        return $recipients->within($this->siteId, fn (): bool => $recipients->narrow($notifiable));
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        app(TenantMailConfigurator::class)->apply();

        return (new MailMessage)
            ->subject(__('forms.held_email_subject'))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line(__('forms.held_email_intro'))
            ->line(__($this->held ? 'forms.held_email_kept' : 'forms.held_email_listed', ['days' => LeadRetention::SPAM_DAYS]))
            ->action(__('forms.lead_email_open_list'), $this->leadsUrl);
    }
}
