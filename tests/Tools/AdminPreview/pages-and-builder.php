<?php

use App\Modules\Admin\Support\Builder\BuilderClipboard;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Cache;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // The Trang list as a page tree three levels deep (each row with its grip and the move items), and
    // the same list searched, where a drag and «Chuyển lên / xuống» are locked with their reason.
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $under = function (?Entry $parent, string $title, string $slug, int $position) use ($owner): Entry {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'author_id' => $owner->id, 'parent_id' => $parent?->id, 'position' => $position]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);

            return $entry;
        };
        $services = $under(null, 'Dịch vụ', 'dich-vu', 1);
        $cnc = $under($services, 'Gia công CNC', 'gia-cong-cnc', 0);
        $under($cnc, 'Phay CNC 5 trục', 'phay-cnc-5-truc', 0);
        $under($cnc, 'Tiện CNC', 'tien-cnc', 1);
        $under($services, 'Xử lý bề mặt', 'xu-ly-be-mat', 1);
        $under(Entry::query()->whereHas('translations', fn ($q) => $q->where('slug', 'gioi-thieu'))->first(), 'Đội ngũ', 'doi-ngu', 0);
    });
    foreach (['list-tree' => '/admin/content', 'list-tree-search' => '/admin/content?q=CNC'] as $name => $path) {
        app('livewire')->flushState();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }

    // The page editor with blocks carrying looks, so the "Trình bày" panel under each block shows its
    // chosen, joined and split states; its buttons show "Khi bấm nút" with an older address sorted
    // into a kind, a new button searching for its page, an unsafe link's problem and a call.
    $page = app(Tenancy::class)->enter(1, function () use ($owner): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Dịch vụ', 'slug' => 'dich-vu', 'status' => 'draft', 'body' => ['blocks' => [
            ['type' => 'hero', 'props' => ['heading' => 'Gia công cơ khí chính xác', 'motion' => 'fade', 'cta_label' => 'Nhận báo giá', 'cta_url' => '#nang-luc', 'cta2_label' => 'Xem dịch vụ']],
            ['type' => 'cta', 'props' => ['heading' => 'Liên hệ', 'button_label' => 'Gửi yêu cầu', 'button_url_do' => ['k' => 'url', 'url' => 'javascript:alert(1)', 'blank' => true]]],
            ['type' => 'quick_links', 'props' => ['items' => [['icon' => 'phone', 'label' => 'Gọi ngay', 'url_do' => ['k' => 'tel', 'phone' => '0915 668 383']]]]],
            ['type' => 'richtext', 'props' => ['heading' => 'Năng lực', 'scheme' => 'brand', 'bg' => 'scheme', 'spacing_top' => 'l', 'spacing_bottom' => 'l', 'corner' => 'soft', 'anchor_id' => 'nang-luc']],
            ['type' => 'richtext', 'props' => ['heading' => 'Quy trình', 'scheme' => 'brand', 'bg' => 'scheme', 'spacing_top' => 's', 'spacing_bottom' => 'xl', 'motion' => 'rise']],
            // two formatted-text blocks, so the builder's «Soạn thảo» view draws its cards
            ['type' => 'richtext_html', 'props' => ['html' => '<p>Chúng tôi gia công <strong>chính xác</strong> theo bản vẽ của khách.</p>']],
            ['type' => 'richtext_html', 'props' => ['html' => '<ul><li>Phay CNC 5 trục</li><li>Tiện CNC</li></ul>']],
        ]]]);

        return $entry;
    });
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$page->ulid.'/edit')->assertOk()->getContent();
    file_put_contents($dir.'/editor.html', $html);
    // «Trình dựng» over the same page (board 27): its layer is drawn with the editor and opened by its own
    // script, so axe reads it in the editor's screen; beside it the frame's page for those blocks, which
    // scripts/admin/builder-check.mjs answers the frame's form with (the static copy has no back end).
    expect($html)->toContain('data-pb-host', 'aria-labelledby="pb-h1"', 'data-pb-open', 'data-ref-open="rail"');
    // (the unsafe link the editor shows a problem for would be refused, as a save refuses it: a safe one here)
    $pageBlocks = app(Tenancy::class)->enter(1, fn (): array => $page->translations()->where('locale', 'vi')->firstOrFail()->body['blocks']);
    $pageBlocks[1]['props']['button_url_do'] = ['k' => 'url', 'url' => 'https://example.com/lien-he', 'blank' => true];
    $frame = $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$page->ulid.'/builder-preview', [
        'locale' => 'vi', 'title' => 'Dịch vụ', 'blocks' => json_encode($pageBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
    ])->assertOk()->getContent();
    expect($frame)->toContain('data-pb-i="4"', 'name="bs-pb"');
    file_put_contents($dir.'/editor-builder-frame.html', $frame);
    // pages of 20 and 100 blocks (the most a page takes), each with its frame's page: builder-check
    // measures each press's first answer on screen with them
    foreach ([20, 100] as $many) {
        $long = app(Tenancy::class)->enter(1, function () use ($owner, $many): Entry {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
            $blocks = array_map(fn (int $k): array => ['type' => $k % 2 === 0 ? 'richtext' : 'cta', 'props' => ['heading' => 'Khối số '.($k + 1)]], range(0, $many - 1));
            $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang '.$many.' khối', 'slug' => 'trang-'.$many.'-khoi', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

            return $entry;
        });
        app('livewire')->flushState();
        $longHtml = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$long->ulid.'/edit')->assertOk()->getContent();
        expect($longHtml)->toContain('data-pb-pick="'.($many - 1).'"');
        file_put_contents($dir.'/editor-'.$many.'.html', $longHtml);
        $longBlocks = app(Tenancy::class)->enter(1, fn (): array => $long->translations()->where('locale', 'vi')->firstOrFail()->body['blocks']);
        $longFrame = $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$long->ulid.'/builder-preview', [
            'locale' => 'vi', 'title' => 'Trang '.$many.' khối', 'blocks' => json_encode($longBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
        ])->assertOk()->getContent();
        expect($longFrame)->toContain('data-pb-i="'.($many - 1).'"');
        file_put_contents($dir.'/editor-builder-frame-'.$long->ulid.'.html', $longFrame);
        if ($many === 20) {
            // a page whose blocks hold no formatted text, the builder open: «Soạn thảo» from the bar shows «Chưa
            // có nội dung văn bản» (scripts: browser checks)
            $wordless = app(Tenancy::class)->enter(1, function () use ($owner): Entry {
                $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
                $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang không có đoạn văn', 'slug' => 'trang-khong-co-doan-van', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]]]]);

                return $entry;
            });
            app('livewire')->flushState();
            $empty = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$wordless->ulid.'/edit?builder=1')->assertOk()->getContent();
            expect($empty)->toContain('data-pb-tab="prose"', e(__('entries.pb.pv_empty_title')))->not->toContain('data-pv-card');
            file_put_contents($dir.'/editor-prose-empty.html', $empty);
        }
    }
    // words typed on the page itself (board 27, .pb3-ie): one-line and several-line texts, a question, the same
    // words twice in a list, cards the website fills by itself from one category, and words the theme says for
    // a plan with no price, which an undrawn button's label repeats; the builder open, so its forms are drawn
    // (scripts/admin/builder-check.mjs)
    [$typeCategory, $typePost] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin xưởng', 'slug' => 'tin-xuong-go-chu']);
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'author_id' => $owner->id, 'published_at' => now()->subDay()]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Máy mới về xưởng', 'slug' => 'may-moi-ve-xuong-go-chu', 'status' => 'published', 'body' => ['blocks' => []]]);
        $post->taxonomies()->attach($category->id, ['position' => 0, 'site_id' => 1]);

        return [$category->fresh() ?? $category, $post];
    });
    $typeBlocks = [
        ['type' => 'hero', 'props' => ['heading' => 'Gia công cơ khí chính xác', 'subheading' => 'Giao đúng hẹn', 'cta_label' => 'Nhận báo giá', 'cta_url' => '#a']],
        ['type' => 'features', 'props' => ['heading' => 'Năng lực', 'items' => [
            ['title' => 'Xem thêm', 'text' => "Phay CNC\nTiện CNC"], ['title' => 'Xem thêm', 'text' => 'Hàn TIG'],
        ]]],
        ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Bao lâu có báo giá?', 'a' => 'Trong ngày.']]]],
        ['type' => 'entry_grid', 'props' => ['heading' => 'Bài mới', 'variant' => 'news-cards', 'taxonomy_key' => $typeCategory->ulid]],
        ['type' => 'pricing', 'props' => ['heading' => 'Bảng giá', 'plans' => [
            ['name' => 'Gói lẻ', 'cta_label' => (string) __('storefront.pricing_contact')], ['name' => 'Gói lô', 'price' => 500000, 'unit' => 'lô'],
        ]]],
    ];
    $typed = app(Tenancy::class)->enter(1, function () use ($owner, $typeBlocks): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Gõ trên trang', 'slug' => 'go-tren-trang', 'status' => 'draft', 'body' => ['blocks' => $typeBlocks]]);

        return $entry;
    });

    // an «about us» page with the builder open, so the right panel's forms and the rows of «Bố cục» are drawn
    // as a member has them: a page band without a photo, figures drawn over it, texts, two lists, a call; the
    // website's contact buttons and phone bar are on, which the frame leaves out. builder-check measures both
    // panels and the frame on it
    $aboutBlocks = [
        ['type' => 'page_header', 'props' => ['title' => 'Giới thiệu công ty', 'subtitle' => 'Thiết kế, chế tạo đồ gá, khuôn mẫu và gia công CNC tại Hà Nội từ năm 2019']],
        ['type' => 'stats', 'props' => ['variant' => 'floating', 'items' => [
            ['kind' => 'years', 'value' => 2019, 'suffix' => '+', 'label' => 'Năm kinh nghiệm'],
            ['kind' => 'number', 'value' => 3, 'suffix' => '', 'label' => 'Nhà máy sản xuất'],
            ['kind' => 'number', 'value' => 7300, 'suffix' => 'm²', 'label' => 'Diện tích nhà xưởng'],
            ['kind' => 'number', 'value' => 120, 'suffix' => '+', 'label' => 'Kỹ sư & công nhân'],
        ]]],
        ['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'paragraphs' => ['Xưởng cơ khí chính xác phục vụ các nhà máy phía Bắc.', 'Mỗi chi tiết được kiểm tra trước khi giao.']]],
        ['type' => 'features', 'props' => ['heading' => 'Tầm nhìn và sứ mệnh', 'items' => [['title' => 'Tầm nhìn', 'text' => 'Đơn vị gia công chính xác hàng đầu.'], ['title' => 'Sứ mệnh', 'text' => 'Giao đúng hẹn, đúng bản vẽ.']]]],
        ['type' => 'features', 'props' => ['heading' => 'Giá trị cốt lõi', 'variant' => 'icon-cards', 'items' => [['title' => 'Chính xác', 'text' => 'Dung sai nhỏ.', 'icon' => 'check'], ['title' => 'Tận tâm', 'text' => 'Đồng hành cùng khách.', 'icon' => 'check']]]],
        ['type' => 'about', 'props' => ['heading' => 'Nhà máy', 'variant' => 'showcase', 'paragraphs' => ['Ba nhà xưởng với máy phay 5 trục.']]],
        ['type' => 'about', 'props' => ['heading' => 'Thư ngỏ', 'variant' => 'letter', 'paragraphs' => ['Cảm ơn quý khách đã tin tưởng.']]],
        ['type' => 'cta', 'props' => ['heading' => 'Cần báo giá?', 'text' => 'Gửi bản vẽ, nhận báo giá trong ngày.', 'button_label' => 'Gửi yêu cầu', 'button_url_do' => ['k' => 'url', 'url' => 'https://example.com/lien-he', 'blank' => true]]],
    ];
    $about = app(Tenancy::class)->enter(1, function () use ($owner, $aboutBlocks): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu-xuong', 'status' => 'draft', 'body' => ['blocks' => $aboutBlocks]]);

        return $entry;
    });
    app('livewire')->flushState();
    $typeHtml = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$typed->ulid.'/edit?builder=1')->assertOk()->getContent();
    expect($typeHtml)->toContain('data-pb-forms="1"', 'data-pb-pop-source');
    file_put_contents($dir.'/editor-type.html', $typeHtml);
    app('livewire')->flushState();
    $typeFrame = $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$typed->ulid.'/builder-preview', [
        'locale' => 'vi', 'title' => 'Gõ trên trang', 'blocks' => json_encode($typeBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
    ])->assertOk()->getContent();
    expect($typeFrame)->toContain('data-pb-i="4"', 'Bao lâu có báo giá?')
        // the list has a card to press
        ->toMatch('/data-pb-i="3".*<li>.*Máy mới về xưởng.*data-pb-i="4"/s');
    file_put_contents($dir.'/editor-builder-frame-'.$typed->ulid.'.html', $typeFrame);
    // a page of blocks with something to add on the page itself: banners with no picture and no second button, a
    // slider, places for a picture with none in them, plans with room for more lines, a block hidden from visitors
    $addBlocks = [
        ['type' => 'hero', 'props' => ['heading' => 'Gia công cơ khí chính xác', 'subheading' => 'Giao đúng hẹn', 'cta_label' => 'Nhận báo giá', 'cta_url' => '/bao-gia']],
        ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Máy phay 5 trục', 'subheading' => 'Dung sai nhỏ'], ['heading' => 'Tiện CNC', 'cta_label' => 'Xem máy', 'cta_url' => '/may']]]],
        ['type' => 'page_header', 'props' => ['title' => 'Giới thiệu công ty', 'subtitle' => 'Thiết kế, chế tạo đồ gá và gia công CNC']],
        ['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'paragraphs' => ['Xưởng cơ khí chính xác phục vụ các nhà máy phía Bắc.']]],
        ['type' => 'team', 'props' => ['heading' => 'Đội ngũ', 'members' => [['name' => 'Nguyễn Lan', 'role' => 'Kỹ sư'], ['name' => 'Trần Minh', 'role' => 'Quản đốc']]]],
        ['type' => 'testimonial', 'props' => ['heading' => 'Khách nói', 'items' => [['quote' => 'Giao đúng hẹn, đúng bản vẽ.', 'name' => 'Anh Hải']]]],
        ['type' => 'pricing', 'props' => ['heading' => 'Bảng giá', 'plans' => [
            ['name' => 'Gói lẻ', 'features' => "Một chi tiết\nBáo giá trong ngày", 'cta_label' => 'Chọn gói', 'cta_url' => '/lien-he'], ['name' => 'Gói lô', 'price' => 500000],
        ]]],
        ['type' => 'hero', 'disabled' => true, 'props' => ['heading' => 'Băng đang ẩn']],
    ];
    $adds = app(Tenancy::class)->enter(1, function () use ($owner, $addBlocks): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Thêm trên trang', 'slug' => 'them-tren-trang', 'status' => 'draft', 'body' => ['blocks' => $addBlocks]]);

        return $entry;
    });
    app('livewire')->flushState();
    file_put_contents($dir.'/editor-add.html', $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$adds->ulid.'/edit?builder=1')->assertOk()->getContent());
    app('livewire')->flushState();
    file_put_contents($dir.'/editor-builder-frame-'.$adds->ulid.'.html', $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$adds->ulid.'/builder-preview', [
        'locale' => 'vi', 'title' => 'Thêm trên trang', 'blocks' => json_encode($addBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
    ])->assertOk()->getContent());
    // the post and its category are for these two screens only
    app(Tenancy::class)->enter(1, function () use ($typeCategory, $typePost): void {
        $typePost->taxonomies()->detach();
        $typePost->forceDelete();
        $typeCategory->delete();
    });

    $aboutHtml = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$about->ulid.'/edit?builder=1')->assertOk()->getContent();
    expect($aboutHtml)->toContain('data-pb-pick="7"', 'id="pb-sel-7"', 'block-look__schemes');
    file_put_contents($dir.'/editor-builder-panel.html', $aboutHtml);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'floating_contact'], ['value' => [
        'theme' => 'horizontal', 'layout' => 'combo', 'enabled' => true, 'position' => 'right', 'offset_x' => 20, 'offset_y' => 24,
        'channels' => [['key' => 'phone', 'on' => true, 'value' => '0912345678'], ['key' => 'zalo', 'on' => true, 'value' => '0912345678']],
    ]]));
    $aboutFrame = $this->actingAs($owner)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$about->ulid.'/builder-preview', [
        'locale' => 'vi', 'title' => 'Giới thiệu', 'blocks' => json_encode($aboutBlocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'nonce' => str_repeat('0', 32),
    ])->assertOk()->getContent();
    expect($aboutFrame)->toContain('data-pb-i="7"', 'sf-stats--floating', 'class="sf-preview"', 'data-fc-root', 'sf-fc-bar', 'class="site-header"');
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'floating_contact')->first()?->delete());
    file_put_contents($dir.'/editor-builder-frame-'.$about->ulid.'.html', $aboutFrame);
    // «Dán khối đã sao chép» (board 27): the same page while the member has a block copied (kept on the
    // server), drawn with the builder open so each block's «Sao chép khối» is there too; builder-check
    // presses them and drags rows on this screen
    $this->actingAs($owner);
    app(Tenancy::class)->enter(1, fn (): bool => app(BuilderClipboard::class)->putBlock(['type' => 'cta', 'props' => ['heading' => 'Liên hệ báo giá']], (string) __('entries.block.cta')));
    app('livewire')->flushState();
    $clipHtml = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$page->ulid.'/edit?builder=1')->assertOk()->getContent();
    expect($clipHtml)->toContain('data-pb-paste', 'data-pb-copy="0"', 'x-sort:item="\'4\'"', 'data-drop="'.e(__('entries.pb.drop_here')).'"');
    file_put_contents($dir.'/editor-clip.html', $clipHtml);
    app(Tenancy::class)->enter(1, fn (): bool => Cache::forget((string) app(BuilderClipboard::class)->key(BuilderClipboard::BLOCK)));
    // «Mẫu trang dựng sẵn» (board 27): the template dialog is drawn while the builder is open; its markup,
    // taken from the open builder, goes into the editor screen so axe reads the dialog on its own.
    app('livewire')->flushState();
    $open = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$page->ulid.'/edit?builder=1')->assertOk()->getContent();
    // the same page with the builder open: «Soạn thảo»'s cards are drawn only then (scripts: browser checks)
    file_put_contents($dir.'/editor-prose.html', $open);
    $openDoc = HTMLDocument::createFromString($open, LIBXML_NOERROR);
    // the paths the repeated icons of that answer point at (CompactListHtml) go with each part taken from it
    preg_match_all('/<svg\b[^>]*wire:key="lmi-[^"]*"[^>]*>.*?<\/svg>/s', (string) $open, $iconPaths);
    $iconPaths = implode('', $iconPaths[0]);
    expect($iconPaths)->toContain('id="lmi-');
    $picker = $openDoc->querySelector('[data-tpl-picker]');
    expect($picker)->not->toBeNull()
        ->and($html)->toContain('data-tpl-open');
    file_put_contents($dir.'/editor-templates.html', str_replace('</body>', $openDoc->saveHtml($picker).$iconPaths.'</body>', $html));
    // the question a template asks on a page that has blocks (board 27), on its own, its words filled
    // as the dialog's script fills them from the editor's numbers (here: the page's blocks, a nine-block template)
    $ask = $openDoc->querySelector('[data-tpl-picker] [data-tpl-ask]');
    expect($ask)->not->toBeNull()
        ->and($openDoc->saveHtml($ask))->toContain('role="alertdialog"', 'data-tpl-append', e(__('entries.tpl.ask_append')));
    $askWords = [':name' => 'Trang chủ', ':page' => 'Dịch vụ', ':n' => (string) count($pageBlocks), ':m' => '9'];
    $ask->querySelector('h2')->textContent = strtr(__('entries.tpl.ask_title'), $askWords);
    $ask->querySelector('[x-text="ask ? ask.text : \'\'"]')->textContent = strtr(__('entries.tpl.ask_text'), $askWords);
    foreach ($ask->querySelectorAll('[role="alertdialog"] button span[x-text]') as $askOk) {
        $askOk->textContent = strtr(__('entries.tpl.ask_replace'), $askWords);
    }
    file_put_contents($dir.'/editor-templates-ask.html', str_replace('</body>', $openDoc->saveHtml($ask).$iconPaths.'</body>', $html));
    // «Chọn khối để chèn» (board 27), opened from the frame's «Chèn khối vào đây»: the same way.
    $insert = $openDoc->querySelector('[data-ins-picker]');
    expect($insert)->not->toBeNull()
        ->and($openDoc->saveHtml($insert))->toContain('data-ins-type="hero"', 'data-ins-preset=', e(__('entries.ins.empty')));
    file_put_contents($dir.'/editor-insert.html', str_replace('</body>', $openDoc->saveHtml($insert).$iconPaths.'</body>', $html));
    // «Kiểm tra trước khi đăng» atop «Bố cục» (board 27): drawn while the builder is open, in a pane its own
    // script shows; the same way, so axe reads its items and the count on the tab.
    $preflight = $openDoc->querySelector('.pb-pf');
    $badge = $openDoc->querySelector('.pb-pf-badge');
    expect($preflight)->not->toBeNull()
        ->and($badge)->not->toBeNull()
        ->and($openDoc->saveHtml($preflight))->toContain('data-pf-item=');
    file_put_contents($dir.'/editor-preflight.html', str_replace('</body>', '<div class="w-[340px] p-3">'.$openDoc->saveHtml($preflight).'<p>'.$openDoc->saveHtml($badge).'</p></div>'.$iconPaths.'</body>', $html));
};
