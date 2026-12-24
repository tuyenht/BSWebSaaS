<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Forms\Actions\StoreLeadFile;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * A CV under «Tệp đính kèm» in «Khách liên hệ»: the day it goes by itself, read from its own row, and «Xoá»
 * for whoever may erase the lead for good. Only a CV with a keeping period, of the lead on the screen; never
 * for support staff signed in for a member.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    Storage::fake('leads');
});

/** A member of site 1, made outside any site: Tenancy::enter clears the site around it when it returns. @param list<string> $permissions */
function lcdMember(array $permissions = ['forms.view', 'forms.manage']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'lcd-'.md5(implode(',', $permissions)), $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** A lead of $site's application form with a file per entry of $files (name => months kept, null: no period). @param array<string, int|null> $files */
function lcdLead(string $name, array $files, int $site = 1): FormSubmission
{
    return app(Tenancy::class)->enter($site, function () use ($name, $files): FormSubmission {
        $form = Form::query()->firstOrCreate(['key' => 'ung-tuyen'], ['name' => ['vi' => 'Ứng tuyển'], 'status' => 'active']);
        $form->fields()->firstOrCreate(['key' => 'cv'], ['type' => 'file', 'label' => ['vi' => 'CV'], 'is_required' => false, 'sort_order' => 1,
            'options' => ['accept' => 'cv'], 'validation' => ['max_files' => 3, 'keep_months' => 1]]);
        $lead = FormSubmission::query()->create(['form_id' => $form->id, 'name' => $name, 'status' => 'read', 'data' => []]);
        foreach ($files as $file => $months) {
            app(StoreLeadFile::class)->handle($lead, 'cv', $months === null ? 'cad' : 'cv', UploadedFile::fake()->createWithContent($file, "%PDF-1.4\n".str_repeat('x', 64)), $months);
        }

        return $lead;
    });
}

/** The ulid of $lead's file named $name. */
function lcdFile(FormSubmission $lead, string $name): string
{
    return (string) DB::connection('pgsql_admin')->table('form_submission_files')->where('form_submission_id', $lead->id)->where('original_name', $name)->value('ulid');
}

/** @return list<string> the names of the files still on $lead, whatever their period */
function lcdOn(FormSubmission $lead): array
{
    return DB::connection('pgsql_admin')->table('form_submission_files')->where('form_submission_id', $lead->id)->orderBy('id')->pluck('original_name')->all();
}

function lcdOpen(User $user, ?FormSubmission $lead = null): Testable
{
    return Livewire::actingAs($user)->test(Inbox::class, $lead === null ? [] : ['ulid' => $lead->ulid]);
}

it('says the day a CV goes on the website\'s calendar and the months of its own row, not the form\'s setting now', function (): void {
    // 01:00 in Viet Nam, still the day before in UTC; six months on, 31/03 ends on 30/09
    $this->travelTo(Carbon::parse('2027-03-31 01:00', 'Asia/Ho_Chi_Minh'));
    $lead = lcdLead('Trần Văn Bình', ['cv-binh.pdf' => 6]);

    $member = lcdMember(['forms.view']);
    app(Tenancy::class)->enter(1, function () use ($member, $lead): void {
        lcdOpen($member, $lead)
            ->assertSee('Tự xoá ngày 30/09/2027 (giữ 6 tháng theo câu đồng ý lúc gửi)');
    });
});

it('says no day on a file without a period nor on a refused one, and offers no «Xoá» there', function (): void {
    $lead = lcdLead('Trần Văn Bình', ['ban-ve.pdf' => null]);
    $member = lcdMember();
    app(Tenancy::class)->enter(1, function () use ($member, $lead): void {
        app(StoreLeadFile::class)->refuse($lead, 'cv', 'cv', UploadedFile::fake()->createWithContent('gia.pdf', 'MZ'), 6);
        lcdOpen($member, $lead)->assertSee('ban-ve.pdf')->assertSee('gia.pdf')
            ->assertDontSee('Tự xoá ngày')->assertDontSee(__('leads.file_delete_ask'))->assertDontSee('deleteFile(', false);
    });
});

it('offers «Xoá» with its question in the row to a member who may erase the lead, and to no other', function (): void {
    $lead = lcdLead('Trần Văn Bình', ['cv-binh.pdf' => 6]);
    $file = lcdFile($lead, 'cv-binh.pdf');
    [$manager, $reader] = [lcdMember(), lcdMember(['forms.view', 'forms.files'])];

    app(Tenancy::class)->enter(1, function () use ($lead, $file, $manager, $reader): void {
        $page = lcdOpen($manager, $lead);
        $doc = HTMLDocument::createFromString('<!doctype html><meta charset="utf-8">'.$page->html(), LIBXML_NOERROR);
        $ask = $doc->getElementById('kl-fx-'.$file);
        $no = $doc->getElementById('kl-fn-'.$file);
        expect($ask?->getAttribute('aria-label'))->toBe('Xoá ngay CV cv-binh.pdf')
            ->and(trim((string) $ask?->textContent))->toBe('Xoá')
            ->and($ask?->hasAttribute('wire:click'))->toBeFalse() // the question opens in the browser
            ->and(trim((string) $no?->textContent))->toBe('Hủy')
            ->and($no?->parentElement?->hasAttribute('x-cloak'))->toBeTrue()
            ->and($no?->parentElement?->textContent)->toContain('Xoá CV này ngay? Không lấy lại được.')
            ->and($doc->getElementById('kl-att-h')?->getAttribute('tabindex'))->toBe('-1');

        lcdOpen($reader, $lead)->assertSee('Tự xoá ngày')
            ->assertDontSee(__('leads.file_delete_ask'))->assertDontSee('deleteFile(', false);
    });
});

it('deletes the CV asked about: its row goes, the list counts one less, the message names it and the focus is given back', function (): void {
    $lead = lcdLead('Trần Văn Bình', ['cv-binh.pdf' => 6, 'thu.pdf' => 6]);
    $file = lcdFile($lead, 'cv-binh.pdf');

    $member = lcdMember();
    app(Tenancy::class)->enter(1, function () use ($member, $lead, $file): void {
        $page = lcdOpen($member, $lead)->assertSee('2 tệp đính kèm')->assertSee('Tệp đính kèm (2)')
            ->call('deleteFile', $file)
            ->assertSet('toastMsg', 'Đã xoá CV «cv-binh.pdf»')->assertSet('toastTone', 'success')->assertDispatched('kl-file-gone')
            ->assertDontSeeHtml('kl-f-'.$file)->assertSee('1 tệp đính kèm')->assertSee('Tệp đính kèm (1)')->assertSee('thu.pdf');

        // the last one gone: no files section, no count on the row
        $page->call('deleteFile', lcdFile($lead, 'thu.pdf'))->assertSet('toastMsg', 'Đã xoá CV «thu.pdf»')
            ->assertDontSee('tệp đính kèm')->assertDontSeeHtml('id="kl-att-h"')->assertSeeHtml('id="kl-lead-h"');
    });
    expect(lcdOn($lead))->toBe([])
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'forms.lead.file_deleted')->count())->toBe(2);
});

