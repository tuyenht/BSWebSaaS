<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Leads\LeadListQuery;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * A CV is kept for the period its sender was told. Once it has ended the file is out of a member's
 * reach at once, and the hourly sweeper takes it off its lead (the lead stays, one in the Trash too),
 * deletes the object, then the row, website by website. A file with no period stays as long as its lead.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    Storage::fake('leads');
});

/** A lead of $site. @param array<string, mixed> $attrs */
function cvkLead(int $site = 1, array $attrs = []): FormSubmission
{
    return app(Tenancy::class)->enter($site, function () use ($attrs): FormSubmission {
        $form = Form::query()->firstOrCreate(['key' => 'tuyen-dung'], ['name' => ['vi' => 'Tuyển dụng'], 'status' => 'active']);

        return FormSubmission::query()->create([...['form_id' => $form->id, 'name' => 'Trần Văn Bình', 'status' => 'new', 'data' => []], ...$attrs]);
    });
}

/** A kept file of $lead with its object, and a period of 3 months ending $until (null: no period). */
function cvkFile(FormSubmission $lead, ?DateTimeInterface $until): FormSubmissionFile
{
    $key = 'leads/site-'.$lead->site_id.'/'.Str::ulid();
    Storage::disk('leads')->put($key, '%PDF-1.4');

    return app(Tenancy::class)->enter($lead->site_id, fn (): FormSubmissionFile => FormSubmissionFile::query()->create([
        'form_submission_id' => $lead->id, 'field_key' => 'cv', 'original_name' => 'cv.pdf', 'size_bytes' => 8, 'status' => 'stored', 'storage_key' => $key,
        'keep_months' => $until === null ? null : 3, 'delete_after' => $until,
    ]));
}

/** @return array<string, mixed>|null */
function cvkRow(FormSubmissionFile $file): ?array
{
    $row = DB::connection('pgsql_admin')->table('form_submission_files')->where('id', $file->id)->first();

    return $row === null ? null : (array) $row;
}

/** @return array<int, array<string, mixed>> what each website's audit row of a sweep says, by website */
function cvkAudits(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'forms.lead_files.swept')->orderBy('id')->get()
        ->mapWithKeys(fn ($r): array => [$r->site_id => json_decode((string) $r->meta, true)])->all();
}

it('deletes each website\'s CVs whose period has ended, a trashed lead\'s too, and keeps the leads and every other file', function (): void {
    $this->freezeSecond();
    $lead = cvkLead();
    $trashed = cvkLead(1, ['deleted_at' => now()]);
    $theirs = cvkLead(2);
    $gone = [cvkFile($lead, now()), cvkFile($trashed, now()->subDay()), cvkFile($theirs, now()->subMonth())];
    $kept = [cvkFile($lead, now()->addSecond()), cvkFile($lead, null), cvkFile($theirs, now()->addMonth())];
    $deletedLead = cvkLead();
    $orphan = cvkFile($deletedLead, now()->addMonth());
    DB::connection('pgsql_admin')->table('form_submissions')->where('id', $deletedLead->id)->delete();

    $this->artisan('forms:sweep-files')->expectsOutputToContain('Deleted 4 file(s)')->assertSuccessful();

    foreach ([...$gone, $orphan] as $file) {
        expect(cvkRow($file))->toBeNull();
        Storage::disk('leads')->assertMissing($file->storage_key);
    }
    foreach ($kept as $file) {
        expect(cvkRow($file)['form_submission_id'])->toBe($file->form_submission_id);
        Storage::disk('leads')->assertExists($file->storage_key);
    }
    expect(DB::connection('pgsql_admin')->table('form_submissions')->count())->toBe(3)
        ->and(cvkAudits())->toBe([
            1 => ['count' => 3, 'expired' => 2, 'scheduled' => true],
            2 => ['count' => 1, 'expired' => 1, 'scheduled' => true],
        ]);

    // again: nothing more to delete, and nothing more in the log
    $this->artisan('forms:sweep-files')->expectsOutputToContain('Deleted 0 file(s)')->assertSuccessful();
    expect(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'forms.lead_files.swept')->count())->toBe(2);
});

