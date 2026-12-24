<?php

declare(strict_types=1);

namespace App\Modules\Forms\Observers;

use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Forms\Support\LeadBytes;
use App\Modules\Tenancy\Services\RowBytes;
use Illuminate\Container\Container;

/**
 * Counts a lead and a file kept with it into what the website's leads take (LeadBytes) as they are
 * stored: the change is recorded now and written when the outermost transaction commits
 * (SiteCounterBatch), so a file whose savepoint rolled back adds nothing. A file's size never
 * changes, and one that leaves its lead counts until the sweep deletes it; leads and files are deleted by bulk queries, which call LeadBytes themselves.
 *
 * Keeps nothing of its own: under Octane the event dispatcher builds it from the booted application,
 * not the request's, so the request's RowBytes is taken from the current container when the event fires.
 */
final class LeadBytesObserver
{
    public function created(FormSubmission|FormSubmissionFile $row): void
    {
        if ($row instanceof FormSubmission) {
            self::rows()->created(LeadBytes::METRIC, $row, LeadBytes::LEAD);
        } elseif ($row->status === FormSubmissionFile::STORED) {
            self::rows()->add(LeadBytes::METRIC, $row, max(0, $row->size_bytes));
        }
    }

    public function updating(FormSubmission|FormSubmissionFile $row): void
    {
        if ($row instanceof FormSubmission) {
            self::rows()->updating(LeadBytes::METRIC, $row, LeadBytes::LEAD);
        }
    }

    /** The current request's or job's RowBytes (never one built with the observer). */
    private static function rows(): RowBytes
    {
        return Container::getInstance()->make(RowBytes::class);
    }
}
