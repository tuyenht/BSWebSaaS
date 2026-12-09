<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Admin\Support\Mail\MailQuotaGate;
use App\Modules\Admin\Support\Mail\MailTemplateMail;
use App\Modules\Admin\Support\Mail\MailTemplates;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * «Xác nhận đã nhận liên hệ» (mail template `contact`): tells a visitor who sent a form that the
 * website has it, in the language of the page they sent it from. Built from the website's (or the
 * platform's) wording of the template, else the board's original wording. It says nothing of what the
 * visitor wrote: only their name, already cut and made safe by SendLeadAcknowledgement, and the
 * website's own name, hotline and email.
 *
 * Queued like every website mail (QueuesTenantMail: the worker re-enters the website and its mailer;
 * MailQuota may hold it to the next day when the shared outbox's limit is reached; a copy held past
 * MAX_AGE_SECONDS is dropped, so a flood never turns into days of late mail).
 */
final class LeadAcknowledgementNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /** A confirmation held back this long (MailQuota re-queues it each day) says nothing useful any more: dropped. */
    public const int MAX_AGE_SECONDS = 36 * 3600;

    /** When the visitor sent the form (unix time), carried by every held copy. */
    public readonly int $sentAt;

    public function __construct(private readonly string $customerName)
    {
        $this->sentAt = now()->getTimestamp();
    }

    /**
     * Checked by the worker inside the website (WithinSite), so the form post pays no query for it: sent
     * only while the website has the contacts module (the «Mẫu thư» tab shows the switch only then) and
     * the template switched on, and through the shared outbox no more a day than the website's daily
     * mail limit, far below the ceiling where MailQuota starts holding its invitations and notices. A
     * check that cannot be read sends nothing.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (now()->getTimestamp() - $this->sentAt > self::MAX_AGE_SECONDS) {
            return false;
        }

        try {
            [$off, $limit] = DB::transaction(fn (): array => [
                ! in_array('contacts', app(Entitlement::class)->entitledModuleKeys(), true) || app(MailTemplates::class)->isOff('contact'),
                // The daily cap guards the platform's shared outbox only: a website's own server is its own.
                app(TenantMailer::class)->outbox() === 'own' ? null : app(MailQuotaGate::class)->limit(),
            ]);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
        if ($off) {
            return false;
        }
        // One place in the day per mail, by its id: a retry or a held copy (same id) does not take another.
        if ($limit === null || ! Cache::add('lead-ack:counted:'.$this->id, true, self::MAX_AGE_SECONDS)) {
            return true;
        }

        return RateLimiter::hit('lead-ack:site-day:'.app(CurrentSite::class)->id(), 86_400) <= $limit;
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
        $this->recordMailFailure($e);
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
        $this->applyTenantMailer();

        return app(MailTemplateMail::class)->message('contact', ['{customer_name}' => $this->customerName], orDefault: true)
            ?? throw new RuntimeException('The confirmation mail could not be built from its template.');
    }
}
