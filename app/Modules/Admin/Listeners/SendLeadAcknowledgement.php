<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Notifications\LeadAcknowledgementNotification;
use App\Modules\Admin\Support\Mail\MailQuotaGate;
use App\Modules\Admin\Support\Mail\MailTemplates;
use App\Modules\Admin\Support\TenantMailer;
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
 *    minutes, and three an hour and six a day from the whole platform; one website sends no more a
 *    day through the shared outbox than its daily mail limit;
 *  - it carries nothing the visitor wrote but a short name made of words and initials only; any
 *    other name (digits, symbols, a link or a domain) is replaced by a plain word («bạn»);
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

    private const int PLATFORM_PER_DAY = 6;

    public function handle(LeadReceived $event): void
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId()) {
            return;
        }

        try {
            // The «Mẫu thư» tab shows the switch only to a website with the contacts module: one without it never sends.
            [$off, $limit] = DB::transaction(fn (): array => [
                ! in_array('contacts', app(Entitlement::class)->entitledModuleKeys(), true) || app(MailTemplates::class)->isOff('contact'),
                // The daily cap below guards the platform's shared outbox only: a website's own server is its own.
                app(TenantMailer::class)->outbox() === 'own' ? null : app(MailQuotaGate::class)->limit(),
            ]);
        } catch (Throwable $e) {
            report($e);

            return;
        }
        if ($off) {
            return;
        }

        // Each count is taken in one step (hit returns the new count), so posts arriving together cannot
        // all pass. One mailbox, however it is spelled: once per website every 10 minutes, and from the
        // whole platform three an hour and six a day. One website: no more confirmations a day than its
        // daily mail limit, far below the ceiling where MailQuota starts holding its invitations and notices.
        $mailbox = hash('sha256', self::mailbox($event->email));
        $siteId = $current->id();
        if (RateLimiter::hit('lead-ack:'.$siteId.':'.$mailbox, self::EVERY_SECONDS) > 1
            || RateLimiter::hit('lead-ack:any:'.$mailbox, 3600) > self::PLATFORM_PER_HOUR
            || RateLimiter::hit('lead-ack:any-day:'.$mailbox, 86_400) > self::PLATFORM_PER_DAY
            || ($limit !== null && RateLimiter::hit('lead-ack:site-day:'.$siteId, 86_400) > $limit)) {
            return;
        }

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
     * The visitor's name as the mail greets them: one line of at most 60 characters, made of words
     * (letters of the Latin, Chinese, Japanese or Korean scripts, joined by an apostrophe or a hyphen)
     * and one-letter initials with a dot («Nguyễn T. Ly»). Anything else (digits, symbols, a dot that is
     * not an initial's, letters of other scripts that can imitate one) is replaced by a plain word, so
     * the mail cannot carry a link, a domain or someone else's message.
     */
    public static function name(?string $name, string $locale): string
    {
        $line = trim((string) preg_replace('/[\s\p{Z}\p{Cc}\p{Cf}]+/u', ' ', (string) $name));
        // A Latin letter that has a case (the caseless Latin ones such as «ꞏ» or «º» can imitate a dot),
        // or a Chinese, Japanese or Korean letter (Korean as whole syllables: the single jamo such as «ㆍ»
        // can imitate a dot; the lookahead keeps out the punctuation PCRE files under these scripts, «。»).
        $letter = '(?:(?=\p{Latin})[\p{Lu}\p{Ll}\p{Lt}]|(?=\p{L})[\p{Han}\p{Hiragana}\p{Katakana}\x{AC00}-\x{D7A3}])\p{M}*';
        $token = "(?:{$letter})+(?:['’-](?:{$letter})+)*|{$letter}\\.";
        $plain = $line !== ''
            && mb_strlen($line) <= self::NAME_MAX
            && preg_match("/^(?:{$token})(?: (?:{$token}))*$/u", $line) === 1;

        return $plain ? $line : (string) __('admin.mt_customer_fallback', [], $locale);
    }
}
