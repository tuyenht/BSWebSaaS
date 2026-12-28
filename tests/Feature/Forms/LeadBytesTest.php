<?php

use App\Modules\Forms\Actions\DeleteForm;
use App\Modules\Forms\Actions\EraseLead;
use App\Modules\Forms\Actions\StoreLeadFile;
use App\Modules\Forms\Actions\SubmitForm;
use App\Modules\Forms\Jobs\DeleteLargeForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Forms\Support\LeadBytes;
use App\Modules\Forms\Support\LeadBytesReconciler;
use App\Modules\Forms\Support\LeadRetention;
use App\Modules\Forms\Support\LeadTrash;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
 * What the website's leads take of its storage (LeadBytes, `leads.bytes`): what visitors wrote, spam
 * and held leads included, and the files kept with them. Every way a lead is deleted for good takes
 * its text off, read before the delete in one statement; its files leave when the sweep deletes them;
 * and the nightly recount finds nothing to correct.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    Storage::fake('leads');
    Notification::fake();
    Mail::fake();
});

/**
 * $work in website $site, in a transaction of its own.
 *
 * @template T
 *
 * @param  Closure(): T  $work
 * @return T
 */
function lbIn(Closure $work, int $site = 1): mixed
{
    return app(Tenancy::class)->enter($site, $work);
}

/** The website's total, as committed. */
function lbTotal(int $site = 1): int
{
    return lbIn(fn (): int => app(SiteCounters::class)->read([LeadBytes::METRIC])['values'][LeadBytes::METRIC], $site);
}

/** What the rows of $site really hold, read past RLS. */
function lbTrue(int $site = 1): int
{
    return (int) DB::connection('pgsql_admin')->scalar(<<<'SQL'
        SELECT (SELECT coalesce(sum(octet_length(data::text) + octet_length(coalesce(name, '')) + octet_length(coalesce(email, '')) + octet_length(coalesce(phone, ''))), 0) FROM form_submissions WHERE site_id = :a)
            + (SELECT coalesce(sum(size_bytes), 0) FROM form_submission_files WHERE site_id = :b AND status = 'stored')
        SQL, ['a' => $site, 'b' => $site]);
}

function lbForm(string $key = 'bao-gia', int $site = 1): Form
{
    return lbIn(fn (): Form => Form::query()->create(['key' => $key, 'name' => ['vi' => 'Báo giá'], 'status' => 'active']), $site);
}

function lbSubmit(Form $form, string $name = 'Trần Văn Bình', bool $spam = false, int $site = 1): FormSubmission
{
    return lbIn(fn (): FormSubmission => app(SubmitForm::class)->handle($form, ['name' => $name, 'email' => 'binh@example.test', 'phone' => '0901 234 567', 'message' => "Cần \"báo giá\"\ngấp/sớm 👋"], honeypot: $spam ? 'bot' : null), $site);
}

function lbFile(FormSubmission $lead, int $pad = 500, string $name = 'ho-so.pdf'): ?FormSubmissionFile
{
    return lbIn(fn (): ?FormSubmissionFile => app(StoreLeadFile::class)->handle($lead, 'cv', 'cv', UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n".str_repeat('x', $pad)), 3), $lead->site_id);
}

/** The reads of what rows are about to leave, while $work runs. */
function lbReads(Closure $work): int
{
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'octet_length') ? 1 : 0;
    });
    $work();

    return $reads;
}

it('counts what a visitor wrote, spam and held leads included', function (): void {
    $form = lbForm();
    lbSubmit($form);
    $one = lbTotal();
    expect($one)->toBe(lbTrue())->toBeGreaterThan(80);

    lbSubmit($form, spam: true);
    expect(lbTotal())->toBe(2 * $one);
    lbIn(fn () => FormSubmission::query()->create(['form_id' => $form->id, 'name' => 'Bị giữ', 'data' => ['a' => 1], 'status' => 'spam', 'is_spam' => true, 'is_held' => true]));
    expect(lbTotal())->toBe(lbTrue())->toBe(2 * $one + strlen('Bị giữ') + strlen('{"a": 1}'));

    // moved to the Trash, marked read: nothing changes
    lbIn(fn () => FormSubmission::query()->where('form_id', $form->id)->update(['deleted_at' => now(), 'status' => 'read']));
    expect(lbTotal())->toBe(lbTrue());
    // a lead whose text is changed through the model
    lbIn(fn () => FormSubmission::query()->firstOrFail()->update(['name' => 'B', 'data' => []]));
    expect(lbTotal())->toBe(lbTrue());
});

