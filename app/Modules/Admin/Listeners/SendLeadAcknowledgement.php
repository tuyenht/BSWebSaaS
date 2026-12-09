<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Notifications\LeadAcknowledgementNotification;
use App\Modules\Admin\Support\Mail\MailTemplates;
use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Queues «Xác nhận đã nhận liên hệ» (template `contact`) to a visitor whose form reached the website.
 *
 * A website's form can be made to mail any address, so the mail is kept useless to a spammer:
 *  - SubmitForm fires the event only for a lead that passed the honeypot and Turnstile;
 *  - one mailbox (lower case, `+tag` and Gmail dots ignored) gets at most one per website every 10
 *    minutes and three an hour from the whole platform;
 *  - it carries nothing the visitor wrote but a short name made of letters only; any other name
 *    (digits, symbols, a link or a domain) is replaced by a plain word («bạn»);
 *  - MailQuota holds it to the next day once the shared outbox reaches the website's limit, and a
 *    held mail older than a day and a half is dropped (LeadAcknowledgementNotification).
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

    private const int PLATFORM_PER_HOUR = 3;

    /** Top-level domains a greeting never carries (a name that ends like a link reads as one). */
    private const string TLD = 'com|net|org|info|biz|vn|io|co|me|ru|cn|xyz|top|online|site|shop|link|click|app|dev|ly|to|cc|tk';

    public function handle(LeadReceived $event): void
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId()) {
            return;
        }

        try {
            // The «Mẫu thư» tab shows the switch only to a website with the contacts module: one without it never sends.
            $off = DB::transaction(fn (): bool => ! in_array('contacts', app(Entitlement::class)->entitledModuleKeys(), true) || app(MailTemplates::class)->isOff('contact'));
        } catch (Throwable $e) {
            report($e);

            return;
        }
        if ($off) {
            return;
        }

        // One mailbox, however it is spelled: per website once every 10 minutes, and a few an hour on the whole platform.
        $mailbox = hash('sha256', self::mailbox($event->email));
        $site = 'lead-ack:'.$current->id().':'.$mailbox;
        $platform = 'lead-ack:any:'.$mailbox;
        if (RateLimiter::tooManyAttempts($site, 1) || RateLimiter::tooManyAttempts($platform, self::PLATFORM_PER_HOUR)) {
            return;
        }
        RateLimiter::hit($site, self::EVERY_SECONDS);
        RateLimiter::hit($platform, 3600);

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

    /**
     * The mailbox an address reaches: lower case, without a `+tag`, and for Gmail without the dots it
     * ignores, so `Victim+1@…` and `v.ictim@gmail.com` count as the same person.
     */
    public static function mailbox(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = mb_strrpos($email, '@');
        if ($at === false) {
            return $email;
        }
        $local = mb_substr($email, 0, $at);
        $domain = mb_substr($email, $at + 1);
        $plus = mb_strpos($local, '+');
        if ($plus !== false) {
            $local = mb_substr($local, 0, $plus);
        }
        if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return $local.'@'.$domain;
    }

    /**
     * The visitor's name as the mail greets them: one line of at most 60 letters, made of letters,
     * spaces, dots, apostrophes and hyphens only. Anything else (digits, symbols, a link or a domain,
     * however spaced) is replaced by a plain word, so the mail cannot carry someone else's message.
     */
    public static function name(?string $name, string $locale): string
    {
        $line = trim((string) preg_replace('/[\s\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', (string) $name));
        $plain = $line !== ''
            && mb_strlen($line) <= self::NAME_MAX
            && preg_match("/^[\p{L}\p{M}][\p{L}\p{M} .'’-]*$/u", $line) === 1
            && preg_match('/(^|[^\p{L}])www\b|[\p{L}\p{N}-]\.[\p{L}]{2,}|[\p{L}]\s*\.\s*('.self::TLD.')\b/iu', $line) !== 1;

        return $plain ? $line : (string) __('admin.mt_customer_fallback', [], $locale);
    }
}
