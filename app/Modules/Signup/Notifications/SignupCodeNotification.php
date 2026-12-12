<?php

declare(strict_types=1);

namespace App\Modules\Signup\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * The six-digit code that proves a new customer owns the email they signed up with (sign-up board,
 * mail 2f). Sent to an address that has no account yet (an on-demand notifiable), only through the
 * platform's own outbox: there is no website yet, and a code never leaves through a website's mail
 * server. Queued so the sign-up page never waits on SMTP, with a few quick retries that finish well
 * inside the code's 10 minutes; a final failure is audited.
 *
 * The name comes from the sign-up form, typed by whoever started it, and is mailed to an address
 * that may not be theirs: anything in it that could become a link or markup puts the plain greeting
 * in its place.
 */
final class SignupCodeNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    public function __construct(
        private readonly string $name,
        private readonly string $code,
        private readonly int $minutes,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 20];
    }

    public function failed(Throwable $e): void
    {
        // class only, never the message (it may carry SMTP detail); no address (no account exists)
        Audit::record('signup.code.send_failed', ['meta' => ['error' => $e::class]]);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    protected function platformOutboxOnly(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyPlatformMailer();

        $brand = Cast::string(config('admin.brand.name'));
        $name = $this->safeName();

        return (new MailMessage)
            ->subject(__('signup.code_mail.subject', ['brand' => $brand, 'code' => $this->code]))
            ->greeting($name === null ? __('signup.code_mail.greeting_plain') : __('signup.code_mail.greeting', ['name' => $name]))
            ->line(__('signup.code_mail.intro'))
            ->line('# '.$this->code)
            ->line(__('signup.code_mail.expiry', ['minutes' => $this->minutes, 'brand' => $brand]))
            ->line(__('signup.code_mail.not_you'));
    }

    /**
     * The name for the greeting, or null when it could carry a link or markup into the mail: Markdown
     * or HTML characters, a web address, or anything shaped like a domain (mail apps turn
     * "example.com" into a link by themselves).
     */
    public function safeName(): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $this->name));
        if ($name === '' || mb_strlen($name) > 80) {
            return null;
        }

        if (preg_match('/[\[\]()<>*_`#|!~\\\\{}=@:\/]/u', $name) === 1 || preg_match('/\w\.\w/u', $name) === 1) {
            return null;
        }

        return $name;
    }
}
