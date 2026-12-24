<?php

declare(strict_types=1);

namespace App\Modules\Forms\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Deletes one CV of a lead now, before its keeping period ends; the lead and its other files stay. Only
 * a kept file with a period (`delete_after`) that has not ended: a refused CV has nothing stored and its
 * row ends by itself, an ended one is the sweeper's, any other file goes with its lead. Who may erase a lead for good may
 * do it (LeadPolicy::delete, asked here); a support session never, as for an erase.
 *
 * The file is taken off its lead, which puts it out of every member's reach at once, and
 * forms:sweep-files deletes the object, then the row, within the hour: the bucket is never asked inside
 * this transaction. One transaction, the file's row locked first, so two clicks delete it once and write
 * one audit row, and a delete never happens unaudited. The moment that tells the period has not ended is
 * the one written on the row, so forms:sweep-files never counts this file as ended. The audit row names the file's ulid and the
 * form's key, never the file's name or the visitor.
 */
final class DeleteLeadFile
{
    /** @return bool false: there is no such CV (any more) in the current website */
    public function handle(string $ulid): bool
    {
        app(SupportSession::class)->forbid();

        return DB::transaction(function () use ($ulid): bool {
            $now = now();
            $file = FormSubmissionFile::query()
                ->where('ulid', strtoupper($ulid))
                ->whereNotNull('form_submission_id')
                ->where('status', FormSubmissionFile::STORED)
                ->whereNotNull('delete_after')
                ->unexpired($now)
                ->lockForUpdate()
                ->first(['id', 'site_id', 'ulid', 'form_submission_id']);
            $lead = $file === null ? null : FormSubmission::query()->whereKey($file->form_submission_id)->first(['id', 'site_id', 'form_id', 'deleted_at']);
            // a form being deleted is hidden by its scope: its leads are out of reach on every screen
            $form = $lead === null ? null : Form::query()->whereKey($lead->form_id)->value('key');
            if ($file === null || $lead === null || $form === null) {
                return false;
            }
            Gate::authorize('delete', $lead);

            $file->forceFill(['form_submission_id' => null, 'updated_at' => $now])->save();

            Audit::recordOrFail('forms.lead.file_deleted', [
                'auditable_type' => FormSubmission::class,
                'auditable_id' => $lead->id,
                'meta' => ['file' => $file->ulid, 'form' => Cast::string($form)],
            ]);

            return true;
        });
    }
}