it('deletes a CV of the lead a wide screen shows first, and of a lead in the Trash', function (): void {
    $member = lcdMember();
    $first = lcdLead('Trần Văn Bình', ['cv-binh.pdf' => 6]);
    app(Tenancy::class)->enter(1, function () use ($member, $first): void {
        lcdOpen($member)->assertSet('lead', '')->assertSet('shown', $first->ulid)
            ->call('deleteFile', lcdFile($first, 'cv-binh.pdf'))->assertSet('toastTone', 'success');
    });
    expect(lcdOn($first))->toBe([]);

    $trashed = lcdLead('Lê Thị Hoa', ['cv-hoa.pdf' => 3]);
    app(Tenancy::class)->enter(1, function () use ($member, $trashed): void {
        FormSubmission::query()->whereKey($trashed->id)->update(['deleted_at' => now()]);
        lcdOpen($member)->set('tab', 'trash')->assertSet('shown', $trashed->ulid)
            ->call('deleteFile', lcdFile($trashed, 'cv-hoa.pdf'))->assertSet('toastTone', 'success');
    });
    expect(lcdOn($trashed))->toBe([]);
});

it('changes nothing for a file that is not a CV of the lead on the screen', function (): void {
    $lead = lcdLead('Trần Văn Bình', ['cv-binh.pdf' => 6, 'ban-ve.pdf' => null]);
    $other = lcdLead('Lê Thị Hoa', ['cv-hoa.pdf' => 6]);
    $theirs = lcdLead('Phạm Nam', ['cv-nam.pdf' => 6], 2);
    $asked = [lcdFile($lead, 'ban-ve.pdf'), lcdFile($other, 'cv-hoa.pdf'), lcdFile($theirs, 'cv-nam.pdf'), (string) Str::ulid(), '', "x' or 1=1", "\0", str_repeat('Z', 26)];

    $member = lcdMember();
    app(Tenancy::class)->enter(1, function () use ($member, $lead, $asked): void {
        foreach ($asked as $ulid) {
            lcdOpen($member, $lead)->call('deleteFile', $ulid)
                ->assertSet('toastMsg', __('leads.file_gone'))->assertSet('toastTone', 'error')->assertSee('cv-binh.pdf');
        }
        expect(fn (): Testable => lcdOpen($member, $lead)->set('shown', (string) Str::ulid()))->toThrow(CannotUpdateLockedPropertyException::class);
    });

    expect(lcdOn($lead))->toBe(['cv-binh.pdf', 'ban-ve.pdf'])->and(lcdOn($other))->toBe(['cv-hoa.pdf'])->and(lcdOn($theirs))->toBe(['cv-nam.pdf'])
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'forms.lead.file_deleted')->count())->toBe(0);
});

