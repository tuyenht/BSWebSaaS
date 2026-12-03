<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\Settings\SetBrandImages;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Actions\PurgeMedia;
use App\Modules\Media\Actions\TrashMedia;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Media\Support\BrandImageNotDeletable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\BrandMediaIds;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * A website's brand images (logo, logo on a dark background, favicon, share image) are only ever
 * replaced, never deleted: whoever asks, even with media.delete.any or media.purge, a file the
 * website's profile names stays out of the Trash and out of every purge (the library, the editors'
 * picker, the nightly purge), and the model refuses it as the last line. Other files of the same
 * choice still go. Once another image takes its place it is an ordinary file again.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    app()->setLocale('vi');
});

/**
 * A member of $site with the given rights (the media screens need media.view).
 *
 * @param  list<string>  $rights
 */
function bkUser(array $rights, int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'brand-test', array_merge(['media.view'], $rights)));

    return $user->fresh() ?? $user;
}

/** A shipped role's rights, as a member of $site gets them. */
function bkRole(string $role, int $site = 1): User
{
    $spec = PermissionRegistry::tenantRoleTemplates('corporate')[$role]['permissions'];

    return bkUser($spec === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $spec, $site);
}

function bkFile(int $site, string $name): Media
{
    return app(Tenancy::class)->enter($site, fn () => Media::query()->create([
        'collection' => 'library', 'slug' => pathinfo($name, PATHINFO_FILENAME), 'hash' => hash('sha256', $site.$name),
        'storage_key' => "s{$site}/library/{$name}", 'disk' => 'r2', 'original_filename' => $name,
        'mime' => 'image/png', 'size' => 2048,
    ]));
}

/** @param  array<string, int|null>  $columns  profile column → media id */
function bkBrand(int $site, array $columns): void
{
    app(Tenancy::class)->enter($site, function () use ($columns): void {
        $profile = SiteProfile::query()->firstOrNew();
        $profile->fill($columns)->save();
    });
}

/** A file put in the Trash $days ago by a road older than this rule (the database itself). */
function bkTrashedLongAgo(Media $file, int $days = 1): void
{
    DB::connection('pgsql_admin')->table('media')->where('id', $file->id)->update(['deleted_at' => now()->subDays($days)]);
}

/** @return list<string> the website's trashed files, sorted. Call inside the site. */
function bkTrashed(): array
{
    return Media::onlyTrashed()->pluck('original_filename')->map(fn ($n): string => (string) $n)->sort()->values()->all();
}

/** @return list<string> every file of the website still there (in the Trash or not), sorted. Call inside the site. */
function bkAll(): array
{
    return Media::withTrashed()->pluck('original_filename')->map(fn ($n): string => (string) $n)->sort()->values()->all();
}

it('keeps the brand images out of a bulk Trash move by «any», says why, and still sends the other files', function (): void {
    $editor = bkRole('editor');
    $logo = bkFile(1, 'logo.png');
    $favicon = bkFile(1, 'favicon.png');
    $plain = bkFile(1, 'anh-thuong.png');
    bkBrand(1, ['logo_media_id' => $logo->id, 'favicon_media_id' => $favicon->id]);

    app(Tenancy::class)->enter(1, function () use ($editor, $logo, $favicon, $plain): void {
        $page = Livewire::actingAs($editor)->test(Library::class)
            ->call('togglePick', $logo->ulid)->call('togglePick', $favicon->ulid)->call('togglePick', $plain->ulid)
            ->call('trashPicked')
            ->assertSet('askTrashOpen', true)
            ->assertSet('trashKept', 2)
            ->assertSet('trashKeptBrand', 2)
            ->assertSet('trashGo', 1)
            ->assertSee('Chuyển 1 tệp của bạn vào Thùng rác?')
            ->assertSee('2 tệp là logo, biểu tượng trang hoặc ảnh khi chia sẻ của website — những ảnh này chỉ thay được, không xóa được, nên giữ nguyên.')
            ->assertDontSee('của người khác hoặc đang dùng ở nơi khác — giữ nguyên.');
        $page->call('confirmTrash')->assertSet('toast', 'Đã chuyển 1 tệp vào Thùng rác.');

        expect(bkTrashed())->toBe(['anh-thuong.png']);
    });
});

it('refuses a single brand image by «any» from the drawer, with a plain reason, and a forged confirm moves nothing', function (): void {
    $editor = bkRole('editor');
    $share = bkFile(1, 'anh-chia-se.png');
    bkBrand(1, ['og_image_media_id' => $share->id]);

    app(Tenancy::class)->enter(1, function () use ($editor, $share): void {
        Livewire::actingAs($editor)->test(Library::class)
            ->call('openPickerDetail', $share->ulid)
            ->call('trashDetail')
            ->assertSet('askTrashOpen', false)
            ->assertSet('toastTone', 'error')
            ->assertSet('toast', 'Tệp đã chọn là logo, biểu tượng trang hoặc ảnh khi chia sẻ của website — chỉ thay được, không xóa được. Muốn xóa, hãy chọn ảnh khác cho chỗ đó trước.')
            // the page's question skipped: the server still keeps it
            ->set('picked', [$share->ulid])->call('confirmTrash');

        expect(bkTrashed())->toBe([]);
    });
});

