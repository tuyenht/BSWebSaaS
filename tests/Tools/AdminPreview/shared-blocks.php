<?php

use App\Modules\Admin\Livewire\Blocks\Library as BlockLibrary;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Rendering\LayoutSlots;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // Khối dùng chung: three blocks in three regions, the block editor of the footer, and «Xóa» asked on it.
    $footerBlock = app(Tenancy::class)->enter(1, function (): ContentBlock {
        ContentBlock::query()->create(['key' => 'cta-khuyen-mai', 'name' => 'CTA khuyến mãi tháng 12', 'region' => 'inline']);
        ContentBlock::query()->create(['key' => 'bang-lon-san-pham', 'name' => 'Bảng lớn sản phẩm', 'region' => 'menu']);

        return ContentBlock::query()->create(['key' => 'chan-trang', 'name' => 'Chân trang chung', 'region' => 'footer', 'status' => 'published']);
    });
    foreach (['blocks' => '/admin/blocks', 'blocks-edit' => '/admin/blocks/'.$footerBlock->ulid.'/edit'] as $name => $path) {
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    $blocksPage = (string) file_get_contents($dir.'/blocks.html');
    $askBlock = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(BlockLibrary::class)
        ->call('askDelete', $footerBlock->ulid)->assertSet('confirmOpen', true)->html());
    expect($askBlock)->toContain('role="alertdialog"', __('blocks.del_title'));
    file_put_contents($dir.'/blocks-delete.html', str_replace('</body>', $askBlock.'</body>', $blocksPage));
    // «Vị trí đặt»: the footer block placed at the end of a post, the other places empty.
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => LayoutSlots::SETTING_GROUP, 'key' => LayoutSlots::SETTING_KEY],
        ['value' => ['after_post' => ['vi' => ['blocks' => [['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => strtoupper($footerBlock->ulid)]]]]]]],
    ));
    app('livewire')->flushState();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/blocks?view=places')->assertOk()->getContent();
    expect($html)->toContain('data-slot-row="after_post"');
    file_put_contents($dir.'/blocks-places.html', $html);
    // Trình đơn with a large panel built from a shared block still in draft: the row's «Khối tự dựng»
    // chip, the editor's two ways and block list, the preview box and the self-check line.
    app(Tenancy::class)->enter(1, function (): void {
        $panel = ContentBlock::query()->where('key', 'bang-lon-san-pham')->firstOrFail();
        MenuItem::query()->whereHas('translations', fn ($q) => $q->where('label', 'Về chúng tôi'))
            ->update(['meta' => json_encode(['mega' => ['type' => 'block', 'block' => $panel->ulid]])]);
    });
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/menus')->assertOk()->getContent();
    expect($html)->toContain(e(__('menus.ui_mega_kind_block')), e(__('menus.ui_blocks_open')));
    file_put_contents($dir.'/menus-block.html', $html);

    // «Khối dùng chung» in «Trình dựng» of a page (board 27): a page placing a published block, a draft
    // and a block since deleted from the library (each its own card), and what «Chèn khối dùng chung»
    // reads when it opens (the browser draws the list from it; saved next to the screens for the checks).
    $refPage = app(Tenancy::class)->enter(1, function () use ($owner): Entry {
        $contactBlock = ContentBlock::query()->create(['key' => 'thong-tin-lien-he', 'name' => 'Thông tin liên hệ', 'region' => 'inline', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $contactBlock->id, 'locale' => 'vi', 'body' => ['blocks' => []]]);
        $gone = ContentBlock::query()->create(['key' => 'khoi-da-xoa', 'name' => 'Khối đã xóa', 'region' => 'inline', 'status' => 'published']);
        $gone->delete();
        $draft = ContentBlock::query()->where('key', 'cta-khuyen-mai')->firstOrFail();
        $ref = fn (string $ulid): array => ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => strtoupper($ulid)]];
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Bảng giá dịch vụ', 'slug' => 'bang-gia-dich-vu', 'status' => 'draft', 'body' => ['blocks' => [
            ['type' => 'cta', 'props' => ['heading' => 'Nhận báo giá trong 24 giờ']],
            $ref($contactBlock->ulid), $ref($draft->ulid), $ref($gone->ulid),
        ]]]);

        return $entry;
    });
    app('livewire')->flushState();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$refPage->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-ref-card="ok"', 'data-ref-card="draft"', 'data-ref-card="gone"', 'data-ref-picker');
    file_put_contents($dir.'/editor-shared-blocks.html', $html);
    $choices = app(Tenancy::class)->enter(1, function () use ($owner, $refPage): mixed {
        $out = null;
        Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $refPage->ulid])
            ->call('sharedBlockChoices')->assertReturned(function ($value) use (&$out): bool {
                $out = $value;

                return is_array($value);
            });

        return $out;
    });
    file_put_contents($dir.'/editor-shared-blocks-choices.json', (string) json_encode($choices, JSON_UNESCAPED_UNICODE));
};
