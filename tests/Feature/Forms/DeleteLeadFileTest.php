<?php

declare(strict_types=1);

use App\Modules\Forms\Actions\DeleteLeadFile;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Forms\Support\LeadBytes;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Deleting one CV of a lead now: whoever may erase a lead for good (forms.manage) does it, support staff
 * signed in for a member never do. The file leaves its lead at once and the sweeper deletes it; the
 * lead and its other files stay. One audit row, with no file name. Only a file with a keeping period.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('leads');
});

/** @param list<string> $permissions */
function dlfMember(array $permissions, int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'dlf-'.md5(implode(',', $permissions)), $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** A kept file of a new lead of $site, with a period or without. @param array<string, mixed> $lead */
function dlfFile(int $site = 1, bool $period = true, array $lead = []): FormSubmissionFile
{
    return app(Tenancy::class)->enter($site, function () use ($period, $lead): FormSubmissionFile {
        $form = Form::query()->firstOrCreate(['key' => 'tuyen-dung'], ['name' => ['vi' => 'Tuyển dụng'], 'status' => 'active']);
        $submission = FormSubmission::query()->create([...['form_id' => $form->id, 'name' => 'Trần Văn Bình', 'status' => 'new', 'data' => []], ...$lead]);
        $key = 'leads/test/'.Str::ulid();
        Storage::disk('leads')->put($key, '%PDF-1.4');

        return $submission->files()->create([
            'field_key' => 'cv', 'original_name' => 'CV Trần Văn Bình.pdf', 'size_bytes' => 8, 'status' => 'stored', 'storage_key' => $key,
            'keep_months' => $period ? 6 : null, 'delete_after' => $period ? now()->addMonths(6) : null,
        ]);
    });
}

function dlfLeadOf(FormSubmissionFile $file): ?int
{
    $lead = DB::connection('pgsql_admin')->table('form_submission_files')->where('id', $file->id)->value('form_submission_id');

    return $lead === null ? null : (int) $lead;
}

/** @return list<object> */
function dlfAudits(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'forms.lead.file_deleted')->orderBy('id')->get()->all();
}

function dlfDelete(FormSubmissionFile $file, int $site = 1): bool
{
    return app(Tenancy::class)->enter($site, fn (): bool => app(DeleteLeadFile::class)->handle($file->ulid));
}

it('leaves the file in what the website\'s leads take until the sweeper deletes it', function (): void {
    $this->actingAs(dlfMember(['forms.view', 'forms.manage']));
    $file = dlfFile();
    $total = fn (): int => app(Tenancy::class)->enter(1, fn (): int => app(SiteCounters::class)->read([LeadBytes::METRIC])['values'][LeadBytes::METRIC]);
    $before = $total();

    expect(dlfDelete($file))->toBeTrue()->and($total())->toBe($before);
    $this->artisan('forms:sweep-files')->assertSuccessful();
    expect($total())->toBe($before - 8);
    $this->artisan('forms:sweep-files')->assertSuccessful();
    expect($total())->toBe($before - 8);
});

it('takes one CV off its lead at once, once, with one audit row that names no one, and the sweeper deletes it', function (bool $trashed): void {
    $member = dlfMember(['forms.view', 'forms.manage']);
    $this->actingAs($member);
    $file = dlfFile(lead: $trashed ? ['deleted_at' => now()] : []);
    $other = app(Tenancy::class)->enter(1, fn (): FormSubmissionFile => FormSubmission::query()->findOrFail($file->form_submission_id)->files()->create([
        'field_key' => 'cv', 'original_name' => 'khac.pdf', 'size_bytes' => 8, 'status' => 'stored', 'storage_key' => 'leads/test/khac', 'keep_months' => 6, 'delete_after' => now()->addMonths(6),
    ]));

    expect(dlfDelete($file))->toBeTrue()->and(dlfLeadOf($file))->toBeNull()
        ->and(dlfDelete($file))->toBeFalse()
        ->and(dlfLeadOf($other))->toBe($file->form_submission_id);

    $audits = dlfAudits();
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->site_id)->toBe(1)
        ->and($audits[0]->actor_id)->toBe($member->id)
        ->and($audits[0]->auditable_id)->toBe($file->form_submission_id)
        ->and(json_decode((string) $audits[0]->meta, true))->toBe(['file' => $file->ulid, 'form' => 'tuyen-dung']);

    $this->artisan('forms:sweep-files')->assertSuccessful();
    Storage::disk('leads')->assertMissing($file->storage_key);
    $admin = DB::connection('pgsql_admin');
    expect($admin->table('form_submission_files')->pluck('id')->all())->toBe([$other->id])
        ->and($admin->table('form_submissions')->where('id', $file->form_submission_id)->exists())->toBeTrue();
})->with([
    'a lead in the inbox' => [false],
    'a lead in the Trash' => [true],
]);