it('keeps the brand images out of the editors\' picker Trash move, and sends the rest', function (): void {
    $user = bkUser(['catalog.view', 'catalog.manage', 'media.delete.any']);
    $dark = bkFile(1, 'logo-nen-toi.png');
    $plain = bkFile(1, 'anh-thuong.png');
    bkBrand(1, ['logo_dark_media_id' => $dark->id]);

    app(Tenancy::class)->enter(1, function () use ($user, $dark, $plain): void {
        Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->set('pickerSelected', [$dark->id, $plain->id])->call('pickerBulkDelete');

        expect(bkTrashed())->toBe(['anh-thuong.png']);
    });
});

it('never purges a brand image left in the Trash, from the library, the picker or the nightly purge, and purges the rest', function (): void {
    $admin = bkUser(['catalog.view', 'catalog.manage', 'media.delete.any', 'media.purge']);
    $logo = bkFile(1, 'logo.png');
    bkBrand(1, ['logo_media_id' => $logo->id]);
    bkTrashedLongAgo($logo, 40); // trashed before brand images were kept out of the Trash
    $files = [];
    foreach (['a', 'b', 'c', 'd', 'e'] as $n) {
        $files[$n] = bkFile(1, "anh-{$n}.png");
        bkTrashedLongAgo($files[$n], 40);
    }

    app(Tenancy::class)->enter(1, function () use ($admin, $logo, $files): void {
        // the library, chosen files: the logo stays, the other goes, and the message counts only it
        Livewire::actingAs($admin)->test(Library::class)->call('setFolder', '~trash')
            ->call('togglePick', $logo->ulid)->call('togglePick', $files['a']->ulid)
            ->call('askPurge')->call('confirmPurge')
            ->assertSet('toast', fn (string $t): bool => str_starts_with($t, 'Đã xóa vĩnh viễn 1 tệp'));
        expect(bkAll())->not->toContain('anh-a.png')->toContain('logo.png');

        // the library, the whole Trash
        Livewire::actingAs($admin)->test(Library::class)->call('setFolder', '~trash')
            ->call('askPurge', true)->call('confirmPurge');
        expect(bkAll())->toBe(['logo.png']);
    });

    foreach (['f', 'g'] as $n) {
        $files[$n] = bkFile(1, "anh-{$n}.png");
        bkTrashedLongAgo($files[$n], 40);
    }
    app(Tenancy::class)->enter(1, function () use ($admin, $logo, $files): void {
        // the picker, chosen files, then the whole Trash
        $picker = Livewire::actingAs($admin)->test(Editor::class)->call('openImagePicker', 'gallery')->call('openPickerTrash')
            ->set('pickerSelected', [$logo->id, $files['f']->id])->call('purgePickerSelection');
        expect(bkAll())->toBe(['anh-g.png', 'logo.png']);
        $picker->call('emptyPickerTrash');
        expect(bkAll())->toBe(['logo.png']);
    });

    // the nightly purge of files past the retention
    $old = bkFile(1, 'anh-cu.png');
    bkTrashedLongAgo($old, 40);
    $this->artisan('media:purge-trash')->assertSuccessful();
    app(Tenancy::class)->enter(1, fn () => expect(bkAll())->toBe(['logo.png'])->and(bkTrashed())->toBe(['logo.png']));
});

it('keeps a brand image in TrashMedia and PurgeMedia whatever rows a caller hands them', function (): void {
    $logo = bkFile(1, 'logo.png');
    $favicon = bkFile(1, 'favicon.png');
    $plain = bkFile(1, 'anh-thuong.png');
    $binned = bkFile(1, 'da-xoa.png');
    bkBrand(1, ['logo_media_id' => $logo->id, 'favicon_media_id' => $favicon->id]);
    bkTrashedLongAgo($favicon);
    bkTrashedLongAgo($binned);

    app(Tenancy::class)->enter(1, function () use ($logo, $plain, $favicon, $binned): void {
        $gone = app(TrashMedia::class)->trash(Media::query()->whereKey([$logo->id, $plain->id])->get());
        expect($gone->pluck('original_filename')->all())->toBe(['anh-thuong.png'])
            ->and(Media::query()->whereKey($logo->id)->exists())->toBeTrue();

        $purged = app(PurgeMedia::class)->purge(Media::onlyTrashed()->whereKey([$favicon->id, $binned->id])->get());
        expect($purged['files'])->toBe(1)
            ->and(bkAll())->toBe(['anh-thuong.png', 'favicon.png', 'logo.png']);
    });
});

