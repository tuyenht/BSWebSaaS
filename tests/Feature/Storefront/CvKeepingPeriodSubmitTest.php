<?php

declare(strict_types=1);

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
 * A visitor sends a CV. The page says how long it is kept, beside the consent box, and posts back the
 * months it said; the CV is kept for the smaller of that and the field's setting when it arrives, and the
 * consent kept with the lead says the same number. From a page that said none of the periods no CV is
 * kept, and the visitor is told a file was missed; the lead always is. What is written then never changes.
 * A refused CV leaves a row with its name, which ends as a kept one's does: with the months agreed, else
 * after the shortest of the periods.
 */

const CKP_CONSENT = 'Tôi đồng ý cho website lưu thông tin trên.';

beforeEach(function (): void {
    seedTenancy();
    Notification::fake();
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings, audit_logs restart identity cascade');
    config(['services.turnstile.secret_key' => '', 'services.turnstile.site_key' => '', 'forms.file_kinds' => ['cad', 'cv', 'img']]);
    enableFormAttachments(1);
    Storage::fake('leads');
});

/** The application form of site 1: name, a CV field per entry of $cv (key => months), the consent box. @param array<string, int|null> $cv */
function ckpForm(array $cv = ['cv' => 6], string $kind = 'cv'): Form
{
    return app(Tenancy::class)->enter(1, function () use ($cv, $kind): Form {
        $form = Form::query()->create(['key' => 'ung-tuyen', 'name' => ['vi' => 'Ứng tuyển'], 'status' => 'active', 'notify_emails' => []]);
        $form->fields()->create(['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1]);
        foreach ($cv as $key => $months) {
            $form->fields()->create(['key' => $key, 'type' => 'file', 'label' => ['vi' => 'CV'], 'is_required' => false, 'sort_order' => 2,
                'options' => ['accept' => $kind], 'validation' => ['max_files' => 2, ...($months === null ? [] : ['keep_months' => $months])]]);
        }
        $form->fields()->create(['key' => 'consent', 'type' => 'checkbox', 'label' => ['vi' => CKP_CONSENT], 'is_required' => true, 'sort_order' => 9]);

        return $form;
    });
}

/** Sends the form with $each PDFs per key of $files; $shown is what the page posts as `_cv_months`. @param list<string> $files */
function ckpSend(mixed $shown, array $files = ['cv'], int $each = 1): void
{
    $sent = [];
    foreach ($files as $key) {
        $sent[$key] = array_map(fn (): UploadedFile => UploadedFile::fake()->createWithContent('CV.pdf', "%PDF-1.4\n".str_repeat('x', 64)), range(1, $each));
    }
    test()->from('http://a.test/tuyen-dung')
        ->post('http://a.test/forms/ung-tuyen', ['name' => 'Bình', 'consent' => '1', ...$sent, ...($shown === null ? [] : ['_cv_months' => $shown])])
        ->assertSessionHasNoErrors()->assertRedirect('http://a.test/tuyen-dung')->assertSessionHas('form_success');
}

/** @return list<array{string, int|null, string|null}> each file's status, months and last day in Viet Nam */
function ckpFiles(): array
{
    return DB::connection('pgsql_admin')->table('form_submission_files')->orderBy('id')->get(['status', 'keep_months', 'delete_after'])
        ->map(fn ($f): array => [$f->status, $f->keep_months, $f->delete_after === null ? null : Carbon::parse($f->delete_after)->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i')])->all();
}

function ckpConsent(): mixed
{
    return app(Tenancy::class)->enter(1, fn (): mixed => FormSubmission::query()->firstOrFail()->data['consent'] ?? null);
}

/** The page /tuyen-dung of site 1, with the application form on it. */
function ckpPage(): void
{
    app(Tenancy::class)->enter(1, function (): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Tuyển dụng', 'slug' => 'tuyen-dung', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'form', 'props' => ['form_key' => 'ung-tuyen']]]]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/tuyen-dung', 'entry_id' => $entry->id]);
    });
}

function ckpSays(int $months): string
{
    return CKP_CONSENT." Hồ sơ (CV) được giữ {$months} tháng kể từ ngày gửi để xét tuyển, hết hạn tự xoá.";
}

it('keeps a CV for the smaller of what the page said and the setting, and the consent says the same', function (mixed $shown, int $set, int $kept, string $ends): void {
    $this->travelTo(Carbon::parse('2027-01-31 09:00', 'Asia/Ho_Chi_Minh'));
    ckpForm(['cv' => $set]);

    ckpSend(['cv' => $shown]);

    expect(ckpFiles())->toBe([['stored', $kept, $ends]])
        ->and(ckpConsent())->toBe(ckpSays($kept))
        ->and(session('form_files_missed'))->toBeNull();
})->with([
    'the page and the setting agree' => ['6', 6, 6, '2027-07-31 09:00'],
    'an old page said longer' => ['12', 1, 1, '2027-02-28 09:00'],
    'an old page said shorter' => ['3', 12, 3, '2027-04-30 09:00'],
    'sent as a number' => [3, 3, 3, '2027-04-30 09:00'],
]);

it('keeps the lead and no CV when the page said none of the periods, and tells the visitor', function (mixed $shown): void {
    $this->travelTo(Carbon::parse('2027-01-31 09:00', 'Asia/Ho_Chi_Minh'));
    ckpForm(['cv' => 6]);

    ckpSend($shown);

    expect(ckpFiles())->toBe([['rejected', 1, '2027-02-28 09:00']])
        ->and(Storage::disk('leads')->allFiles())->toBe([])
        ->and(ckpConsent())->toBe(CKP_CONSENT)
        ->and(session('form_files_missed'))->toBe(1);
})->with([
    'nothing' => [null],
    'not one of the four' => [['cv' => '2']],
    'a negative one' => [['cv' => '-1']],
    'empty' => [['cv' => '']],
    'a list' => [['cv' => ['6']]],
    'a plain text for the whole' => ['6'],
    'for another field' => [['khac' => '6']],
]);

it('never gives another kind of file a period', function (): void {
    ckpForm(['anh' => 6], 'cad');

    ckpSend(null, ['anh']);

    expect(ckpFiles())->toBe([['stored', null, null]])->and(ckpConsent())->toBe(CKP_CONSENT);
});

it('keeps no file without an end from a page that told one, once the field takes drawings instead', function (): void {
    $this->travelTo(Carbon::parse('2027-01-31 09:00', 'Asia/Ho_Chi_Minh'));
    ckpForm(['cv' => 6], 'cad'); // the page was drawn while the field took CVs

    ckpSend(['cv' => '6']);

    expect(ckpFiles())->toBe([['rejected', 1, '2027-02-28 09:00']])
        ->and(Storage::disk('leads')->allFiles())->toBe([])
        ->and(session('form_files_missed'))->toBe(1);
});

it('keeps no CV of a field the page did not know yet, and the others for the number it said', function (): void {
    $this->travelTo(Carbon::parse('2027-01-15 09:00', 'Asia/Ho_Chi_Minh'));
    ckpForm(['cv' => 6, 'thu' => 3]);

    ckpSend(['cv' => '6'], ['cv', 'thu']);

    expect(ckpFiles())->toBe([['stored', 6, '2027-07-15 09:00'], ['rejected', 1, '2027-02-15 09:00']])
        ->and(ckpConsent())->toBe(ckpSays(6))
        ->and(session('form_files_missed'))->toBe(1);
});

it('ends the row of a CV over the field\'s number of files with the CVs kept beside it, and gives a drawing over it none', function (string $kind, mixed $shown, array $period): void {
    $this->travelTo(Carbon::parse('2027-01-15 09:00', 'Asia/Ho_Chi_Minh'));
    ckpForm(['cv' => 6], $kind); // two files at most

    ckpSend($shown, ['cv'], 3);

    expect(ckpFiles())->toBe([['stored', ...$period], ['stored', ...$period], ['rejected', ...$period]]);
})->with([
    'CVs' => ['cv', ['cv' => '3'], [3, '2027-04-15 09:00']],
    'drawings' => ['cad', null, [null, null]],
]);

it('leaves a CV already received as it is when the setting changes', function (): void {
    $this->travelTo(Carbon::parse('2027-01-31 09:00', 'Asia/Ho_Chi_Minh'));
    $form = ckpForm(['cv' => 6]);
    ckpSend(['cv' => '6']);
    $before = ckpFiles();

    app(Tenancy::class)->enter(1, fn () => $form->fields()->where('key', 'cv')->update(['validation' => json_encode(['max_files' => 2, 'keep_months' => 1])]));
    ckpSend(['cv' => '6']);

    expect(ckpFiles())->toBe([$before[0], ['stored', 1, '2027-02-28 09:00']]);
});

it('keeps every CV of a form for the shortest period of its CV fields, the one the page says', function (): void {
    $this->travelTo(Carbon::parse('2027-01-15 09:00', 'Asia/Ho_Chi_Minh'));
    ckpForm(['cv' => 3, 'thu' => 12]);

    ckpSend(['cv' => '3', 'thu' => '12'], ['thu', 'cv']);

    expect(ckpFiles())->toBe([['stored', 3, '2027-04-15 09:00'], ['stored', 3, '2027-04-15 09:00']])
        ->and(ckpConsent())->toBe(ckpSays(3));
});

it('says one period on a form with several CV fields, and posts that one back for each', function (): void {
    ckpForm(['cv' => 12, 'thu' => 3]);
    ckpPage();

    $this->get('http://a.test/tuyen-dung')->assertOk()
        ->assertSee(ckpSays(3))->assertDontSee('12 tháng')
        ->assertSee('name="_cv_months[cv]" value="3"', false)->assertSee('name="_cv_months[thu]" value="3"', false);
});

it('says the period beside the consent box and posts it back, on a form that takes CVs only', function (): void {
    ckpForm(['cv' => 6]);
    ckpPage();

    $this->get('http://a.test/tuyen-dung')->assertOk()
        ->assertSee(ckpSays(6))
        ->assertSee('<input type="hidden" name="_cv_months[cv]" value="6">', false);

    // the field no longer has a period: it is not drawn, and nothing is said of CVs
    DB::connection('pgsql_admin')->table('form_fields')->where('key', 'cv')->update(['validation' => json_encode(['max_files' => 2])]);
    $this->get('http://a.test/tuyen-dung')->assertOk()->assertSee(CKP_CONSENT)
        ->assertDontSee('_cv_months')->assertDontSee('Hồ sơ (CV) được giữ')->assertDontSee('name="cv[]"', false);
});