it('is not counted by the sweeper as a CV whose period had ended, even when that end comes before the sweep', function (): void {
    $this->freezeSecond();
    $this->actingAs(dlfMember(['forms.view', 'forms.manage']));
    $file = dlfFile();
    DB::connection('pgsql_admin')->table('form_submission_files')->where('id', $file->id)->update(['delete_after' => now()->addSecond()]);
    expect(dlfDelete($file))->toBeTrue();

    $this->travel(10)->minutes();
    $this->artisan('forms:sweep-files')->expectsOutputToContain('Deleted 1 file(s) that had left their lead, 0 of them because their keeping period had ended.')->assertSuccessful();

    $swept = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'forms.lead_files.swept')->pluck('meta')->all();
    expect($swept)->toHaveCount(1)
        ->and(json_decode((string) $swept[0], true))->toBe(['count' => 1, 'expired' => 0, 'scheduled' => true]);
});

it('leaves a CV whose period has ended to the sweeper, and a refused one until its own end', function (): void {
    $this->freezeSecond();
    $this->actingAs(dlfMember(['forms.view', 'forms.manage']));
    $refused = dlfFile();
    DB::connection('pgsql_admin')->table('form_submission_files')->where('id', $refused->id)->update(['status' => 'rejected', 'storage_key' => null]);
    expect(dlfDelete($refused))->toBeFalse()->and(dlfLeadOf($refused))->toBe($refused->form_submission_id);

    $ended = dlfFile();
    $this->travelTo($ended->delete_after);
    expect(dlfDelete($ended))->toBeFalse()->and(dlfLeadOf($ended))->toBe($ended->form_submission_id)
        ->and(dlfAudits())->toBe([]);
});

it('refuses a member who may not erase a lead', function (array $permissions): void {
    $this->actingAs(dlfMember($permissions));
    $file = dlfFile();

    expect(fn (): bool => dlfDelete($file))->toThrow(AuthorizationException::class)
        ->and(dlfLeadOf($file))->toBe($file->form_submission_id)->and(dlfAudits())->toBe([]);
})->with([
    'reads leads' => [['forms.view']],
    'takes files' => [['forms.view', 'forms.files']],
]);

it('leaves a file without a period, another website\'s file and one of a form being deleted alone', function (): void {
    $this->actingAs(dlfMember(['forms.view', 'forms.manage']));
    $plain = dlfFile(period: false);
    $theirs = dlfFile(2);
    $deleting = dlfFile();

    expect(dlfDelete($plain))->toBeFalse()->and(dlfDelete($theirs))->toBeFalse();
    DB::connection('pgsql_admin')->table('forms')->where('site_id', 1)->update(['status' => Form::DELETING]);
    expect(dlfDelete($deleting))->toBeFalse();

    foreach ([$plain, $theirs, $deleting] as $file) {
        expect(dlfLeadOf($file))->toBe($file->form_submission_id);
    }
    expect(dlfAudits())->toBe([]);
});

it('refuses support staff signed in for a member, whoever calls it', function (): void {
    $manager = dlfMember(['forms.view', 'forms.manage']);
    $file = dlfFile();
    request()->setLaravelSession(app('session')->driver());
    auth()->login($manager);
    app(SupportSession::class)->start($manager, $manager, 1, 'Kiểm tra', now()->addMinutes(30));

    expect(fn (): bool => dlfDelete($file))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(dlfLeadOf($file))->toBe($file->form_submission_id)->and(dlfAudits())->toBe([]);
});