it('says a CV is no longer there when someone else has deleted it or its period has ended', function (): void {
    $lead = lcdLead('Trần Văn Bình', ['cv-binh.pdf' => 6]);
    $file = lcdFile($lead, 'cv-binh.pdf');
    $member = lcdMember();

    app(Tenancy::class)->enter(1, function () use ($lead, $file, $member): void {
        [$mine, $theirs] = [lcdOpen($member, $lead), lcdOpen($member, $lead)];
        $theirs->call('deleteFile', $file)->assertSet('toastTone', 'success');
        $mine->call('deleteFile', $file)->assertSet('toastMsg', __('leads.file_gone'))->assertDontSeeHtml('kl-f-'.$file)->assertDispatched('kl-file-gone');
    });
    expect(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'forms.lead.file_deleted')->count())->toBe(1);

    $late = lcdLead('Lê Thị Hoa', ['cv-hoa.pdf' => 1]);
    app(Tenancy::class)->enter(1, function () use ($late, $member): void {
        $page = lcdOpen($member, $late)->assertSee('cv-hoa.pdf');
        $ulid = lcdFile($late, 'cv-hoa.pdf');
        $this->travel(2)->months();
        $page->call('deleteFile', $ulid)->assertSet('toastMsg', __('leads.file_gone'))->assertDontSee('cv-hoa.pdf');
    });
});

it('refuses a member who only reads leads', function (): void {
    $lead = lcdLead('Trần Văn Bình', ['cv-binh.pdf' => 6]);
    $member = lcdMember(['forms.view', 'forms.files']);
    app(Tenancy::class)->enter(1, fn () => lcdOpen($member, $lead)->call('deleteFile', lcdFile($lead, 'cv-binh.pdf'))->assertForbidden());

    expect(lcdOn($lead))->toBe(['cv-binh.pdf']);
});