it('counts a kept file at its size, a refused one at nothing, and takes it off when it is swept', function (): void {
    $lead = lbSubmit(lbForm());
    $text = lbTotal();

    $file = lbFile($lead);
    expect($file?->status)->toBe(FormSubmissionFile::STORED)
        ->and(lbTotal())->toBe($text + 509)->toBe(lbTrue());
    expect(lbFile($lead, name: 'ma-doc.exe')?->status)->toBe(FormSubmissionFile::REJECTED)
        ->and(lbTotal())->toBe($text + 509);

    // the lead goes at once, its file when its object does
    expect(lbIn(fn (): bool => app(EraseLead::class)->handle($lead->ulid)))->toBeTrue()
        ->and(lbTotal())->toBe(509)->toBe(lbTrue());
    $this->artisan('forms:sweep-files')->assertSuccessful();
    expect(lbTotal())->toBe(0)
        ->and(lbTrue())->toBe(0);
});

it('counts a CV past its keeping period until the sweep deletes it, and takes it off once', function (): void {
    $lead = lbSubmit(lbForm());
    $text = lbTotal();
    $file = lbFile($lead);
    lbFile($lead, 900); // still within its period
    lbIn(fn (): bool => FormSubmissionFile::query()->findOrFail($file?->id)->update(['delete_after' => now()->subMinute()]));
    expect(lbTotal())->toBe($text + 509 + 909)->toBe(lbTrue());

    $this->artisan('forms:sweep-files')->assertSuccessful();
    expect(lbTotal())->toBe($text + 909)->toBe(lbTrue());
    $this->artisan('forms:sweep-files')->assertSuccessful();
    expect(lbTotal())->toBe($text + 909);
});

it('takes off a deleted form\'s leads, in the request or in batches, one read each', function (): void {
    [$small, $large, $kept] = [lbForm('nho'), lbForm('lon'), lbForm('con-lai')];
    foreach ([$small, $small, $large, $large, $large, $kept] as $i => $form) {
        lbSubmit($form, "Khách {$i}", spam: $i === 1);
    }
    lbFile(lbSubmit($kept));

    expect(lbReads(fn () => lbIn(fn (): ?array => app(DeleteForm::class)->handle($small))))->toBe(1)
        ->and(lbTotal())->toBe(lbTrue());

    config(['forms.delete_batch_leads' => 2]);
    DB::connection('pgsql_admin')->table('forms')->where('id', $large->id)->update(['status' => Form::DELETING]);
    $claim = (string) DB::connection('pgsql_admin')->table('forms')->where('id', $large->id)->value('updated_at');
    // two batches (2 + 1 leads), then the row with whatever is left
    expect(lbReads(fn () => expect((new DeleteLargeForm(1, $large->id, $claim))->handle(app(Tenancy::class)))->toBeTrue()))->toBe(3);

    expect(lbIn(fn (): int => FormSubmission::query()->count()))->toBe(2)
        ->and(lbTotal())->toBe(lbTrue())->toBeGreaterThan(509);
});

it('takes off the leads the nightly purges delete', function (): void {
    $form = lbForm();
    [$trashed, $old, $spam] = [lbSubmit($form, 'Thùng rác'), lbSubmit($form, 'Quá hạn'), lbSubmit($form, 'Rác', spam: true)];
    lbSubmit($form, 'Còn lại');
    $admin = DB::connection('pgsql_admin')->table('form_submissions');
    (clone $admin)->where('id', $trashed->id)->update(['deleted_at' => now()->subDays(LeadTrash::DAYS + 1)]);
    (clone $admin)->where('id', $old->id)->update(['created_at' => now()->subYears(6)]);
    (clone $admin)->where('id', $spam->id)->update(['created_at' => now()->subDays(LeadRetention::SPAM_DAYS + 1), 'updated_at' => now()->subDays(LeadRetention::SPAM_DAYS + 1)]);

    $this->artisan('leads:purge-trash')->assertSuccessful();
    expect(lbIn(fn (): int => FormSubmission::query()->count()))->toBe(3)->and(lbTotal())->toBe(lbTrue());
    $this->artisan('leads:purge-old')->assertSuccessful();
    expect(lbIn(fn (): int => FormSubmission::query()->count()))->toBe(1)->and(lbTotal())->toBe(lbTrue())->toBeGreaterThan(0);
});

