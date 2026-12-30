<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Actions\SaveLegalDocument;
use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $withSnapshot = $preview->withSnapshot;
    $swap = $preview->swap;

    // «Văn bản», switched on last so that no screen above has it in its menu: the list with every state of
    // validity, a draft with no day issued and a long title, and the screen of its types.
    DB::connection('pgsql_admin')->table('site_features')->updateOrInsert(['site_id' => 1, 'feature_key' => LegalDocumentSection::FEATURE], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    app()->forgetInstance(Entitlement::class);
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        app(OpenLegalDocumentSection::class)->handle();
        $kind = fn (string $name): Taxonomy => Taxonomy::query()->where('parent_id', ContentSection::query()->where('key', LegalDocumentSection::KEY)->value('taxonomy_id'))
            ->whereHas('translations', fn ($t) => $t->where('locale', 'vi')->where('name', $name))->firstOrFail();
        [$city, $company] = ['Ủy ban nhân dân Thành phố Hà Nội', 'Công ty Demo'];
        foreach ([
            ['Quy định về quản lý chất thải công nghiệp trên địa bàn Thành phố', 'Quyết định', '15/2026/QĐ-UBND', '2026-03-01', $city, '2026-04-15', LegalDocumentValidity::InForce],
            ['Quy chế làm việc của khối văn phòng', 'Quyết định', '08/2026/QĐ-CT', '2026-02-10', $company, '2099-01-01', LegalDocumentValidity::InForce],
            ['Định mức tiêu hao vật tư cho xưởng gia công cơ khí', 'Quyết định', '31/2025/QĐ-CT', '2025-11-20', $company, '2025-12-01', LegalDocumentValidity::Partial],
            ['Lịch cắt điện để bảo trì trạm biến áp', 'Thông báo', '04/TB-CT', '2025-06-02', $company, null, LegalDocumentValidity::Expired],
            ['Về việc hướng dẫn thực hiện các quy định về an toàn, vệ sinh lao động, phòng cháy và chữa cháy, ứng phó sự cố hóa chất tại các cơ sở sản xuất, kinh doanh, dịch vụ trên địa bàn Thành phố trong giai đoạn 2026–2030',
                'Thông báo', '127/TB-UBND', '2026-01-12', $city, null, LegalDocumentValidity::InForce],
            ['Nghỉ lễ Quốc khánh', 'Thông báo', '19/TB-CT', '2025-08-18', $company, null, LegalDocumentValidity::InForce],
            ['Thành lập tổ kiểm kê tài sản cuối năm', 'Quyết định', '44/2025/QĐ-CT', '2025-12-05', $company, '2025-12-05', LegalDocumentValidity::InForce],
            ['Nội quy ra vào cổng nhà máy', 'Quyết định', null, null, $company, null, LegalDocumentValidity::InForce],
        ] as $i => [$title, $type, $number, $issued, $issuer, $effective, $validity]) {
            $live = $issued !== null;
            $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id, 'meta' => []]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'van-ban-'.$i, 'status' => 'draft', 'body' => ['blocks' => []]]);
            $entry->assignCategories([$kind($type)->id]);
            app(SaveLegalDocument::class)->handle($entry->fresh(), new LegalDocumentData($number, $live ? CarbonImmutable::parse($issued) : null, $issuer,
                $effective === null ? null : CarbonImmutable::parse($effective), $validity), $owner);
            if ($live) {
                $entry->update(['status' => 'published', 'published_at' => CarbonImmutable::parse($issued)]);
            }
        }
    });
    foreach ([
        'legal-documents-list' => ['/admin/content?section='.LegalDocumentSection::KEY, ['15/2026/QĐ-UBND', 'Nội quy ra vào cổng nhà máy', e(__('legal_documents.validity.not_yet')), e(__('legal_documents.validity.partial')), e(__('legal_documents.validity.expired'))]],
        'legal-documents-kinds' => ['/admin/taxonomies?section='.LegalDocumentSection::KEY, ['Quyết định', 'Thông báo', 'Thêm loại văn bản']],
    ] as $name => [$path, $shown]) {
        $this->flushSession();
        app('livewire')->flushState();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain(...$shown);
        file_put_contents($dir.'/'.$name.'.html', $html);
    }

    // A document in the post editor: its facts with a main file and two annexes (one with a long name); a
    // publish stopped with what is missing named; a number another document has; and the cards only read, in
    // a language that is not the website's default.
    [$document, $unfinished] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $files = [];
        foreach ([
            ['quyet-dinh-15-2026-qd-ubnd', 'application/pdf', 2_450_000],
            ['phu-luc-1-danh-muc-chat-thai-cong-nghiep-phai-thu-gom-va-phan-loai-tai-nguon-tren-dia-ban-thanh-pho-ha-noi-giai-doan-2026-2030', 'application/pdf', 780_000],
            ['phu-luc-2-ban-do-diem-tap-ket', 'image/png', 1_200_000],
        ] as [$slug, $mime, $size]) {
            $ending = $mime === 'image/png' ? '.png' : '.pdf';
            $hash = hash('sha256', 'legal-document-'.$slug);
            $files[] = Media::query()->create(['collection' => 'library', 'slug' => $slug, 'hash' => $hash, 'original_filename' => $slug.$ending,
                'storage_key' => 's/library/'.$slug.'-'.substr($hash, 0, 12).$ending, 'disk' => 'r2', 'mime' => $mime, 'size' => $size])->ulid;
        }
        $ofNumber = fn (string $number): Entry => Entry::query()->whereKey(LegalDocumentDetail::query()->where('doc_number', $number)->value('entry_id'))->firstOrFail();
        $document = $ofNumber('08/2026/QĐ-CT');   // in force from a day still to come
        app(LegalDocumentFiles::class)->sync($document, $files, $owner);
        $document->translations()->create(['locale' => 'en', 'title' => 'Working rules of the office departments', 'slug' => 'office-working-rules', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return [$document, Entry::query()->whereHas('translations', fn ($t) => $t->where('slug', 'van-ban-7'))->firstOrFail()];
    });
    $documentPage = function (Entry $entry, string $query = '') use ($owner): string {
        $this->flushSession();
        app('livewire')->flushState();

        return (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$entry->ulid.'/edit'.$query)->assertOk()->getContent();
    };
    $html = $documentPage($document);
    expect($html)->toContain('data-legal-facts', trim((string) json_encode('08/2026/QĐ-CT'), '"'), 'phu-luc-2-ban-do-diem-tap-ket', e(__('legal_documents.ed.add_annex')))->not->toContain('id="entry-cover-h"');
    file_put_contents($dir.'/legal-document-editor.html', $html);
    $readOnly = $documentPage($document, '?locale=en');
    expect($readOnly)->toContain('data-legal-facts', 'id="entry-legal-ro"')->not->toContain('id="entry-legal-add"');
    file_put_contents($dir.'/legal-document-editor-read.html', $readOnly);
    $html = $documentPage($unfinished);
    $documentForm = fn (): Testable => Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $unfinished->ulid]);
    foreach ([
        'legal-document-editor-missing' => ['id="entry-legal-miss"', fn () => $documentForm()->call('publish')],
        'legal-document-editor-newer' => ['id="entry-legal-newer"', function () use ($documentForm, $unfinished, $owner) {
            $form = $documentForm();
            app(SaveLegalDocument::class)->handle($unfinished->fresh(), new LegalDocumentData('07/2026/TB', null, 'Phòng Hành chính', null, LegalDocumentValidity::InForce), $owner);

            return $form->set('legalIssuer', 'Ban Giám đốc')->call('save');
        }],
        'legal-document-editor-duplicate' => ['id="entry-legal-dup"', fn () => $documentForm()->set('legalNumber', '08/2026/QĐ-CT')->set('legalIssued', '2026-02-10')->set('legalIssuer', 'Công ty Demo')->call('save')],
    ] as $name => [$shown, $state]) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        expect($part)->toContain($shown);
        file_put_contents($dir.'/'.$name.'.html', $swap($html, $part, 'admin\\.entries\\.editor'));
    }

    // «Thư viện tài liệu»: its list with a PDF, a picture, a long name and a draft without a file, a search
    // that finds nothing, and the editor with the file, without it, just taken off, refused and only read.
    [$guide, $bare] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $root = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 90]);
        $root->translations()->create(['locale' => 'vi', 'name' => 'Thư viện tài liệu', 'slug' => 'thu-vien-tai-lieu']);
        ContentSection::query()->create(['key' => DocumentLibrary::KEY, 'label' => 'Thư viện tài liệu', 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 90]);
        $groups = [];
        foreach (['Catalogue', 'Hồ sơ', 'Bảng kỹ thuật'] as $i => $name) {
            $groups[$name] = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => $i, 'parent_id' => $root->id]);
            $groups[$name]->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'tai-lieu-'.$i]);
        }
        $made = [];
        foreach ([
            ['Catalogue sản phẩm 2027', 'Catalogue', 'application/pdf', 8_808_038],
            ['Hồ sơ năng lực Công ty Demo', 'Hồ sơ', 'application/pdf', 5_347_737],
            ['Bảng dung sai gia công tiêu chuẩn cho chi tiết phay, tiện, khoan và mài bằng thép không gỉ, nhôm và đồng thau dùng trong xưởng cơ khí chính xác', 'Bảng kỹ thuật', 'image/png', 430_080],
            ['Bảng giá phụ tùng quý I/2027', 'Catalogue', null, 0],
        ] as $i => [$title, $group, $mime, $size]) {
            $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id, 'meta' => []]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'tai-lieu-mau-'.$i, 'status' => 'draft', 'body' => ['blocks' => []]]);
            $entry->assignCategories([$groups[$group]->id]);
            if ($mime !== null) {
                $ending = $mime === 'image/png' ? '.png' : '.pdf';
                $hash = hash('sha256', 'document-library-'.$i);
                $file = Media::query()->create(['collection' => 'library', 'slug' => 'tai-lieu-mau-'.$i, 'hash' => $hash, 'original_filename' => 'tai-lieu-mau-'.$i.$ending,
                    'storage_key' => 's/library/tai-lieu-mau-'.$i.'-'.substr($hash, 0, 12).$ending, 'disk' => 'r2', 'mime' => $mime, 'size' => $size]);
                app(LegalDocumentFiles::class)->attachOne($entry->fresh(), $file->ulid, $owner);
                $entry->update(['status' => 'published', 'published_at' => CarbonImmutable::parse('2026-12-10')->addDays($i)]);
            }
            $made[] = $entry->fresh();
        }
        $made[0]->translations()->create(['locale' => 'en', 'title' => 'Product catalogue 2027', 'slug' => 'product-catalogue-2027', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return [$made[0], $made[3]];
    });
    foreach ([
        'document-library-list' => ['', ['Catalogue sản phẩm 2027', 'data-file', 'data-no-file']],
        'document-library-list-none' => ['&q=khongcotailieunao', ['khongcotailieunao']],
    ] as $name => [$query, $shown]) {
        $this->flushSession();
        app('livewire')->flushState();
        $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content?section='.DocumentLibrary::KEY.$query)->assertOk()->getContent();
        expect($html)->toContain(...$shown);
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    $html = $documentPage($guide);
    expect($html)->toContain('tai-lieu-mau-0.pdf', 'Nhóm tài liệu');
    file_put_contents($dir.'/document-library-editor.html', $html);
    $readOnly = $documentPage($guide, '?locale=en');
    expect($readOnly)->toContain('tai-lieu-mau-0.pdf')->not->toContain('id="entry-legal-add"');
    file_put_contents($dir.'/document-library-editor-read.html', $readOnly);
    $html = $documentPage($bare);
    foreach ([
        'document-library-editor-missing' => ['Chưa đăng được: tài liệu chưa có tệp', fn () => Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $bare->ulid])->call('publish')],
        'document-library-editor-dropped' => ['id="entry-legal-undo"', function () use ($guide, $owner) {
            $form = Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $guide->ulid]);

            return $form->call('dropLegalFile', $form->get('legalFiles')[0]);
        }],
    ] as $name => [$shown, $state]) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        expect($part)->toContain($shown);
        file_put_contents($dir.'/'.$name.'.html', $swap($html, $part, 'admin\\.entries\\.editor'));
    }
};