it('shows support staff signed in for a member the day, not «Xoá», and refuses the delete', function (): void {
    $manager = lcdMember(['forms.view', 'forms.manage', 'forms.files']);
    $lead = lcdLead('Trần Văn Bình', ['cv-binh.pdf' => 6]);
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($manager);
    app(SupportSession::class)->start($manager, $manager, 1, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware: hand each one this session, as StartSession does
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    app(Tenancy::class)->enter(1, fn () => lcdOpen($manager, $lead)
        ->assertSee('Tự xoá ngày')->assertSee(__('admin.support.locked'))->assertDontSee(__('leads.file_delete_ask'))->assertDontSee('deleteFile(', false)
        ->call('deleteFile', lcdFile($lead, 'cv-binh.pdf'))->assertForbidden());

    expect(lcdOn($lead))->toBe(['cv-binh.pdf']);
});

it('reads as many rows for a lead with CVs as for one with another file', function (): void {
    $member = lcdMember();
    $plain = lcdLead('Một tệp', ['a.pdf' => null]);
    $cvs = lcdLead('Nhiều CV', ['b.pdf' => 6, 'c.pdf' => 3, 'd.pdf' => 1]);
    $open = fn (FormSubmission $lead): int => countQueries(fn () => $this->actingAs($member)->get('http://a.test/admin/forms/'.$lead->ulid)->assertOk());
    $open($plain);

    expect($open($cvs))->toBe($open($plain));
});

it('gives a refused file no false reason once the CV before it is gone', function (): void {
    $lead = lcdLead('Trần Văn Bình', ['cv-binh.pdf' => 6]);
    $member = lcdMember();
    app(Tenancy::class)->enter(1, function () use ($member, $lead): void {
        Form::query()->where('key', 'ung-tuyen')->firstOrFail()->fields()->where('key', 'cv')->update(['validation' => json_encode(['max_files' => 1, 'keep_months' => 6])]);
        app(StoreLeadFile::class)->refuse($lead, 'cv', 'cv', UploadedFile::fake()->createWithContent('thu.pdf', "%PDF-1.4\n"), 6);
        app(StoreLeadFile::class)->refuse($lead, 'cv', 'cv', UploadedFile::fake()->createWithContent('anh.exe', 'MZ'), 6);

        lcdOpen($member, $lead)->assertSee(__('leads.file_over', ['n' => 1]))->assertDontSee(__('leads.file_refused'))
            ->call('deleteFile', lcdFile($lead, 'cv-binh.pdf'))
            ->assertSee('thu.pdf')->assertSee(__('leads.file_refused'))->assertDontSee(__('leads.file_bad'));

        // alone in the field, a kind it does not take is still said to be the wrong one
        $lead->files()->where('original_name', 'thu.pdf')->delete();
        lcdOpen($member, $lead)->assertSee('anh.exe')->assertSee(__('leads.file_bad'))->assertDontSee(__('leads.file_refused'));
    });
});

it('gives a file refused as a CV no false reason after its field takes drawings, nor after the field is deleted', function (): void {
    $lead = lcdLead('Trần Văn Bình', []);
    $member = lcdMember();
    app(Tenancy::class)->enter(1, function () use ($member, $lead): void {
        app(StoreLeadFile::class)->refuse($lead, 'cv', 'cv', UploadedFile::fake()->createWithContent('thu.pdf', "%PDF-1.4\n"), 6);
        $field = Form::query()->where('key', 'ung-tuyen')->firstOrFail()->fields()->where('key', 'cv')->firstOrFail();

        $field->update(['options' => ['accept' => 'cad']]);
        lcdOpen($member, $lead)->assertSee('thu.pdf')->assertSee(__('leads.file_refused'))->assertDontSee(__('leads.file_bad'));

        $field->update(['options' => ['accept' => 'img']]);
        lcdOpen($member, $lead)->assertSee(__('leads.file_bad'));

        $field->update(['type' => 'text', 'options' => []]);
        lcdOpen($member, $lead)->assertSee(__('leads.file_refused'))->assertDontSee(__('leads.file_bad'));

        $field->delete();
        lcdOpen($member, $lead)->assertSee('thu.pdf')->assertSee(__('leads.file_refused'))->assertDontSee(__('leads.file_bad'));
    });
});
