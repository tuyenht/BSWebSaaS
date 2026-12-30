<?php

use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\BlockMediaUsage;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $withSnapshot = $preview->withSnapshot;
    $swap = $preview->swap;

    // The media library's folder column (design board 12): three folders and a sub-folder, the open one
    // with its ⋮ menu, the same folder being renamed in place, the question asked before deleting a
    // folder that holds files and one that holds a sub-folder, «Thư mục con mới» and «Chuyển thư mục…». The component is put in place of the page's own root, as for the product list.
    $mediaConfig = config('media');
    config(['media.driver' => 'cloudflare', 'media.cloudflare.base' => 'http://'.ADMIN_PREVIEW_HOST]);
    // two people uploaded them (so «Người tạo» shows) and the first product picture is used in the site's layout slots («Dùng ở 1 nơi»)
    $colleague = User::factory()->create(['name' => 'Minh Châu']);
    app(Tenancy::class)->enter(1, function () use ($owner, $colleague): void {
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
        foreach ([['Ảnh xưởng', 'anh-xuong', 4], ['Sản phẩm', 'san-pham', 2], ['Hồ sơ công ty', 'ho-so-cong-ty', 0]] as $i => [$name, $slug, $files]) {
            $folder = MediaFolder::query()->create(['name' => $name, 'slug' => $slug, 'position' => $i + 1]);
            for ($n = 1; $n <= $files; $n++) {
                $hash = hash('sha256', $slug.$n);
                $file = Media::query()->create(['collection' => 'library', 'slug' => $slug.'-'.$n, 'hash' => $hash, 'folder_id' => $folder->id,
                    'original_filename' => $slug.'-'.$n.'.jpg', 'storage_key' => 's/library/'.$slug.'-'.$n.'-'.substr($hash, 0, 12).'.jpg',
                    'mime' => 'image/jpeg', 'size' => 98_000, 'width' => 1200, 'height' => 800, 'created_by' => $n % 2 === 1 ? $owner->id : $colleague->id]);
                $setting = SiteSetting::query()->value('id');
                if ($i === 1 && $n === 1 && $setting !== null) {
                    Mediable::query()->create(['media_id' => $file->id, 'mediable_type' => 'site_setting', 'mediable_id' => $setting,
                        'collection' => BlockMediaUsage::COLLECTION]);
                }
            }
        }
        $kid = MediaFolder::query()->create(['name' => 'Bao bì', 'slug' => 'bao-bi', 'position' => 1,
            'parent_id' => MediaFolder::query()->where('slug', 'san-pham')->value('id')]);
        $hash = hash('sha256', 'bao-bi1');
        Media::query()->create(['collection' => 'library', 'slug' => 'bao-bi-1', 'hash' => $hash, 'folder_id' => $kid->id,
            'original_filename' => 'bao-bi-1.jpg', 'storage_key' => 's/library/bao-bi-1-'.substr($hash, 0, 12).'.jpg',
            'mime' => 'image/jpeg', 'size' => 98_000, 'width' => 1200, 'height' => 800]);
    });
    $this->flushSession();
    app('livewire')->flushState();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/media')->assertOk()->getContent();
    expect($html)->toContain('Ảnh xưởng', 'Hồ sơ công ty');
    file_put_contents($dir.'/media-folders.html', $html);
    // «Dung lượng đã dùng»: «Sắp đầy» at 450 of 500 MB with «Mở Thùng rác», then, with the storage switch on,
    // «Đã hết dung lượng» (the card's alert, the greyed upload button) and the upload panel's box
    $addBytes = fn (int $mb) => app(Tenancy::class)->enter(1, fn () => app(SiteCounters::class)
        ->addMany([MediaStorage::BYTES => $mb * 1048576, MediaStorage::TRASH => intdiv($mb, 10) * 1048576]));
    $addBytes(450);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/media')->assertOk()->getContent();
    expect($html)->toContain('data-lv="warn"', e(__('media.lib.st_open_trash')));
    file_put_contents($dir.'/media-storage-warn.html', $html);
    config(['media.storage_enforce' => true]);
    $addBytes(50);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/media')->assertOk()->getContent();
    expect($html)->toContain('data-lv="full"', 'id="tv-full"');
    file_put_contents($dir.'/media-storage-full.html', $html);
    $fullBox = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Library::class)->call('openUpload')));
    expect($fullBox)->toContain(e(__('media.lib.st_full_title')));
    file_put_contents($dir.'/media-storage-full-upload.html', $swap($html, $fullBox, 'app\\.modules\\.admin\\.livewire\\.media\\.library'));
    config(['media.storage_enforce' => false]);
    $addBytes(-500);
    $library = fn () => Livewire::actingAs($owner)->test(Library::class)->call('setFolder', 'anh-xuong');
    $media = 'app\\.modules\\.admin\\.livewire\\.media\\.library';
    // the same page as a list, with its «Nơi dùng» column
    $asList = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Library::class)->call('setView', 'list')));
    expect($asList)->toContain(e(__('media.lib.col_use')));
    file_put_contents($dir.'/media-list.html', $swap($html, $asList, $media));
    $open = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()));
    expect($open)->toContain("openRename('anh-xuong')");
    file_put_contents($dir.'/media-folder-open.html', $swap($html, $open, $media));
    $rename = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openRename', 'anh-xuong')));
    expect($rename)->toContain('wire:model="renameName"');
    file_put_contents($dir.'/media-folder-rename.html', $swap($html, $rename, $media));
    $ask = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('askDeleteFolder', 'anh-xuong')));
    expect($ask)->toContain('4 tệp');
    file_put_contents($dir.'/media-folder-delete.html', $swap($html, $ask, $media));
    $askKids = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('askDeleteFolder', 'san-pham')));
    expect($askKids)->toContain('1 thư mục con');
    file_put_contents($dir.'/media-subfolder-delete.html', $swap($html, $askKids, $media));
    $newKid = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openNewFolder', 'anh-xuong')));
    expect($newKid)->toContain('wire:model="newFolderParent"');
    file_put_contents($dir.'/media-subfolder-new.html', $swap($html, $newKid, $media));
    $reparent = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openReparent', 'anh-xuong')));
    expect($reparent)->toContain('wire:model.live="reparentTo"');
    file_put_contents($dir.'/media-folder-reparent.html', $swap($html, $reparent, $media));
    // «Tải ảnh lên vào đây» of a folder's menu: the upload panel on that folder, and the filters open with each choice counted
    $upInto = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('uploadInto', 'anh-xuong')));
    expect($upInto)->toContain('data-upload-folder="anh-xuong"', e(__('media.lib.up_to_folder', ['name' => 'Ảnh xưởng'])));
    file_put_contents($dir.'/media-upload-into.html', $swap($html, $upInto, $media));
    $counted = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Library::class)->set('tally', true)));
    expect($counted)->toContain('wire:model.live="formats"');
    file_put_contents($dir.'/media-filter-counts.html', $swap($html, $counted, $media));
    // someone who may delete only the files they uploaded, with one of theirs and someone else's
    // chosen: the Trash button names theirs, a line says why the other stays, and the question
    $author = User::factory()->create(['name' => 'Ngọc Anh']);
    $authorRights = PermissionRegistry::tenantRoleTemplates('corporate')['author']['permissions'];
    [$mineUlid, $theirsUlid] = app(Tenancy::class)->enter(1, function () use ($author, $authorRights): array {
        grantRole($author, 'author', $authorRights === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $authorRights);
        Media::query()->where('slug', 'anh-xuong-1')->update(['created_by' => $author->id]);

        return [(string) Media::query()->where('slug', 'anh-xuong-1')->value('ulid'), (string) Media::query()->where('slug', 'anh-xuong-2')->value('ulid')];
    });
    $author = $author->fresh() ?? $author;
    $own = fn () => Livewire::actingAs($author)->test(Library::class)->call('setFolder', 'anh-xuong')->call('togglePick', $mineUlid)->call('togglePick', $theirsUlid);
    $ownBulk = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($own()));
    expect($ownBulk)->toContain('Chuyển 1 tệp của bạn vào Thùng rác');
    file_put_contents($dir.'/media-trash-own.html', $swap($html, $ownBulk, $media));
    $ownAsk = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($own()->call('trashPicked')));
    expect($ownAsk)->toContain('giữ nguyên');
    file_put_contents($dir.'/media-trash-own-ask.html', $swap($html, $ownAsk, $media));
    // the file detail drawer: a picture with its Vietnamese description and an English one still
    // missing, used as the cover of a post with a long title («Đang dùng ở» with a row that wraps),
    // and a file in the Trash with «Khôi phục» and its days left
    [$liveUlid, $trashUlid] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        Media::query()->where('slug', 'anh-xuong-3')->update(['alt' => json_encode(['vi' => 'Máy phay CNC 5 trục đang gia công khuôn nhôm']),
            'title' => json_encode(['vi' => 'Máy phay CNC 5 trục'])]);
        $covered = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id,
            'cover_media_id' => Media::query()->where('slug', 'anh-xuong-3')->value('id'), 'meta' => []]);
        $covered->translations()->create(['locale' => 'vi', 'title' => 'Lắp đặt dây chuyền gia công CNC cho nhà máy số 3 tại Khu công nghiệp Quang Minh, Mê Linh',
            'slug' => 'lap-dat-day-chuyen-cnc-nha-may-so-3', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $gone = Media::query()->where('slug', 'anh-xuong-4')->firstOrFail();
        $gone->delete();

        return [(string) Media::query()->where('slug', 'anh-xuong-3')->value('ulid'), $gone->ulid];
    });
    $detail = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openDetail', $liveUlid)));
    expect($detail)->toContain('data-bs-lazy="bsMediaDrawer"', 'wire:model="detailAlt.en"', 'Lắp đặt dây chuyền gia công CNC');
    file_put_contents($dir.'/media-detail.html', $swap($html, $detail, $media));
    // the same with «Dịch» on (the month's words and the button), and locked on a plan without AI words
    $aiKey = config('ai.providers.anthropic.key');
    config(['ai.providers.anthropic.key' => 'preview-only-not-a-key']);
    $aiOn = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openDetail', $liveUlid)));
    expect($aiOn)->toContain('data-ai-quota', 'data-ai-translate');
    file_put_contents($dir.'/media-detail-ai.html', $swap($html, $aiOn, $media));
    $aiWords = config('bs-ai.words_monthly');
    $upsellWas = app(UpgradeInvitation::class)->isOn();
    config(['bs-ai.words_monthly' => 0]);
    app(UpgradeInvitation::class)->set(true);
    $aiLocked = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($library()->call('openDetail', $liveUlid)));
    expect($aiLocked)->toContain('data-ai-locked', 'data-plan-lock-cta');
    file_put_contents($dir.'/media-detail-ai-lock.html', $swap($html, $aiLocked, $media));
    app(UpgradeInvitation::class)->set($upsellWas);
    config(['ai.providers.anthropic.key' => $aiKey, 'bs-ai.words_monthly' => $aiWords]);
    $trashed = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Library::class)
        ->call('setFolder', '~trash')->call('openDetail', $trashUlid)));
    expect($trashed)->toContain('wire:click="restoreDetail"');
    file_put_contents($dir.'/media-detail-trash.html', $swap($html, $trashed, $media));
    config(['media' => $mediaConfig]);
};
