<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Notifications\LeadAcknowledgementNotification;
use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterGiveBack;
use App\Modules\Shared\Support\ScriptSigns;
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
 *  - one mailbox (lower case, `+tag` and Gmail dots ignored) gets at most one per website every 10
 *    minutes, and three an hour and six a day from the whole platform (a lead whose save rolls back
 *    gives its counts back, so the retry is confirmed);
 *  - the worker sends it only for a website with the contacts module and the template switched on,
 *    and through the shared outbox no more a day than the website's daily mail limit
 *    (LeadAcknowledgementNotification::shouldSend);
 *  - it carries nothing the visitor wrote but a short name made of words and initials only; any
 *    other name (digits, symbols, a link or a domain) is replaced by a plain word («bạn»);
 *  - MailQuota holds it to the next day once the shared outbox reaches the website's limit, and a
 *    held mail older than a day and a half is dropped (LeadAcknowledgementNotification).
 * A website that turned the template off on its «Mẫu thư» tab sends nothing.
 *
 * Runs in the visitor's request, inside the website's transaction, and reads nothing from the
 * database there (only cache counts): the website's settings are read by the worker. The mail is
 * queued after the commit, so the worker always finds the website as the request left it; a queue that cannot be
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

        // Only cache counts here, so a form post costs no extra query: the website's own checks (module,
        // switch, daily cap) run in the worker (LeadAcknowledgementNotification::shouldSend). Each count is
        // taken in one step (hit returns the new count), so posts arriving together cannot all pass. One
        // mailbox, however it is spelled: once per website every 10 minutes, and from the whole platform
        // three an hour and six a day.
        $mailbox = hash('sha256', self::mailbox($event->email));
        $siteId = $current->id();
        foreach ([
            ['lead-ack:'.$siteId.':'.$mailbox, self::EVERY_SECONDS, 1],
            ['lead-ack:any:'.$mailbox, 3600, self::PLATFORM_PER_HOUR],
            ['lead-ack:any-day:'.$mailbox, 86_400, self::PLATFORM_PER_DAY],
        ] as [$key, $seconds, $max]) {
            $sent = RateLimiter::hit($key, $seconds);
            LimiterGiveBack::onRollBack($key, LimiterGiveBack::endsBy($seconds));
            if ($sent > $max) {
                return;
            }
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
        $letter = '(?:(?=\p{sc:Latin})[\p{Lu}\p{Ll}\p{Lt}]|(?=\p{L})['.ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.'\x{AC00}-\x{D7A3}])\p{M}*';
        $token = "(?:{$letter})+(?:['’-](?:{$letter})+)*|{$letter}\\.";
        $plain = $line !== ''
            && mb_strlen($line) <= self::NAME_MAX
            && preg_match("/^(?:{$token})(?: (?:{$token}))*$/u", $line) === 1;

        return $plain ? $line : (string) __('admin.mt_customer_fallback', [], $locale);
    }
}
