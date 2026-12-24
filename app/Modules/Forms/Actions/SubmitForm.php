<?php

namespace App\Modules\Forms\Actions;

use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Forms\Notifications\LeadMailCeiling;
use App\Modules\Forms\Notifications\NewLeadNotification;
use App\Modules\Forms\Support\CvKeepingPeriod;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Forms\Support\LeadCounts;
use App\Modules\Forms\Support\LeadSpamReview;
use App\Modules\Forms\Support\TrialLeadMails;
use App\Modules\Notifications\Support\Notify;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterGiveBack;
use App\Modules\Shared\Support\TurnstileHosts;
use App\Modules\Shared\Support\TurnstileVerifier;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Lead-capture pipeline (design.md §16/§23/§27). Anti-spam runs BEFORE the lead is trusted:
 * a filled honeypot OR a failed Turnstile check marks the submission as spam — it is still
 * stored (status='spam', is_spam=true) so the operator can review false positives, but the
 * notify_emails recipients are NOT emailed. Turnstile is asked only on a host the platform's
 * widget serves (TurnstileHosts), with the token bound to that host; a customer's own domain asks
 * for none. A clean lead is stored 'new', its typed columns (name/email/phone) are graduated for
 * the inbox, and recipients are notified best-effort (a mail failure must never lose the captured
 * lead), up to the website's hourly mail ceiling (LeadMailCeiling: past it the lead is kept and
 * listed, only the email is held back). The website's hourly submission ceiling
 * (`forms.lead_ceilings.submissions_per_site_per_hour`, per site_id) counts only a lead that passed
 * the honeypot and the bot check, weighed by $ceilingWeight plus each file kept with it (at most the
 * field's «Số tệp tối đa» per field, whatever the sender sends; a refused file is given back), so
 * posts a bot cannot get past the check never use it up; a save that rolls back gives its weight back. On a customer's own domain no bot check is
 * asked yet, so there it counts every lead that passed the honeypot (and, before this, the
 * controller's cross-site check). A lead past the ceiling is never refused: it is held («Bị giữ lại»),
 * stored in «Thư rác» (status 'spam', is_spam) with is_held, which tells it from what the filter judged.
 * It keeps no file and wakes nobody (no owner email, no bell, no visitor confirmation, no webhook);
 * the owner gets one digest mail for the hour, or, on a form that mails nobody, one bell notice for the
 * hour (LeadMailCeiling::heldBack). A member releases it into the inbox («Đưa vào hộp thư»), else it is
 * purged with the spam (LeadRetention::SPAM_DAYS).
 * On a plan that limits the leads a month that email the owner (the free trial's
 * `trial.form_submissions_monthly`, TrialLeadMails), a lead past it is kept, listed and rung in the
 * bell as any other, and the visitor sees the usual thank-you; only its email is not sent (and takes
 * none of the hour's mails). Who the email may go to is checked again when it is sent
 * (NotifyRecipients::narrow, in the notice).
 * site_id is stamped by BelongsToSite from the current
 * tenant context (RLS).
 *
 * Files sent with a clean lead («Tệp đính kèm») are kept once the lead row exists, field by field:
 * up to the field's «Số tệp tối đa» each goes through StoreLeadFile (kept, or refused with a row),
 * the rest are recorded as refused unread. Each file runs in its own savepoint, so one that cannot
 * be written (the disk is down) is reported and left out while the lead and the other files stay:
 * a file never costs the visitor their lead. A CV is kept for the smaller of the period its sender was shown
 * and the field's own (CvKeepingPeriod::agreed), the shortest when the form has several; sent from a page that showed none, it is recorded as
 * refused, and so is a file from a page that showed one for a field that takes no CV any more; the row of a refused CV ends too (StoreLeadFile). A spam or held lead keeps no file at all. The lead comes back
 * with the rows written as its `files` relation, and the email says how many came.
 */
final readonly class SubmitForm
{
    private const int CEILING_SECONDS = 3600;

    public function __construct(private TurnstileVerifier $turnstile, private StoreLeadFile $storeFile) {}

    /**
     * @param  array<string, mixed>  $data  validated field values (no honeypot / token, no files)
     * @param  array{ip?: string|null, user_agent?: string|null, source_url?: string|null}  $meta
     * @param  array<string, list<UploadedFile>>  $files  the files sent, by file field key
     * @param  string|null  $host  the host the form was posted to; null (no request) checks the token unbound
     * @param  int  $ceilingWeight  what the lead itself weighs on the website's hourly submission ceiling (1 from a
     *                              request; each file kept with it adds one); 0 counts nothing (no request: an import, a test)
     * @param  array<array-key, mixed>  $cvMonths  the months the page showed for each CV field, by its key, as posted
     */
    public function handle(
        Form $form,
        array $data,
        ?string $honeypot = null,
        ?string $turnstileToken = null,
        array $meta = [],
        array $files = [],
        ?string $host = null,
        int $ceilingWeight = 0,
        array $cvMonths = [],
    ): FormSubmission {
        $ip = $meta['ip'] ?? null;
        $shownMonths = $cvMonths;
        $cvMonths = $this->agreedCvMonths($form, $cvMonths);
        $data = $this->recordConsent($form, $data, $cvMonths);
        $isSpam = $this->isSpam($honeypot, $turnstileToken, $ip, $host);
        // Each file counts up to its field's number (the most that can be kept): what the sender sends
        // past it weighs nothing; the files then not kept are given back below.
        $fileWeight = $ceilingWeight > 0 ? $this->keepableFiles($form, $files) : 0;
        $counted = $isSpam ? 0 : $ceilingWeight + $fileWeight;
        $overCeiling = $this->overCeiling($form, $counted);
        $hourEndsBy = LimiterGiveBack::endsBy(self::CEILING_SECONDS);
        if ($counted > 0) {
            // whatever is still counted for this lead goes back if its save rolls back, so failed tries never use the hour up
            LimiterGiveBack::onRollBack($this->ceilingKey($form), $hourEndsBy, static function () use (&$counted): int {
                return $counted;
            });
        }

        // Cap to the column limits at the storage boundary. name/email/phone are validated upstream,
        // but source_url (the Referer) is unbounded — without this an over-long URL trips Postgres'
        // varchar(255) (it rejects, not truncates) and 500s the submission, losing the lead.
        $submission = $form->submissions()->create([
            'data' => $data,
            'name' => $this->cap($data['name'] ?? null, 255),
            // Reply-To uses this column: only an address that is one (a site may key a plain text field "email").
            'email' => filter_var($data['email'] ?? null, FILTER_VALIDATE_EMAIL) !== false ? $this->cap($data['email'], 255) : null,
            'phone' => $this->cap($data['phone'] ?? null, 32),
            'source_url' => $this->cap($meta['source_url'] ?? null, 255),
            'ip_address' => $ip,
            'user_agent' => $meta['user_agent'] ?? null,
            'status' => $isSpam || $overCeiling ? 'spam' : 'new',
            'is_spam' => $isSpam || $overCeiling,
            'is_held' => $overCeiling,
        ]);
        // «Khách liên hệ · 7 ngày» on Tổng quan: a lead that is not in spam counts on its day. Recorded now,
        // written when the request's transaction commits (SiteCounterBatch), after the files and notices
        app(LeadCounts::class)->received($submission);
        // «Thư rác chưa xem lại» on Khách liên hệ: a lead filed as spam or held raises the website's
        // number, in this same transaction (written at its commit, like the day count above)
        app(LeadSpamReview::class)->received($submission);

        $submission->setRelation('files', new Collection($isSpam || $overCeiling ? [] : $this->keepFiles($form, $submission, $files, $cvMonths, $shownMonths)));
        if (! $isSpam) {
            $unkept = max(0, $fileWeight - $submission->files->where('status', FormSubmissionFile::STORED)->count());
            $this->giveBack($form, $unkept, $hourEndsBy);
            $counted -= $unkept;
        }

        if ($overCeiling) {
            LeadMailCeiling::heldBack($form, $submission);
        } elseif (! $isSpam) {
            $this->notify($form, $submission);

            // In-app: everyone on the site who may read leads sees a new one in their bell.
            Notify::holdersOf('forms.view', 'lead.new', [
                'submission' => $submission->ulid,
                // Who to call back — the name, else the phone, else the email the visitor left.
                'name' => $submission->name ?: ($submission->phone ?: ($submission->email ?: '—')),
            ]);

            // The visitor's own confirmation («Xác nhận đã nhận liên hệ») is the website's mail
            // template, so it is sent where the templates live; a fault there never costs the lead: a
            // savepoint of its own, as a failed query would otherwise undo the whole save at the commit.
            if (is_string($submission->email) && $submission->email !== '') {
                $level = DB::transactionLevel();
                try {
                    $received = new LeadReceived($submission, $submission->email, app()->getLocale());
                    DB::transaction(static function () use ($received): void {
                        event($received);
                    });
                } catch (Throwable $e) {
                    if (DB::transactionLevel() < $level) {
                        throw $e;   // the connection dropped, and the lead with it
                    }
                    report($e);
                }
            }
        }

        return $submission;
    }

    /**
     * A ticked checkbox is kept as the sentence the visitor agreed to, in the language they read
     * it in — the evidence of consent; the submission's created_at says when. The consent box's own ends
     * with how long a CV of this lead is kept: the number read on the form, or a smaller one when the
     * field's setting was shortened after the page was drawn. Reads the form's
     * fields as loaded (the lead request loads them with the form), so no second lookup.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, int|null>  $cvMonths
     * @return array<string, mixed>
     */
    private function recordConsent(Form $form, array $data, array $cvMonths): array
    {
        foreach ($form->fields as $field) {
            if ($field->type === 'checkbox' && ! empty($data[$field->key])) {
                $data[$field->key] = trim(FormDraft::text($field->label, app()->getLocale())
                    .($field->key === Form::CONSENT_KEY ? ' '.CvKeepingPeriod::sentence(CvKeepingPeriod::shortest($cvMonths)) : '')) ?: true;
            }
        }

        return $data;
    }

    /**
     * How many months a CV of each CV field the form collects is kept, by field key: one number for the
     * whole form, as its consent sentence says; null for a field the page the lead came from showed none
     * of the periods for.
     *
     * @param  array<array-key, mixed>  $shown
     * @return array<string, int|null>
     */
    private function agreedCvMonths(Form $form, array $shown): array
    {
        $months = [];
        foreach ($form->fields as $field) {
            if (CvKeepingPeriod::of($field) !== null && FormFieldTypes::isCollectable($field)) {
                $months[$field->key] = CvKeepingPeriod::agreed($field, $shown[$field->key] ?? null);
            }
        }
        $shortest = CvKeepingPeriod::shortest($months);

        return array_map(static fn (?int $own): ?int => $own === null ? null : $shortest, $months);
    }

    /**
     * A field that no longer takes CVs keeps no file from a page that said how long it keeps them: such a
     * file would have no end. It was sent as a CV, so it is refused as one. A file from a page drawn before
     * the field took CVs is refused as a CV too: it may be one, and nobody told its sender how long.
     *
     * @param  array<string, list<UploadedFile>>  $files
     * @param  array<string, int|null>  $cvMonths
     * @param  array<array-key, mixed>  $shownMonths  as the page posted them
     * @return list<FormSubmissionFile>
     */
    private function keepFiles(Form $form, FormSubmission $lead, array $files, array $cvMonths, array $shownMonths): array
    {
        $rows = [];
        $level = DB::transactionLevel();
        foreach ($form->fields as $field) {
            if ($field->type !== FormFieldTypes::FILE || ! FormFieldTypes::isCollectable($field)) {
                continue;
            }
            $kind = FormFieldTypes::fileKind($field);
            $max = FormFieldTypes::maxFiles($field);
            if ($kind !== CvKeepingPeriod::KIND && CvKeepingPeriod::months($shownMonths[$field->key] ?? null) !== null) {
                [$kind, $max] = [CvKeepingPeriod::KIND, 0];
            }
            $months = $cvMonths[$field->key] ?? null;
            $i = 0;
            foreach ($files[$field->key] ?? [] as $file) {
                $i++;
                try {
                    $row = DB::transaction(fn (): ?FormSubmissionFile => $i <= $max
                        ? $this->storeFile->handle($lead, $field->key, $kind, $file, $months)
                        : $this->storeFile->refuse($lead, $field->key, $kind, $file, $months));
                } catch (Throwable $e) {
                    if (DB::transactionLevel() < $level) {
                        throw $e;   // the connection dropped, and the lead with it
                    }
                    report($e);

                    continue;
                }
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * How many of the files sent the form could keep: per file field, at most its «Số tệp tối đa».
     *
     * @param  array<string, list<UploadedFile>>  $files
     */
    private function keepableFiles(Form $form, array $files): int
    {
        $count = 0;
        foreach ($form->fields as $field) {
            if ($field->type === FormFieldTypes::FILE && FormFieldTypes::isCollectable($field)) {
                $count += min(count($files[$field->key] ?? []), FormFieldTypes::maxFiles($field));
            }
        }

        return $count;
    }

    /**
     * Takes the files counted but not kept (refused, not written, or a lead past the ceiling) off the
     * website's hour. A counter store that fails keeps the higher count: reported, never thrown.
     */
    private function giveBack(Form $form, int $files, int $hourEndsBy): void
    {
        if ($files <= 0) {
            return;
        }
        try {
            // One atomic step: the hour may have ended between the count and this give-back (an expired
            // counter stays expired, a new hour's is left alone), and another lead may be counting at this moment (its count stays);
            // the counter never goes below zero.
            LimiterGiveBack::apply($this->ceilingKey($form), $files, $hourEndsBy);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Counts a lead that passed the checks toward the website's hour; true once the hour is used up.
     * A counter store that fails throws: no lead is taken unchecked.
     */
    private function overCeiling(Form $form, int $weight): bool
    {
        if ($weight <= 0) {
            return false;
        }

        return RateLimiter::increment($this->ceilingKey($form), self::CEILING_SECONDS, $weight)
            > Cast::int(config('forms.lead_ceilings.submissions_per_site_per_hour'));
    }

    private function ceilingKey(Form $form): string
    {
        return 'lead-site:'.Cast::int($form->site_id);
    }

    /** Narrow to a non-empty string capped to $limit characters (the column width), else null. */
    private function cap(mixed $value, int $limit): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return mb_substr($value, 0, $limit);
    }

    private function isSpam(?string $honeypot, ?string $token, ?string $ip, ?string $host): bool
    {
        // A bot filled the hidden honeypot field — a human never sees it.
        if ($honeypot !== null && trim($honeypot) !== '') {
            return true;
        }

        // A host the platform's widget does not serve shows no widget, so no token is asked there.
        if ($host !== null && ! TurnstileHosts::covers($host)) {
            return false;
        }

        // Turnstile fails closed when a secret IS configured; skipped (passes) in dev.
        return ! $this->turnstile->verify($token, $ip, hostname: $host !== null ? rtrim($host, '.') : null);
    }

    private function notify(Form $form, FormSubmission $submission): void
    {
        $recipients = Cast::strings($form->notify_emails);
        if ($recipients === []) {
            return;
        }
        // Past the plan's leads a month that email the owner: kept and listed, not emailed.
        if (! app(TrialLeadMails::class)->allows($submission)) {
            return;
        }
        if (! LeadMailCeiling::take($form)) {
            LeadMailCeiling::heldBack($form, $submission);

            return;
        }

        // Queued: the visitor's request never waits on SMTP. The button opens this lead in the
        // website's admin, addressed by its ulid and built here, on the website's own host (a
        // worker has no request, so it would build the platform's address).
        $notice = (new NewLeadNotification(
            $submission,
            $form,
            $submission->files->where('status', FormSubmissionFile::STORED)->count(),
            route('admin.forms.index', ['lead' => $submission->ulid]),
        ))->forCurrentSite($recipients);
        // The owner reads the lead in the SITE's language, whatever language the visitor used.
        $notice->locale(app(SiteLocale::class)->default());

        // Pushed once the request's transaction has saved the lead, so the worker always finds it;
        // and pushed HERE, not from the queue's own after-commit hook, so a failure is caught.
        DB::afterCommit(function () use ($notice, $recipients): void {
            try {
                Notification::route('mail', $recipients)->notify($notice);
            } catch (Throwable $e) {
                // Best-effort: a queue failure must not 500 the storefront or lose the lead.
                report($e);
                // …and the website's «Thư gần đây» shows the notice that did not leave. On a sync
                // queue the send itself failed, and the notice's failed() has already logged it.
                if (config('queue.connections.'.Cast::string(config('queue.default')).'.driver') !== 'sync') {
                    $notice->failed($e);
                }
            }
        });
    }
}
