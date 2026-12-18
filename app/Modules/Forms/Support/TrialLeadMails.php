<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * How many leads a month may email the website's owner: `trial.form_submissions_monthly`, read through
 * Entitlement (TrialRules), so the trial's 50 applies and a website's own value (staff's, or one kept by
 * `billing:keep-existing-features`) wins over its plan. Every other plan holds the registry default, no cap:
 * one query per lead, no lock.
 *
 * Past it the lead is still kept, listed in «Khách liên hệ» and shown in the bell, the visitor sees the usual
 * thank-you, and only the email to the form's addresses is not sent (SubmitForm). A limit of 0 mails no lead;
 * a negative one is read as 0.
 *
 * What counts: the leads received in the lead's calendar month in the website's time zone (from its first
 * moment, before the next month's) that are not spam, in the Trash too (moving leads there gives no mail
 * back). A lead the owner later marks as spam stops counting. Counted, never past the limit, on the leads
 * indexes that lead with site_id: the kept ones on (site_id, status, created_at) WHERE deleted_at IS NULL,
 * the trashed ones on (site_id, deleted_at) WHERE deleted_at IS NOT NULL (a lead trashed this month was
 * received in it or before), at most limit rows each.
 *
 * Two leads at once: allows() takes the limit's lock for the website (TrialRules::hasRoom) before it counts,
 * held to the end of the request's transaction, so the second one counts the first once it has committed and
 * two leads never both take the last mail.
 *
 * The count reads the live rows, so the owner lowers it by marking leads as spam, erasing them or deleting
 * a form. Accepted: on the trial the mail goes only to the website's own verified members (NotifyRecipients::
 * narrow), so he can only mail himself more. A monthly counter would close it; that is schema work.
 */
final readonly class TrialLeadMails
{
    /** The lead statuses that count: every one but spam. */
    private const array COUNTED = ['new', 'read', 'archived'];

    public function __construct(private TrialRules $trial, private SiteTime $time) {}

    /**
     * Whether $lead, just stored (not spam) in the request's transaction, may still be emailed to the owner:
     * the leads received in its month before it are fewer than the limit. Call it inside that transaction,
     * before the email is queued.
     */
    public function allows(FormSubmission $lead): bool
    {
        $month = $this->monthOf($lead->created_at ?? CarbonImmutable::now());

        // The lock comes after the lead's insert (hasRoom() asks for it before the write), and cannot deadlock:
        // before it this request has only inserted its own new rows (the lead, its files), and a holder of the
        // lock waits on none of them: it only counts, and a read never waits on another's uncommitted row.
        return $this->trial->hasRoom(
            TrialRules::FORM_LEADS,
            fn (int $limit): int => $this->received($month, $limit, $lead->id),
        );
    }

    /**
     * Whether this month's lead emails are used up: the next lead would be kept without its email. False on
     * every plan without a cap.
     */
    public function usedUp(): bool
    {
        $month = $this->thisMonth();

        return $month !== null && $month['used'] >= $month['cap'];
    }

    /**
     * This month's lead emails, for the notice on «Khách liên hệ»: the leads counted so far exactly as allows()
     * counts them (never past the cap, so `used` equals `cap` once the next lead would go without its email),
     * the cap (a negative one read as 0), and the month's first moment and the next month's, in the website's
     * time zone. Null on every plan without a cap. One query for the cap, then at most two bounded counts.
     *
     * @return array{used: int, cap: int, from: CarbonImmutable, until: CarbonImmutable}|null
     */
    public function thisMonth(): ?array
    {
        return $this->monthUnder($this->trial->formLeadsMonthly());
    }

    /**
     * What the trial's notice on «Khách liên hệ» needs, as SQL for a screen that reads it inside a statement it
     * runs anyway: the cap (TrialRules::formLeadsMonthlyExpression), then whether the website is on the free trial
     * (TrialRules::onTrialExpression). noticeFrom() takes what they yielded, in that order.
     *
     * @return list<array{0: string, 1: list<int|string>}>
     */
    public function noticeExpressions(): array
    {
        return [$this->trial->formLeadsMonthlyExpression(), $this->trial->onTrialExpression()];
    }

    /**
     * thisMonth() for the notice, from what noticeExpressions() yielded: null off the free trial (its words name
     * the free emails; a paid plan with a cap of its own says nothing here) and on every plan without a cap, so
     * neither costs a query. Otherwise at most two counts, each stopped at the cap (received()).
     *
     * @return array{used: int, cap: int, from: CarbonImmutable, until: CarbonImmutable}|null
     */
    public function noticeFrom(mixed $storedCap, mixed $onTrial): ?array
    {
        if ($onTrial !== true) {
            return null;
        }

        return $this->monthUnder($this->trial->formLeadsMonthlyFrom($storedCap));
    }

    /**
     * @return array{used: int, cap: int, from: CarbonImmutable, until: CarbonImmutable}|null
     */
    private function monthUnder(int $limit): ?array
    {
        if ($limit >= FeatureRegistry::LIMIT_MAX) {
            return null;
        }
        $cap = max(0, $limit);
        $month = $this->monthOf(CarbonImmutable::now());
        $zone = $this->time->zone();

        return [
            'used' => $this->received($month, $cap, null),
            'cap' => $cap,
            'from' => $month[0]->setTimezone($zone),
            'until' => $month[1]->setTimezone($zone),
        ];
    }

    /**
     * $at's calendar month in the website's time zone: its first moment and the next month's (UTC).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function monthOf(DateTimeInterface $at): array
    {
        $start = CarbonImmutable::instance($at)->setTimezone($this->time->zone())->startOfMonth();

        return [$start->utc(), $start->addMonthNoOverflow()->utc()];
    }

    /**
     * The leads received in $month that count, $except left out, counted up to $limit at most.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $month
     */
    private function received(array $month, int $limit, ?int $except): int
    {
        $limit = max(0, $limit);
        if ($limit === 0) {
            return 0;
        }
        [$since, $until] = $month;
        $kept = $this->upTo($this->counted($except)
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $since)
            ->where('created_at', '<', $until), $limit);
        if ($kept >= $limit) {
            return $kept;
        }

        return $kept + $this->upTo($this->counted($except)
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '>=', $since)
            ->where('created_at', '>=', $since)
            ->where('created_at', '<', $until), $limit - $kept);
    }

    /** How many rows $rows holds, counted up to $limit at most (one statement: a count over a limited read). */
    private function upTo(QueryBuilder $rows, int $limit): int
    {
        return DB::query()->fromSub($rows->limit($limit), 'counted')->count();
    }

    /** The website's counted leads (its site_id, through BelongsToSite), one constant per row. */
    private function counted(?int $except): QueryBuilder
    {
        $query = FormSubmission::query()->toBase()->selectRaw('1')->whereIn('status', self::COUNTED);

        return $except === null ? $query : $query->where('id', '<>', $except);
    }
}
