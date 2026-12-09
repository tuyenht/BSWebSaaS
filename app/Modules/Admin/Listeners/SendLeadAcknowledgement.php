<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Notifications\LeadAcknowledgementNotification;
use App\Modules\Admin\Support\Mail\MailTemplates;
use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Queues «Xác nhận đã nhận liên hệ» (template `contact`) to a visitor whose form reached the website.
 *
 * A website's form can be made to mail any address, so the mail is kept useless to a spammer:
 *  - SubmitForm fires the event only for a lead that passed the honeypot and Turnstile;
 *  - at most one mail per address per website every 10 minutes;
 *  - it carries nothing the visitor wrote but a short name, and a name that reads like an address
 *    (a link, a domain, an email) is replaced by a plain word («bạn»);
 *  - MailQuota holds it to the next day once the shared outbox reaches the website's limit.
 * A website that turned the template off on its «Mẫu thư» tab sends nothing.
 *
 * Runs in the visitor's request, inside the website's transaction: the switch is read there, in a
 * savepoint so a failed read never spoils the lead's transaction. The mail is queued after the
 * commit, so the worker always finds the website as the request left it; a queue that cannot be
 * reached costs the visitor nothing and is logged as a failed mail.
 */
final class SendLeadAcknowledgement
{
    private const int NAME_MAX = 60;

    private const int EVERY_SECONDS = 600;

    public function handle(LeadReceived $event): void
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId()) {
            return;
        }

        try {
            $off = DB::transaction(fn (): bool => app(MailTemplates::class)->isOff('contact'));
        } catch (Throwable $e) {
            report($e);

            return;
        }
        if ($off) {
            return;
        }

        $key = 'lead-ack:'.$current->id().':'.hash('sha256', mb_strtolower(trim($event->email)));
        if (RateLimiter::tooManyAttempts($key, 1)) {
            return;
        }
        RateLimiter::hit($key, self::EVERY_SECONDS);

        $notice = (new LeadAcknowledgementNotification(self::name($event->submission->name, $event->locale)))->forCurrentSite();
        $notice->locale($event->locale);
        $email = $event->email;

        DB::afterCommit(function () use ($notice, $email): void {
            try {
                Notification::route('mail', $email)->notify($notice);
            } catch (Throwable $e) {
                report($e);
                // A sync queue already called failed() before it threw: log the failure once.
                if (config('queue.connections.'.Cast::string(config('queue.default')).'.driver') !== 'sync') {
                    $notice->failed($e);
                }
            }
        });
    }

    /** The visitor's name as the mail greets them: one line, short, and never something that reads as an address. */
    public static function name(?string $name, string $locale): string
    {
        $line = trim((string) preg_replace('/[\s\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', (string) $name));
        $line = mb_substr($line, 0, self::NAME_MAX);
        $looksLikeAddress = preg_match('~(://|www\.|@|[\p{L}\p{N}-]\.[\p{L}]{2,})~iu', $line) === 1;

        return ($line === '' || $looksLikeAddress) ? (string) __('admin.mt_customer_fallback', [], $locale) : $line;
    }
}