it('takes more than one chunk of ended CVs off their lead in one run', function (): void {
    $lead = cvkLead();
    DB::connection('pgsql_admin')->statement(<<<'SQL'
        insert into form_submission_files (site_id, ulid, form_submission_id, field_key, original_name, size_bytes, status, storage_key, keep_months, delete_after)
        select 1, upper(substr(md5(g::text), 1, 26)), ?, 'cv', 'cv.pdf', 1, 'stored', 'leads/none/' || g, 1, now() - interval '1 day' from generate_series(1, 401) g
        SQL, [$lead->id]);

    $this->artisan('forms:sweep-files')->expectsOutputToContain('Deleted 401 file(s)')->assertSuccessful();
    expect(DB::connection('pgsql_admin')->table('form_submission_files')->count())->toBe(0);
});

it('finishes in the next run what the bucket did not delete, the file already out of reach', function (): void {
    $lead = cvkLead();
    $file = cvkFile($lead, now()->subMinute());
    $real = Storage::disk('leads');
    Storage::set('leads', new class($real->getDriver(), $real->getAdapter(), $real->getConfig()) extends FilesystemAdapter
    {
        public function delete($paths): bool
        {
            return false;
        }
    });

    $this->artisan('forms:sweep-files')->expectsOutputToContain('1 object(s) could not be deleted')->assertFailed();
    expect(cvkRow($file)['form_submission_id'])->toBeNull()->and(cvkAudits())->toBe([]);
    $real->assertExists($file->storage_key);

    Storage::set('leads', $real);
    $this->artisan('forms:sweep-files')->assertSuccessful();
    expect(cvkRow($file))->toBeNull()->and($real->allFiles())->toBe([])
        ->and(cvkAudits())->toBe([1 => ['count' => 1, 'expired' => 1, 'scheduled' => true]]);
});

it('neither lists nor counts an ended CV before the sweeper has come', function (): void {
    $lead = cvkLead();
    $ended = cvkFile($lead, now()->addHour());
    $open = cvkFile($lead, now()->addMonth());
    $seen = fn (): array => app(Tenancy::class)->enter(1, fn (): array => [
        $lead->files()->pluck('id')->all(),
        (int) (new LeadListQuery('', [], '', '', '', app(SiteTime::class), hiddenFormIds: []))->rows('all', null, 20, 100)->firstOrFail()->getAttribute('files_count'),
    ]);

    expect($seen())->toBe([[$ended->id, $open->id], 2]);
    $this->travel(61)->minutes();
    expect($seen())->toBe([[$open->id], 1])->and(cvkRow($ended)['form_submission_id'])->toBe($lead->id);
});

it('shows and deletes a website\'s own files only', function (): void {
    $theirs = cvkFile(cvkLead(2), now()->subDay());

    app(Tenancy::class)->enter(1, function () use ($theirs): void {
        expect(DB::table('form_submission_files')->count())->toBe(0)
            ->and(DB::table('form_submission_files')->where('id', $theirs->id)->update(['form_submission_id' => null]))->toBe(0);
    });
    expect(cvkRow($theirs)['form_submission_id'])->not->toBeNull();
});

it('finds the ended CVs of a website through the index made for it', function (): void {
    $lead = cvkLead();
    $theirs = cvkLead(2);
    foreach ([$lead, $theirs] as $of) {
        DB::connection('pgsql_admin')->statement(<<<'SQL'
            insert into form_submission_files (site_id, ulid, form_submission_id, field_key, original_name, size_bytes, status, storage_key, keep_months, delete_after)
            select ?, upper(substr(md5(?::text || g), 1, 26)), ?, 'cv', 'cv.pdf', 1, 'stored', 'leads/none/' || g, 12, now() + g * interval '10 minutes' from generate_series(1, 12000) g
            SQL, [$of->site_id, $of->site_id, $of->id]);
    }
    cvkFile($lead, now()->subDay());
    DB::connection('pgsql_admin')->statement('analyze form_submission_files');

    $asked = null;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if ($asked === null && str_contains($query->sql, 'skip locked')) {
            $asked = [$query->sql, $query->bindings];
        }
    });
    $this->artisan('forms:sweep-files')->expectsOutputToContain('Deleted 1 file(s)')->assertSuccessful();

    expect($asked)->not->toBeNull();
    $plan = app(Tenancy::class)->enter(1, fn (): string => implode("\n", array_map(fn ($r): string => (string) ((array) $r)['QUERY PLAN'], DB::select('explain '.$asked[0], $asked[1]))));
    expect($plan)->toContain('form_submission_files_expiry_idx')->not->toContain('Seq Scan')->not->toContain('Sort');
});