it('refuses a brand image at the model, to the Trash or for good, before anything changes', function (): void {
    $logo = bkFile(1, 'logo.png');
    $share = bkFile(1, 'anh-chia-se.png');
    bkBrand(1, ['logo_media_id' => $logo->id, 'og_image_media_id' => $share->id]);
    bkTrashedLongAgo($share);
    app(Tenancy::class)->enter(1, fn () => Mediable::query()->create([
        'media_id' => $share->id, 'mediable_type' => 'content_block', 'mediable_id' => 999_999, 'collection' => 'content',
    ]));

    app(Tenancy::class)->enter(1, function () use ($logo, $share): void {
        expect(fn () => Media::query()->findOrFail($logo->id)->delete())->toThrow(BrandImageNotDeletable::class)
            ->and(fn () => DB::transaction(fn () => Media::onlyTrashed()->findOrFail($share->id)->forceDelete()))->toThrow(BrandImageNotDeletable::class)
            ->and(Media::query()->whereKey($logo->id)->exists())->toBeTrue()
            ->and(Media::onlyTrashed()->whereKey($share->id)->exists())->toBeTrue()
            ->and(Mediable::query()->where('media_id', $share->id)->exists())->toBeTrue(); // its attachments untouched
    });
});

it('lets a file go once another image replaces it as the logo', function (): void {
    $admin = bkUser(['media.delete.any', 'media.purge', 'settings.manage']);
    $old = bkFile(1, 'logo-cu.png');
    $new = bkFile(1, 'logo-moi.png');

    app(Tenancy::class)->enter(1, function () use ($admin, $old, $new): void {
        $this->actingAs($admin);
        app(SetBrandImages::class)->handle(['logo' => $old->storage_key]);
        Livewire::actingAs($admin)->test(Library::class)->set('picked', [$old->ulid])->call('confirmTrash');
        expect(bkTrashed())->toBe([]);

        app(SetBrandImages::class)->handle(['logo' => $new->storage_key]);
        Livewire::actingAs($admin)->test(Library::class)
            ->call('togglePick', $old->ulid)->call('trashPicked') // nothing to ask: it goes at once
            ->assertSet('askTrashOpen', false)
            ->assertSet('toast', 'Đã chuyển 1 tệp vào Thùng rác.');
        expect(bkTrashed())->toBe(['logo-cu.png']);

        Livewire::actingAs($admin)->test(Library::class)->call('setFolder', '~trash')
            ->call('askPurge', true)->call('confirmPurge');
        expect(bkAll())->toBe(['logo-moi.png']);
    });
});

it('reads only the current website\'s profile: another website\'s brand images protect nothing here, and stay out of reach', function (): void {
    $logo1 = bkFile(1, 'logo-1.png');
    $plain1 = bkFile(1, 'anh-1.png');
    $logo2 = bkFile(2, 'logo-2.png');
    bkBrand(1, ['logo_media_id' => $logo1->id]);
    bkBrand(2, ['logo_media_id' => $logo2->id]);

    app(Tenancy::class)->enter(1, fn () => expect(BrandMediaIds::among([$logo1->id, $logo2->id, $plain1->id]))->toBe([$logo1->id])
        ->and(BrandMediaIds::query()->pluck('logo_media_id')->all())->toBe([$logo1->id]));
    app(Tenancy::class)->enter(2, fn () => expect(BrandMediaIds::among([$logo1->id, $logo2->id]))->toBe([$logo2->id]));

    // a «any» member of site 2 reaches neither site 1's logo nor its other files
    $editor2 = bkRole('editor', 2);
    app(Tenancy::class)->enter(2, function () use ($editor2, $logo1, $plain1): void {
        Livewire::actingAs($editor2)->test(Library::class)->set('picked', [$logo1->ulid, $plain1->ulid])->call('confirmTrash');
    });
    app(Tenancy::class)->enter(1, fn () => expect(bkTrashed())->toBe([]));

    // site 1's own «any» member still sends site 1's ordinary file
    $editor1 = bkRole('editor');
    app(Tenancy::class)->enter(1, function () use ($editor1, $plain1): void {
        Livewire::actingAs($editor1)->test(Library::class)->set('picked', [$plain1->ulid])->call('confirmTrash');
        expect(bkTrashed())->toBe(['anh-1.png']);
    });
});

it('reads the profile once for a whole batch, never once per file', function (): void {
    $files = array_map(fn (string $n): Media => bkFile(1, "anh-{$n}.png"), ['a', 'b', 'c']);
    $logo = bkFile(1, 'logo.png');
    bkBrand(1, ['logo_media_id' => $logo->id]);

    app(Tenancy::class)->enter(1, function () use ($files): void {
        $profileReads = function (Closure $run): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $run();
            $n = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains((string) $q['query'], 'site_profiles'))->count();
            DB::disableQueryLog();

            return $n;
        };
        $ids = array_map(fn (Media $m): int => $m->id, $files);

        expect($profileReads(fn () => app(TrashMedia::class)->trash(Media::query()->whereKey($ids)->get())))->toBe(1)
            ->and($profileReads(fn () => app(PurgeMedia::class)->purge(Media::onlyTrashed()->whereKey($ids)->get())))->toBe(1)
            ->and(bkAll())->toBe(['logo.png']);
    });
});
