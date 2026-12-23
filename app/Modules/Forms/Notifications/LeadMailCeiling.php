<?php

declare(strict_types=1);

namespace App\Modules\Forms\Notifications;

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\NotifyRecipients;
use App\Modules\Forms\Support\TrialLeadMails;
use App\Modules\Notifications\Support\Notify;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterGiveBack;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * How many «new lead» emails one website's owner gets in an hour
 * (`forms.lead_ceilings.owner_mails_per_site_per_hour`). A flood of leads (a bot on a domain with no
 * bot check, rotating its addresses) would otherwise fill the owner's inbox and spend the
 * platform's mail quota. Past this ceiling the lead is still kept, listed in «Khách liên hệ» and
 * shown in the bell; only its email is held back. Counted per website (`site_id` of the form's
 * row), so one website's flood never mutes another's.
 *
 * The first lead held back in an hour (past this ceiling, or past the submission ceiling) sends the
 * owner one digest instead (LeadsHeldNotification); the next ones that hour send nothing. A form
 * that mails nobody rings the bell instead, once for the hour, for everyone who may read leads.
 *
 * The slot and the hour's mark live in the cache, so both are given back when the lead's save rolls
 * back: the mail and the bell notice they stand for are gone with it, and the next lead sends them.
 */
final class LeadMailCeiling
{
    /** The mail mark of a digest that was not sent because it would reach nobody. */
    private const string NOBODY = 'nobody';

    /**
     * Takes one email slot of the form's website for this hour; false once the hour's slots are used.
     * A counter store that fails never lets the email through unchecked: the fault is reported and
     * the email held back, while the lead itself is kept (it is already saved in this request).
     */
    public static function take(Form $form): bool
    {
        $max = Cast::int(config('forms.lead_ceilings.owner_mails_per_site_per_hour'));

        try {
            $key = 'lead-owner-mail:'.Cast::int($form->site_id);
            $taken = RateLimiter::hit($key, 3600);
            LimiterGiveBack::onRollBack($key, LimiterGiveBack::endsBy(3600));

            return $taken <= $max;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * A lead of the form's website was kept without its own email: the first one this hour sends the
     * owner the digest (or, for a form that mails nobody, one bell notice of that lead to everyone
     * who may read leads), any later one of the same channel nothing. The mark is an atomic add in the
     * limiter's store; a store that fails sends nothing (it could not promise the notice is not repeated).
     * On the trial the digest may reach nobody: the month's lead emails are used up (TrialLeadMails), or no
     * address is a verified member's (NotifyRecipients). Then none is sent, and the bell, which is not mail,
     * rings once an hour for a held lead (one past the submission ceiling): it is cleared with the spam
     * after a month, so someone has to hear of it.
     */
    public static function heldBack(Form $form, FormSubmission $lead): void
    {
        $recipients = Cast::strings($form->notify_emails);
        if ($recipients === []) {
            self::ringOnce($form, $lead);

            return;
        }
        if (! self::firstThisHour($form, 'mail')) {
            if ($lead->isHeld() && self::reachesNobody($form)) {
                self::ringOnce($form, $lead);
            }

            return;
        }

        // Asked only for the hour's first held lead: a flood on a paid plan costs two queries an hour, not two a lead.
        // When the digest would reach nobody the mark says so and is kept for 5 minutes only, so a website that
        // upgrades, enters a new month or verifies an address inside the hour gets its digest again soon.
        if (! app(TrialLeadMails::class)->allows($lead) || app(NotifyRecipients::class)->allowed($recipients) === []) {
            try {
                self::marks()->put(self::mark($form, 'mail'), self::NOBODY, 300);
            } catch (Throwable $e) {
                report($e);
            }
            if ($lead->isHeld()) {
                self::ringOnce($form, $lead);
            }

            return;
        }

        // the mail says where this lead is, and its button opens that group: «Thư rác» for a held one, else the list
        $notice = (new LeadsHeldNotification(route('admin.forms.index', $lead->isHeld() ? ['status' => 'spam'] : []), $lead->isHeld()))->forCurrentSite($recipients);
        $notice->locale(app(SiteLocale::class)->default());

        DB::afterCommit(function () use ($notice, $recipients): void {
            try {
                Notification::route('mail', $recipients)->notify($notice);
            } catch (Throwable $e) {
                report($e); // best-effort: the leads themselves are kept
            }
        });
    }

    /** One bell notice of the hour's first held-back lead, to everyone who may read leads. */
    private static function ringOnce(Form $form, FormSubmission $lead): void
    {
        if (! self::firstThisHour($form, 'bell')) {
            return;
        }
        Notify::holdersOf('forms.view', 'lead.new', [
            'submission' => $lead->ulid,
            'name' => $lead->name ?: ($lead->phone ?: ($lead->email ?: '—')),
        ]);
    }

    /**
     * True once an hour per website and channel, so a flood on a form that mails nobody never uses up the
     * digest of the forms that do mail; false when the store fails (nothing is sent then).
     */
    private static function firstThisHour(Form $form, string $channel): bool
    {
        try {
            $mark = self::mark($form, $channel);
            $first = self::marks()->add($mark, 1, 3600);
            if ($first) {
                DB::afterRollBack(static function () use ($mark): void {
                    try {
                        self::marks()->forget($mark);
                    } catch (Throwable $e) {
                        report($e);
                    }
                });
            }

            return $first;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Whether the digest the mark stands for was refused because it would reach nobody; false when the store fails. */
    private static function reachesNobody(Form $form): bool
    {
        try {
            return self::marks()->get(self::mark($form, 'mail')) === self::NOBODY;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private static function mark(Form $form, string $channel): string
    {
        return 'lead-owner-digest:'.Cast::int($form->site_id).':'.$channel;
    }

    private static function marks(): Repository
    {
        $store = config('cache.limiter');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }
}
