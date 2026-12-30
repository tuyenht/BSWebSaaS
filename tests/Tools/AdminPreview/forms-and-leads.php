<?php

use App\Modules\Admin\Livewire\Forms\FormEditor;
use App\Modules\Admin\Livewire\Forms\FormList;
use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Forms\Actions\StoreLeadFile;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\TrialLeadMails;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // Khách liên hệ: the inbox and one quote lead, whose answers sit under the form's labels and
    // whose ticked consent box shows the sentence stored with the lead.
    $lead = app(Tenancy::class)->enter(1, function (): FormSubmission {
        $form = Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active']);
        $form->fields()->createMany([
            ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1],
            ['key' => 'phone', 'type' => 'tel', 'label' => ['vi' => 'Số điện thoại'], 'sort_order' => 2],
            ['key' => 'company', 'type' => 'text', 'label' => ['vi' => 'Công ty'], 'sort_order' => 3],
            ['key' => 'service', 'type' => 'select', 'label' => ['vi' => 'Nhu cầu'], 'sort_order' => 4,
                'options' => ['choices' => [['value' => 'cnc', 'label' => ['vi' => 'Gia công CNC']]]]],
            ['key' => 'details', 'type' => 'textarea', 'label' => ['vi' => 'Nội dung cần báo giá'], 'sort_order' => 5],
            ['key' => 'drawing', 'type' => 'file', 'label' => ['vi' => 'Bản vẽ kèm theo'], 'sort_order' => 6,
                'options' => ['accept' => 'cad'], 'validation' => ['max_files' => 3]],
            ['key' => 'consent', 'type' => 'checkbox', 'label' => ['vi' => 'Tôi đồng ý cho website lưu thông tin liên hệ.'], 'is_required' => true, 'sort_order' => 7],
        ]);
        $form->submissions()->create(['data' => ['name' => 'Trần Minh Khoa', 'phone' => '0903 112 233'], 'name' => 'Trần Minh Khoa', 'phone' => '0903 112 233', 'status' => 'new']);
        $form->submissions()->create(['data' => ['name' => 'Nhận vay nhanh', 'details' => 'Vay tiền trực tuyến duyệt trong 5 phút.'], 'name' => 'Nhận vay nhanh', 'email' => 'vaynhanh247@mail.ru', 'status' => 'spam', 'is_spam' => true]);

        $lead = $form->submissions()->create(['status' => 'read', 'name' => 'Phạm Thị Lan', 'phone' => '0915 668 383', 'source_url' => 'https://'.ADMIN_PREVIEW_HOST.'/lien-he', 'data' => [
            'name' => 'Phạm Thị Lan', 'phone' => '0915 668 383', 'company' => 'Công ty TNHH Cơ khí Bình Minh', 'service' => 'cnc',
            'details' => "Trục inox 304, 40 cái.\nCần giao trong tháng 12.", 'consent' => 'Tôi đồng ý cho website lưu thông tin liên hệ.',
        ]]);
        // «Tệp đính kèm»: two drawings kept, a file whose bytes are not what its name says, and a CV with the day it goes
        Storage::fake('leads');
        $store = app(StoreLeadFile::class);
        $store->handle($lead, 'drawing', 'cad', UploadedFile::fake()->createWithContent('truc-inox-304.step', "ISO-10303-21;\n".str_repeat('x', 2_500_000)));
        $store->handle($lead, 'drawing', 'cad', UploadedFile::fake()->createWithContent('ban-ve-lap-rap.pdf', "%PDF-1.4\n".str_repeat('x', 880_000)));
        $store->handle($lead, 'drawing', 'cad', UploadedFile::fake()->createWithContent('bang-gia.dwg', 'MZ'));
        $store->handle($lead, 'drawing', 'cv', UploadedFile::fake()->createWithContent('cv-pham-thi-lan.pdf', "%PDF-1.4\n".str_repeat('x', 420_000)), 6);

        return $lead;
    });
    foreach (['leads' => '/admin/forms', 'lead-detail' => '/admin/forms/'.$lead->ulid, 'leads-spam' => '/admin/forms?status=spam'] as $name => $path) {
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    // «Xóa theo yêu cầu của khách» on the lead being read: the question naming the visitor.
    $leadPage = (string) file_get_contents($dir.'/lead-detail.html');
    $erase = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Inbox::class, ['ulid' => $lead->ulid])
        ->call('askErase', $lead->ulid)->assertSet('eraseOpen', true)->html());
    expect($erase)->toContain('role="alertdialog"', e(__('leads.erase_title', ['name' => 'Phạm Thị Lan'])));
    expect($leadPage)->toContain(e(__('leads.files_title', ['n' => 4])), 'truc-inox-304.step', e(__('leads.file_bad')), e(__('leads.file_download')),
        e(__('leads.file_delete_ask')), e(__('leads.file_delete_aria', ['name' => 'cv-pham-thi-lan.pdf'])));
    file_put_contents($dir.'/lead-erase.html', str_replace('</body>', $erase.'</body>', $leadPage));
    // «Chuyển vào Thùng rác» on the lead being read: the message with «Hoàn tác»; then the Trash tab
    // (each row with its days left) and a lead in it, with its band and «Khôi phục».
    $moved = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Inbox::class, ['ulid' => $lead->ulid])
        ->call('moveToTrash', $lead->ulid)->assertSet('toastMsg', __('leads.toast_trashed'))->html());
    file_put_contents($dir.'/lead-trashed-toast.html', str_replace('</body>', $moved.'</body>', (string) file_get_contents($dir.'/leads.html')));
    app(Tenancy::class)->enter(1, function () use ($lead): void {
        $lead->form->submissions()->create(['status' => 'archived', 'name' => 'Lê Văn Tùng', 'email' => 'tung.le@example.test', 'data' => ['name' => 'Lê Văn Tùng', 'details' => 'Hỏi giá bánh răng côn.']])
            ->forceFill(['deleted_at' => now()->subDays(12)])->save();
    });
    foreach (['leads-trash' => '/admin/forms?status=trash', 'lead-trash-detail' => '/admin/forms?status=trash&lead='.$lead->ulid] as $name => $path) {
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain(e(__('leads.st_trash')));
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->whereKey($lead->id)->update(['deleted_at' => null]));

    // Biểu mẫu: the list (the quote form above, with its leads and one recipient), its editor and a
    // new form from the «Đăng ký tư vấn» starting point.
    $quote = app(Tenancy::class)->enter(1, function (): Form {
        $form = Form::query()->where('key', 'bao-gia')->firstOrFail();
        $form->update(['notify_emails' => ['kinhdoanh@anvinh.vn']]);

        return $form;
    });
    enableFormAttachments(1); // a plan that takes drawings and pictures: the editor offers every kind
    app()->forgetScopedInstances(); // the next pages read the website's plan again
    foreach (['form-builder' => '/admin/form-builder', 'form-builder-edit' => '/admin/form-builder/'.$quote->ulid.'/edit', 'form-builder-new' => '/admin/form-builder/create/consult'] as $name => $path) {
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    // A file field open in the editor: its kinds, its number of files and the size note.
    $fileField = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(FormEditor::class, ['ulid' => $quote->ulid])
        ->call('addField', 'file')->html());
    expect($fileField)->toContain(e(__('form_builder.file_accept')), e(__('form_builder.file_bigger')));
    file_put_contents($dir.'/form-builder-file.html', str_replace('</body>', $fileField.'</body>', (string) file_get_contents($dir.'/form-builder-edit.html')));
    // A field that takes CVs, saved without the keeping period it asks for: the select with its message.
    $kinds = config('forms.file_kinds');
    config(['forms.file_kinds' => ['cad', 'cv', 'img']]);
    $cvField = app(Tenancy::class)->enter(1, function () use ($owner, $quote): string {
        $page = Livewire::actingAs($owner)->test(FormEditor::class, ['ulid' => $quote->ulid])->call('addField', 'file');
        $i = count($page->get('fields')) - 1;

        return $page->set("fields.{$i}.label", 'CV của bạn')->set("fields.{$i}.accept", 'cv')->call('save')->html();
    });
    config(['forms.file_kinds' => $kinds]);
    expect($cvField)->toContain(e(__('form_builder.cv_keep_label')), e(__('form_builder.cv_keep_error')), e(__('form_builder.cv_kept_none')));
    file_put_contents($dir.'/form-builder-cv.html', str_replace('</body>', $cvField.'</body>', (string) file_get_contents($dir.'/form-builder-edit.html')));
    // «Xóa» on the quote form: the question with its leads and «Tắt biểu mẫu» instead.
    $formsPage = (string) file_get_contents($dir.'/form-builder.html');
    $ask = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(FormList::class)
        ->call('askDelete', $quote->ulid)->assertSet('confirmOpen', true)->html());
    expect($ask)->toContain('role="alertdialog"', __('form_builder.del_off'));
    file_put_contents($dir.'/form-builder-delete.html', str_replace('</body>', $ask.'</body>', $formsPage));
    // The leads inbox while the website's contact form is switched off: the band with «Bật lại».
    $contact = app(Tenancy::class)->enter(1, fn (): Form => Form::query()->where('key', Form::SYSTEM_KEY)->firstOrFail());
    app(Tenancy::class)->enter(1, fn () => $contact->update(['status' => 'disabled']));
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/forms')->assertOk()->getContent();
    expect($html)->toContain('data-state="form-off"');
    file_put_contents($dir.'/leads-form-off.html', $html);
    app(Tenancy::class)->enter(1, fn () => $contact->update(['status' => 'active']));
    // The trial strip (board 16) on the free trial with the upgrade invitation on: 47 of the month's 50 lead emails
    // sent («Sắp hết», info), then a cap of 47 («Đã hết», warning). The leads above that count this month (the
    // trashed one only while its day is in this month) are read first and topped up to 47, so every day of the
    // month renders the same two strips.
    $admin = DB::connection('pgsql_admin');
    $sitePlan = $admin->table('sites')->where('id', 1)->value('plan_id');
    $upsellWas = app(UpgradeInvitation::class)->isOn();
    $trialPlan = (int) $admin->table('plans')->insertGetId(['key' => 'preview-trial-strip', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    foreach (['trial.products_max' => 30, 'media.storage_mb' => 300] as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $trialPlan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $extra = [];
    try {
        $admin->table('sites')->where('id', 1)->update(['plan_id' => $trialPlan]);
        app(UpgradeInvitation::class)->set(true);
        $setCap = fn (int $cap) => $admin->table('site_features')->updateOrInsert(['site_id' => 1, 'feature_key' => 'trial.form_submissions_monthly'], ['value' => (string) $cap, 'created_at' => now(), 'updated_at' => now()]);
        $setCap(50);
        [$counted, $monthNo] = app(Tenancy::class)->enter(1, fn (): array => [app(TrialLeadMails::class)->thisMonth()['used'] ?? 0, app(SiteTime::class)->now()->month]);
        expect($counted)->toBeLessThan(47);
        $extra = app(Tenancy::class)->enter(1, fn (): array => array_map(fn (int $i): int => $contact->submissions()->create(['data' => ['name' => "Khách {$i}"], 'name' => "Khách {$i}", 'status' => 'read'])->id, range(1, 47 - $counted)));
        foreach (['leads-trial-near' => [50, 'near', 'bg-admin-info/10', "Đã gửi 47/50 thư báo miễn phí của tháng {$monthNo}."], 'leads-trial-out' => [47, 'out', 'bg-admin-warning/10', "Đã dùng hết 47 thư báo miễn phí của tháng {$monthNo}."]] as $name => [$cap, $kind, $tone, $title]) {
            $setCap($cap);
            $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/forms')->assertOk()->getContent();
            expect(preg_match('/<div[^>]*data-state="trial-mail"[^>]*>/', $html, $strip))->toBe(1)
                ->and($strip[0])->toContain('data-k="'.$kind.'"', $tone)
                ->and($html)->toContain($title, 'data-plan-lock-cta');
            file_put_contents($dir.'/'.$name.'.html', $html);
        }
        // The trial card on "Tổng quan" (board 02): pages and posts near their limit, then none left.
        $held = app(Tenancy::class)->enter(1, fn (): int => app(EntryCap::class)->held(100000));
        foreach (['dashboard-trial-near' => [intdiv($held * 10, 9) + 1, 'warn'], 'dashboard-trial-full' => [$held, 'full']] as $name => [$cap, $state]) {
            $admin->table('site_features')->updateOrInsert(['site_id' => 1, 'feature_key' => 'trial.entries_max'], ['value' => (string) $cap, 'created_at' => now(), 'updated_at' => now()]);
            $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
            expect(preg_match('/data-meter="entries" data-k="'.$state.'"/', $html))->toBe(1)
                ->and($html)->toContain('data-meter="products"', 'data-meter="storage"', 'data-plan-lock-cta');
            file_put_contents($dir.'/'.$name.'.html', $html);
        }
        // The same trial website paused (board 02 «Tạm dừng»): its owner while another trial of theirs is open,
        // another member, its owner when it cannot be opened, then «Tổng quan» once it is open again.
        $admin->table('site_features')->where('site_id', 1)->where('feature_key', 'trial.entries_max')->delete();
        $customer = $admin->table('tenants')->where('id', $admin->table('sites')->where('id', 1)->value('tenant_id'))->first(['id', 'owner_user_id']);
        $sibling = (int) $admin->table('sites')->insertGetId(['ulid' => (string) str()->ulid(), 'tenant_id' => $customer->id, 'plan_id' => $trialPlan, 'name' => 'Website dùng thử khác', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $pause = AuditLog::query()->create(['action' => PauseIdleTrialSites::AUDIT, 'actor_label' => 'console', 'site_id' => 1]);
        $member = User::factory()->create(['name' => 'Phạm Biên Tập']);
        app(Tenancy::class)->enter(1, fn () => grantRole($member, 'preview-paused-member', ['entries.view']));
        $claimKeys = config('billing.trial_claim_keys');
        $phone = config('support.phone');
        config(['support.phone' => '0900 000 111']);
        $admin->table('sites')->where('id', 1)->update(['status' => 'paused']);
        $admin->table('tenants')->where('id', $customer->id)->update(['owner_user_id' => $owner->id]);
        foreach (['error-paused-trial' => [$owner, 'paused-trial'], 'error-paused-member' => [$member, 'paused-member'], 'error-paused-failed' => [$owner, 'paused-failed']] as $name => [$who, $key]) {
            if ($key === 'paused-failed') {
                $admin->table('sites')->where('id', $sibling)->delete();
                config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => 'short'], 'previous' => ['version' => 0, 'key' => '']]]);
            }
            $this->flushSession();
            $html = (string) $this->actingAs($who)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertForbidden()->getContent();
            expect($html)->toContain('data-te-page="'.$key.'"', 'href="tel:0900000111"', 'bsSession(');
            if ($key === 'paused-trial') {
                expect($html)->toContain(e(__('errors.paused.other_owner', ['max' => 1])));
            }
            file_put_contents($dir.'/'.$name.'.html', $html);
        }
        $admin->table('sites')->where('id', 1)->update(['status' => 'active']);
        $this->flushSession();
        $html = (string) $this->actingAs($owner)->withSession(['admin.site_reopened.1' => true])->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
        expect($html)->toContain('data-state="site-reopened"', e(__('dash.reopened_idle', ['days' => 60])));
        file_put_contents($dir.'/dashboard-reopened.html', $html);
        config(['billing.trial_claim_keys' => $claimKeys, 'support.phone' => $phone]);
        $admin->table('tenants')->where('id', $customer->id)->update(['owner_user_id' => $customer->owner_user_id]);
        $admin->table('audit_logs')->where('id', $pause->id)->delete();
        $admin->table('model_has_roles')->where('model_type', User::class)->where('model_id', $member->id)->delete();
        $admin->table('roles')->where('site_id', 1)->where('name', 'preview-paused-member')->delete();
        $admin->table('users')->where('id', $member->id)->delete();
    } finally {
        $admin->table('site_features')->where('site_id', 1)->whereIn('feature_key', ['trial.form_submissions_monthly', 'trial.entries_max'])->delete();
        $admin->table('sites')->where('id', 1)->update(['plan_id' => $sitePlan]);
        $admin->table('plans')->where('id', $trialPlan)->delete();
        app(UpgradeInvitation::class)->set($upsellWas);
        app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->whereIn('id', $extra)->delete());
    }
};