it('takes a lead off once when a second request deletes it again', function (): void {
    $form = lbForm();
    $gone = lbSubmit($form);
    lbSubmit($kept = lbForm('khac'), 'Còn lại');

    lbIn(fn (): bool => app(EraseLead::class)->handle($gone->ulid));
    lbIn(fn () => app(LeadBytes::class)->removing([$gone->id])); // read before the first one committed, deleted after
    lbIn(fn () => app(LeadBytes::class)->removingForm($form->id));
    expect(lbTotal())->toBe(lbTrue())->toBeGreaterThan(0);

    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (str_contains($query->sql, 'octet_length')) {
            $locks[] = str_contains($query->sql, 'ORDER BY id FOR UPDATE');
        }
    });
    lbIn(fn (): ?array => app(DeleteForm::class)->handle($kept));
    expect($locks)->toBe([true])->and(lbTotal())->toBe(0);
});

it('recounts one website\'s files without reading every other website\'s', function (): void {
    $lead = lbSubmit(lbForm());
    lbFile($lead);
    $admin = DB::connection('pgsql_admin');
    // 300 other websites of 40 leads, a file each, and a few files whose lead is gone
    $admin->statement("insert into sites (ulid, tenant_id, name, status, created_at, updated_at) select lpad(g::text, 26, 'W'), 1, 'W' || g, 'active', now(), now() from generate_series(1, 300) g");
    $admin->statement("insert into forms (site_id, ulid, key, name, status, created_at, updated_at) select id, lpad(id::text, 26, 'F'), 'f', '{}', 'active', now(), now() from sites where ulid like 'WW%'");
    $admin->statement("insert into form_submissions (site_id, ulid, form_id, name, status, created_at, updated_at) select f.site_id, lpad(f.id || 'X' || g, 26, 'L'), f.id, 'K', 'new', now(), now() from forms f, generate_series(1, 40) g where f.ulid like 'FF%'");
    $admin->statement(<<<'SQL'
        insert into form_submission_files (site_id, ulid, form_submission_id, field_key, original_name, size_bytes, storage_key, status, created_at, updated_at)
        select site_id, lpad(id::text, 26, 'T'), case when id % 50 <> 0 then id end, 'cv', 'a.pdf', 1000, 'k' || id, 'stored', now(), now() from form_submissions where ulid like 'LL%'
        SQL);
    foreach (['sites', 'form_submissions', 'form_submission_files'] as $table) {
        $admin->statement("analyze {$table}");
    }

    $plan = lbIn(function (): string {
        [$sql, $bindings] = app(LeadBytesReconciler::class)->recount();

        return implode("\n", array_map(static fn (object $row): string => (string) $row->{'QUERY PLAN'}, DB::select('EXPLAIN '.$sql, $bindings)));
    });

    expect($plan)->toContain('form_submission_files_submission_idx')
        ->toContain('form_submission_files_orphan_idx')
        ->not->toContain('Seq Scan on form_submission_files');
    // and it still finds every file: the ones with a lead and the ones without
    $site = (int) $admin->table('form_submission_files')->whereNull('form_submission_id')->min('site_id');
    expect(lbIn(fn (): int => app(LeadBytesReconciler::class)->count(500)[LeadBytes::METRIC], $site))->toBe(lbTrue($site))->toBeGreaterThan(40000);
});

it('adds nothing for a file whose savepoint rolled back, and never moves another website\'s total', function (): void {
    $lead = lbSubmit(lbForm());
    $before = lbTotal();
    lbIn(function () use ($lead): void {
        try {
            DB::transaction(function () use ($lead): void {
                app(StoreLeadFile::class)->handle($lead, 'cv', 'cv', UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nxxx"), 3);
                throw new RuntimeException('this file fails');
            });
        } catch (RuntimeException) {
        }
    });
    lbSubmit(lbForm(site: 2), 'Khách website 2', site: 2);

    expect(lbTotal())->toBe($before)->toBe(lbTrue())
        ->and(lbTotal(2))->toBe(lbTrue(2))->toBeGreaterThan(0);
});

it('leaves nothing for the nightly recount after a mixed series, and fills a total never counted', function (): void {
    $form = lbForm();
    $lead = lbSubmit($form);
    lbFile($lead);
    lbFile(lbSubmit($form, 'Khách có tệp'), 900);
    lbSubmit($form, spam: true);
    lbIn(fn (): bool => app(EraseLead::class)->handle($lead->ulid)); // its file waits for the sweep, still counted
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();
    $this->artisan('forms:sweep-files')->assertSuccessful();
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();

    $counted = lbTotal();
    DB::connection('pgsql_admin')->table('site_counters')->where('metric', LeadBytes::METRIC)->delete();
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 1')->assertSuccessful();
    expect(lbTotal())->toBe($counted)->toBe(lbTrue())->toBeGreaterThan(909);
});
