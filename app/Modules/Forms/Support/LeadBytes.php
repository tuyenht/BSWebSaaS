<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ContentBytes;
use App\Modules\Shared\Support\StoredBytes;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Services\RowBytes;
use App\Modules\Tenancy\Services\SiteCounterBatch;
use Illuminate\Support\Facades\DB;

/**
 * What the website's leads take of the plan's storage (site_counters, `leads.bytes`): the bytes of
 * what visitors wrote (LEAD below) and the size of the files kept with it (`stored`; a file that was
 * refused keeps no object and counts nothing). Every lead kept counts, whatever its status: spam, held
 * ones and the Trash take their room until they are deleted for good.
 *
 * Not counted, because the system makes them: the search words, where the lead came from, the
 * address and browser it was sent from, statuses, dates and ids.
 *
 * LeadBytesObserver counts a lead and a file as they are stored. Leads are deleted for good by bulk
 * queries, which fire no model event, so each of those calls removing() or removingForm() in its
 * transaction, BEFORE the delete (EraseLead, DeleteForm, DeleteLargeForm, PurgeOldLeads,
 * PurgeTrashedLeads): one statement for all of them, no answer loaded, which locks the leads in id
 * order, so one that another request deleted first takes nothing off again. A deleted lead's files, and
 * a file that left its lead alone (its keeping period ended, or a member deleted it), stay in the bucket
 * until SweepLeadFiles deletes them: they leave the total then (removingFiles()), not before. The nightly `counters:reconcile` (LeadBytesReconciler) corrects any drift.
 *
 * Nothing here ever refuses a lead: a website past its plan's storage still receives them.
 *
 * It holds the request's website and SiteCounterBatch (both scoped): take it from the current
 * container where it is used (`app(...)`), never keep one in an object that outlives the request.
 */
final readonly class LeadBytes
{
    public const string METRIC = ContentBytes::LEADS;

    /** @var array<string, string> counted columns of form_submissions */
    public const array LEAD = [
        'data' => StoredBytes::JSONB,
        'name' => StoredBytes::TEXT,
        'email' => StoredBytes::TEXT,
        'phone' => StoredBytes::TEXT,
    ];

    public function __construct(private SiteCounterBatch $batch, private CurrentSite $current, private RowBytes $rows) {}

    /**
     * These leads are about to be deleted for good.
     *
     * @param  list<int>  $ids
     */
    public function removing(array $ids): void
    {
        if ($ids !== []) {
            $this->takeOff(
                self::locked('id = ANY (?::bigint[])'),
                '{'.implode(',', $ids).'}',
            );
        }
    }

    /** Every lead of this form is about to be deleted for good (the form with them). */
    public function removingForm(int $formId): void
    {
        $this->takeOff(self::locked('form_id = ?'), $formId);
    }

    /**
     * The rows of these files, which have left their lead, are about to be deleted. They are locked, so two
     * sweeps at once take a file off once: the second finds it gone.
     *
     * @param  list<int>  $ids
     */
    public function removingFiles(array $ids): void
    {
        if ($ids !== []) {
            $this->takeOff(
                "SELECT coalesce(sum(size_bytes), 0) FROM (SELECT size_bytes FROM form_submission_files
                    WHERE site_id = ? AND id = ANY (?::bigint[]) AND form_submission_id IS NULL AND status = '".FormSubmissionFile::STORED."' ORDER BY id FOR UPDATE) AS f",
                '{'.implode(',', $ids).'}',
            );
        }
    }

    /**
     * Everything the current website's leads take, as one scalar SQL expression. No index of
     * form_submission_files leads with site_id alone, so its files are reached the two ways that have
     * one: through the website's leads, and the ones that have left their lead.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    public function total(): array
    {
        [$sql, $bindings] = $this->rows->total(['form_submissions' => ['id', self::LEAD]]);
        $site = $this->current->id();

        return [
            $sql.' + (SELECT coalesce(sum(f.size_bytes), 0) FROM form_submissions AS s JOIN form_submission_files AS f ON f.form_submission_id = s.id
                    WHERE s.site_id = ? AND f.site_id = ? AND f.status = ?)
                + (SELECT coalesce(sum(size_bytes), 0) FROM form_submission_files WHERE site_id = ? AND form_submission_id IS NULL AND status = ?)',
            [...$bindings, $site, $site, FormSubmissionFile::STORED, $site, FormSubmissionFile::STORED],
        ];
    }

    /** What the current website's leads that meet $which take, their rows locked in id order. */
    private static function locked(string $which): string
    {
        return 'SELECT coalesce(sum(n), 0) FROM (SELECT '.StoredBytes::sql('form_submissions', self::LEAD)." AS n FROM form_submissions WHERE site_id = ? AND {$which} ORDER BY id FOR UPDATE) AS l";
    }

    private function takeOff(string $sum, int|string $which): void
    {
        if ($this->current->hasId()) {
            $site = $this->current->id();
            $this->batch->add($site, [self::METRIC => -Cast::int(DB::scalar($sum, [$site, $which]))]);
        }
    }
}
