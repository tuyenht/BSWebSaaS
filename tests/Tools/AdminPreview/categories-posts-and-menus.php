<?php

use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteSetting;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // "Chuyên mục" of the news section: a small tree as deep as it may go (three levels), one category translated,
    // long enough names that a clipped name or a sideways scroll shows up. «Tin công ty» keeps blocks of its own
    // above its list and the website has a default below every list (the drawer's «Khối trên / dưới danh sách»).
    $company = app(Tenancy::class)->enter(1, function (): Taxonomy {
        $root = Taxonomy::query()->whereKey(ContentSection::query()->where('key', 'posts')->value('taxonomy_id'))->firstOrFail();
        $make = fn (string $name, ?Taxonomy $parent, array $names = []): Taxonomy => app(CreateTaxonomy::class)
            ->handle('post_cat', $parent, new TaxonomyData(names: ['vi' => $name] + $names));
        $company = $make('Tin công ty', $root, ['en' => 'Company news']);
        $make('Sự kiện và hội chợ triển lãm ngành cơ khí chính xác', $company);
        $make('Hội chợ Mechanical Expo', $company);
        $know = $make('Kiến thức', $root);
        $make('Gia công CNC', $know);
        $make('Khuyến mãi', $root);
        Taxonomy::query()->whereKey($company->id)->update(['meta' => ['layout_blocks' => ['before_list' => ['vi' => ['blocks' => [
            ['type' => 'features', 'props' => ['heading' => 'Vì sao khách hàng chọn chúng tôi?']],
            ['type' => 'cta', 'props' => ['heading' => 'Đăng ký nhận bản tin hằng tháng']],
        ]]]]]]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'layout_blocks'], ['value' => [
            'after_list' => ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Cần tư vấn thêm? Gọi cho chúng tôi']]]]],
        ]]);

        return $company;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies?section=posts')->assertOk()->getContent();
    expect($html)->toContain('data-bs-lazy="bsCategories"', 'Gia công CNC', 'data-cover-filled', e(__('categories.ui_drop_cover_title')));
    file_put_contents($dir.'/categories.html', $html);
    // the same with «Dịch» in the drawer (the month's words and the button), and locked on a plan without AI words
    [$aiKey, $aiWords, $upsellWas] = [config('ai.providers.anthropic.key'), config('bs-ai.words_monthly'), app(UpgradeInvitation::class)->isOn()];
    config(['ai.providers.anthropic.key' => 'preview-only-not-a-key']);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies?section=posts')->assertOk()->getContent();
    expect($html)->toContain('data-ai-quota', 'data-ai-translate');
    file_put_contents($dir.'/categories-ai.html', $html);
    config(['bs-ai.words_monthly' => 0]);
    app(UpgradeInvitation::class)->set(true);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies?section=posts')->assertOk()->getContent();
    expect($html)->toContain('data-ai-locked', 'data-plan-lock-cta');
    file_put_contents($dir.'/categories-ai-lock.html', $html);
    app(UpgradeInvitation::class)->set($upsellWas);
    config(['ai.providers.anthropic.key' => $aiKey, 'bs-ai.words_monthly' => $aiWords]);
    // «Sửa trong Trình dựng trang» on its band above the list: the category's own blocks in the builder.
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies/'.$company->ulid.'/bands/before_list')->assertOk()->getContent();
    expect($html)->toContain('Vì sao khách hàng chọn chúng tôi?', e(__('blocks.editor_save_back')));
    file_put_contents($dir.'/categories-band.html', $html);
    // The same tree while support staff are signed in for the owner: it only looks.
    $staff = User::factory()->withAuthenticatorApp()->create(['name' => 'Lê Hoàng Phúc']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $html = $this->withSession(['support_session' => [
        'staff_id' => $staff->id, 'staff_label' => 'Lê Hoàng Phúc', 'member_id' => $owner->id, 'reason' => 'Khách nhờ xếp lại chuyên mục',
        'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null,
    ]])->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/taxonomies?section=posts')->assertOk()->getContent();
    expect($html)->toContain(e(__('categories.ui_support_banner')));
    file_put_contents($dir.'/categories-support.html', $html);
    $this->flushSession();

    // The post editor's «Chuyên mục» card (board 07): a post filed under two categories of its section and
    // one of another (that section's name beside it), «Chuyên mục chính» under the list, «Thêm chuyên mục
    // mới» for the owner. The post and the category made for it are taken away again: the screens
    // below count their own.
    $tech = null;
    $filed = app(Tenancy::class)->enter(1, function () use ($owner, &$tech): Entry {
        $jobs = Taxonomy::query()->whereKey(ContentSection::query()->where('key', 'pv-jobs')->value('taxonomy_id'))->firstOrFail();
        $tech = app(CreateTaxonomy::class)->handle('post_cat', $jobs, new TaxonomyData(names: ['vi' => 'Kỹ thuật viên']));
        $id = fn (string $name): int => (int) Taxonomy::query()->where('vocabulary', 'post_cat')
            ->whereHas('translations', fn ($q) => $q->where('name', $name))->value('id');
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Tuyển kỹ thuật viên vận hành máy CNC', 'slug' => 'tuyen-ky-thuat-vien-cnc',
            'status' => 'draft', 'body' => ['blocks' => []]]);
        $entry->assignCategories([$id('Tin công ty'), $id('Gia công CNC'), $tech->id]);

        return $entry;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$filed->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('id="entry-cat-main"', 'Kỹ thuật viên', 'Tuyển dụng', __('entries.ed.cat_add'));
    file_put_contents($dir.'/post-editor-categories.html', $html);
    app(Tenancy::class)->enter(1, function () use ($filed, $tech): void {
        $filed->forceDelete();
        $tech?->translations()->delete();
        $tech?->delete();
    });

    // «Thông tin tuyển dụng» (board 07): a post filed under a category that lists jobs, with three boxes (one
    // «Nổi bật»), «Hạn nộp» and «Nhãn trên thẻ», so the four boxes are used: the suggestions wait and say why.
    // Taken away again, as above.
    [$jobPost, $jobList] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $list = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Việc làm kỹ thuật']));
        Taxonomy::query()->whereKey($list->id)->update(['list_template' => 'grid-job']);
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id, 'meta' => [
            'facts' => [
                ['text' => ['vi' => 'Nhà máy 2 – Thạch Thất'], 'tone' => 'plain'],
                ['text' => ['vi' => 'Toàn thời gian · SL: 3'], 'tone' => 'plain'],
                ['text' => ['vi' => 'Lương: 9 – 14 triệu/tháng'], 'tone' => 'accent'],
                ['text' => ['vi' => 'Hạn nộp: 15/12/2026', 'en' => 'Apply by: 15/12/2026'], 'tone' => 'plain'],
            ],
            'badge' => ['vi' => 'Tuyển gấp'],
        ]]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Kỹ thuật viên vận hành máy CNC', 'slug' => 'ky-thuat-vien-van-hanh-cnc',
            'status' => 'draft', 'body' => ['blocks' => []]]);
        $entry->assignCategories([$list->id]);

        return [$entry, $list];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$jobPost->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-entry-job', 'data-more-open', e(__('entries.ed.job_full', ['max' => 4])), 'Hạn nộp: 15/12/2026', 'Tuyển gấp');
    file_put_contents($dir.'/post-editor-job.html', $html);
    app(Tenancy::class)->enter(1, function () use ($jobPost, $jobList): void {
        $jobPost->forceDelete();
        $jobList->translations()->delete();
        $jobList->delete();
    });

    // The news list (Tin tức): posts in the categories above, with cover pictures, several statuses
    // and two authors, as the posts variant of the list board shows them. A cover is the picture's
    // row (cover_media_id: a key in meta is no cover); here two rows whose address is swapped below for
    // an image the preview server has, and one post in three has none (the placeholder).
    $mediaConfig = config('media');
    config(['media.driver' => 'cloudflare', 'media.cloudflare.base' => 'http://'.ADMIN_PREVIEW_HOST]);
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $writer = User::query()->create(['name' => 'Trần Thị Lan', 'email' => 'lan@'.ADMIN_PREVIEW_HOST, 'password' => 'a-strong-password']);
        $cat = fn (string $name): int => (int) Taxonomy::query()->where('vocabulary', 'post_cat')
            ->whereHas('translations', fn ($q) => $q->where('name', $name))->value('id');
        $covers = array_map(fn (string $file): int => Media::query()->create(['collection' => 'library', 'slug' => $file, 'hash' => hash('sha256', $file),
            'original_filename' => $file.'.png', 'storage_key' => 's/library/'.$file.'-'.substr(hash('sha256', $file), 0, 12).'.png', 'mime' => 'image/png', 'size' => 4_000])->id, ['logo-sm', 'logo-light']);
        $rows = [
            ['Khánh thành nhà xưởng gia công cơ khí chính xác mới tại Phú Nghĩa', 'khanh-thanh-nha-xuong-moi', 'published', 'Tin công ty', 0],
            ['Những điều nên biết trước khi đặt gia công CNC', 'dieu-nen-biet-truoc-khi-dat-gia-cong', 'published', 'Gia công CNC', 1],
            ['Thông báo lịch nghỉ Tết Nguyên đán 2027', 'lich-nghi-tet-2027', 'scheduled', 'Tin công ty', 0],
            ['Chọn vật liệu thép cho chi tiết chịu mài mòn', 'chon-vat-lieu-thep', 'draft', 'Kiến thức', 1],
            ['Ưu đãi 10% cho đơn gia công đầu tiên', 'uu-dai-don-dau-tien', 'draft', 'Khuyến mãi', 0],
            ['Tham gia Hội chợ Mechanical Expo 2026', 'hoi-cho-mechanical-expo-2026', 'archived', 'Hội chợ Mechanical Expo', 1],
        ];
        foreach ($rows as $i => [$title, $slug, $status, $category, $byWriter]) {
            $hash = hash('sha256', $slug);
            Media::query()->create(['collection' => 'library', 'slug' => 'anh-'.$slug, 'hash' => $hash,
                'original_filename' => 'anh-'.$slug.'.jpg', 'storage_key' => 's/library/anh-'.$slug.'-'.substr($hash, 0, 12).'.jpg',
                'mime' => 'image/jpeg', 'size' => 120_000, 'width' => 1200, 'height' => 800]);
            $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'author_id' => $byWriter ? $writer->id : $owner->id,
                'view_count' => [1240, 860, 0, 0, 35, 410][$i],
                'cover_media_id' => $i % 3 === 2 ? null : $covers[$i % 2], 'meta' => [],
                'published_at' => $status === 'scheduled' ? now()->addDays(20) : ($status === 'draft' ? null : now()->subDays($i + 1))]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
            if ($i === 0) {
                $entry->translations()->create(['locale' => 'en', 'title' => 'New precision machining workshop opens', 'slug' => 'new-workshop-opens', 'status' => 'draft', 'body' => ['blocks' => []]]);
            }
            if (($id = $cat($category)) > 0) {
                $entry->taxonomies()->attach($id, ['position' => 0, 'site_id' => 1]);
            }
        }
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content?section=posts')->assertOk()->getContent();
    expect($html)->toContain('Khánh thành nhà xưởng gia công', 'data-role-note', 'Kiến thức › Gia công CNC', 'loading="lazy"', 'data-img="0"');
    // No file stands behind the two cover rows: the page names the preview server's pictures instead.
    $swap = static fn (string $page): string => (string) preg_replace('~s/library/(logo-sm|logo-light)-[0-9a-f]{12}\.png~', 'images/admin/$1.png', $page);
    // Both cover rows are drawn, each by its own stored address (the sidebar logo holds the swapped path
    // without a width, so that path alone would prove nothing).
    expect($html)->toContain('s/library/logo-sm-', 's/library/logo-light-');
    $html = $swap($html);
    expect($html)->toContain('/images/admin/logo-sm.png?w=', '/images/admin/logo-light.png?w=')
        ->not->toContain('s/library/logo-sm-')
        ->not->toContain('s/library/logo-light-');
    file_put_contents($dir.'/post-list.html', $html);

    // The same list's other states for axe: a search that matches nothing («Bỏ lọc»), and the
    // Trash with one post in it (each row tells the days it has left).
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content?section=posts&q=khong-co-bai-nao-khop')->assertOk()->getContent();
    file_put_contents($dir.'/post-list-nomatch.html', $swap($html));
    app(Tenancy::class)->enter(1, fn () => Entry::query()->where('type', 'post')->where('status', 'archived')->firstOrFail()->delete());
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content?section=posts&tab=trash')->assertOk()->getContent();
    expect($html)->toContain('Tham gia Hội chợ Mechanical Expo 2026');
    file_put_contents($dir.'/post-list-trash.html', $swap($html));
    config(['media' => $mediaConfig]);

    // The product editor with the same shared Google part (no short description: a product has
    // none). The catalog is switched on only now, so the screens above keep their menus.
    $product = app(Tenancy::class)->enter(1, function (): Product {
        SiteModule::query()->updateOrCreate(['module_key' => 'catalog'], ['enabled' => true]);
        $product = Product::query()->create(['status' => 'draft', 'sku' => 'DG-CNC-001', 'price' => 12500000]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá kẹp phôi CNC 5 trục', 'slug' => 'do-ga-kep-phoi-cnc-5-truc',
            'seo_title' => 'Đồ gá kẹp phôi CNC 5 trục', 'seo_description' => '']);

        return $product;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$product->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-seo-fields')->not->toContain('wire:model="excerpt"');
    file_put_contents($dir.'/product-editor.html', $html);
    // The picture strip with two pictures and videos (one with a long title), for the strip's screenshots.
    $withVideos = app(Tenancy::class)->enter(1, function (): Product {
        $item = Product::query()->create(['status' => 'draft', 'price' => 9000, 'meta' => ['videos' => [
            ['yt' => 'dQw4w9WgXcQ', 'title' => 'Cắt thử thép'], ['yt' => 'aaaaaaaaaaa', 'title' => ''],
            ['yt' => 'bbbbbbbbbbb', 'title' => 'Một tiêu đề video rất dài để thử việc cắt chữ và xuống dòng trong ô nhỏ'],
        ]]]);
        $item->translations()->create(['locale' => 'vi', 'name' => 'Mũi khoan có video', 'slug' => 'mui-khoan-co-video']);
        foreach ([0, 1] as $position) {
            $media = Media::query()->create(['collection' => 'library', 'slug' => "strip-{$position}", 'hash' => hash('sha256', "strip{$position}"), 'storage_key' => "s/library/strip-{$position}.png",
                'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024, 'original_filename' => "anh-{$position}.png"]);
            $item->images()->create(['media_id' => $media->id, 'position' => $position]);
        }

        return $item;
    });
    $this->flushSession();
    $strip = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$withVideos->ulid.'/edit')->assertOk()->getContent();
    expect($strip)->toContain('data-vid-i="2"', 'ped-yt');
    file_put_contents($dir.'/product-editor-videos.html', $strip);
    // The language bar (board 09) on the English version: the name and link written, Japanese not yet,
    // Vietnamese the source; the product's own cards locked with «Chung».
    app(Tenancy::class)->enter(1, fn () => $product->translations()->create(['locale' => 'en', 'name' => '5-axis CNC workholding fixture', 'slug' => 'cnc-5-axis-fixture']));
    $en = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$product->ulid.'/edit?locale=en')->assertOk()->getContent();
    file_put_contents($dir.'/product-editor-en.html', $en);
    expect($html)->toContain('data-lang-bar', 'data-lb-pill="en"')->not->toContain('data-shared-chip')
        ->and($en)->toContain('data-lang-bar', 'data-current="en"', 'data-lb-pill="ja" data-k="empty"', 'data-lb-pill="en" data-k="partial"', 'data-shared-chip');
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/create')->assertOk()->getContent();
    expect($html)->toContain('data-child-screen', 'ped-child-mi')->not->toContain('wire:click="trash"');
    file_put_contents($dir.'/product-new.html', $html);

    // Trình đơn on a selling site: a products section with one category and a header setting, so the
    // phone menu area shows its note about the products tab.
    app(Tenancy::class)->enter(1, function (): void {
        $root = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $root->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm', 'slug' => 'san-pham-xem-truoc']);
        ContentSection::query()->updateOrCreate(['key' => 'products'], ['label' => 'Sản phẩm', 'entry_type' => 'post', 'taxonomy_id' => $root->id]);
        app(CreateTaxonomy::class)->handle('post_cat', $root->fresh() ?? $root, new TaxonomyData(names: ['vi' => 'Đồ gá']));
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['top_bar' => ['items' => []], 'text_size' => false, 'sticky' => true]]);
    });
    // What a request reads once (modules, products section) is read again by this new request.
    app()->forgetInstance(Entitlement::class);
    app()->forgetInstance(ProductIndexLink::class);
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/menus')->assertOk()->getContent();
    expect($html)->toContain('\u0022productsTab\u0022:{\u0022note\u0022:true');
    file_put_contents($dir.'/menus-shop.html', $html);

    // The same screen while support staff are signed in for the owner: it only looks (banner, locked notes,
    // greyed changes), signed in by the same support staff member as the categories render above.
    $this->flushSession();
    $html = $this->withSession(['support_session' => [
        'staff_id' => $staff->id, 'staff_label' => 'Lê Hoàng Phúc', 'member_id' => $owner->id, 'reason' => 'Khách nhờ sửa trình đơn',
        'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null,
    ]])->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/menus')->assertOk()->getContent();
    expect($html)->toContain(__('menus.ui_support_banner'));
    file_put_contents($dir.'/menus-support.html', $html);
    $this->flushSession();
};
