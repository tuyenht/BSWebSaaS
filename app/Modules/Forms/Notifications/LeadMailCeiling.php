<?php

declare(strict_types=1);

namespace App\Modules\Forms\Notifications;

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\TrialLeadMails;
use App\Modules\Notifications\Support\Notify;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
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
 */
final class LeadMailCeiling
{
    /**
     * Takes one email slot of the form's website for this hour; false once the hour's slots are used.
     * A counter store that fails never lets the email through unchecked: the fault is reported and
     * the email held back, while the lead itself is kept (it is already saved in this request).
     */
    public static function take(Form $form): bool
    {
        $max = Cast::int(config('forms.lead_ceilings.owner_mails_per_site_per_hour'));

        try {
            return RateLimiter::hit('lead-owner-mail:'.Cast::int($form->site_id), 3600) <= $max;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * A lead of the form's website was kept without its own email: the first one this hour sends the
     * owner the digest (or, for a form that mails nobody, one bell notice of that lead to everyone
     * who may read leads), any later one of the same channel nothing. The mark is an atomic add in the limiter's store; a
     * store that fails sends nothing (it could not promise the notice is not repeated). A website whose
     * month's lead emails are used up (TrialLeadMails, the trial) gets no digest either: its owner's mail
     * stops; the bell is not mail and still rings.
     */
    public static function heldBack(Form $form, FormSubmission $lead): void
    {
        $recipients = Cast::strings($form->notify_emails);
        // One mark per website and channel: a flood on a form that mails nobody must not use up the
        // hour's digest of the forms that do mail.
        $channel = $recipients === [] ? 'bell' : 'mail';
        $store = config('cache.limiter');
        try {
            $first = Cache::store(is_string($store) && $store !== '' ? $store : null)
                ->add('lead-owner-digest:'.Cast::int($form->site_id).':'.$channel, 1, 3600);
        } catch (Throwable $e) {
            report($e);

            return;
        }
        if (! $first) {
            return;
        }

        if ($recipients === []) {
            Notify::holdersOf('forms.view', 'lead.new', [
                'submission' => $lead->ulid,
                'name' => $lead->name ?: ($lead->phone ?: ($lead->email ?: '—')),
            ]);

            return;
        }

        // Asked only for the hour's first held lead: a flood on a paid plan costs one query an hour, not one a lead.
        // A refusal keeps the mark for 5 minutes only, so a website that upgrades or enters a new month inside
        // the hour gets its digest again soon.
        if (! app(TrialLeadMails::class)->allows($lead)) {
            try {
                Cache::store(is_string($store) && $store !== '' ? $store : null)
                    ->put('lead-owner-digest:'.Cast::int($form->site_id).':'.$channel, 1, 300);
            } catch (Throwable $e) {
                report($e);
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
}
