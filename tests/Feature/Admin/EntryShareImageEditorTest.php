<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\SeoSettings;
use App\Modules\Admin\Support\Entries\PendingChangeDiff;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Actions\ChangeDefaultSiteLocale;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * «Ảnh chia sẻ» on the editor's Google card (designs 07 and 05): the picture a link to the page or post
 * shows on social networks, in place of the cover. Picked in the shared «Chọn ảnh» dialog from this
 * site's live library (re-resolved by its ulid, pictures only, never a value from the wire), dropped
 * with «Dùng lại ảnh đại diện», and saved on the default language's text (entry_translations.og_image_id)
 * through the editor's own save, a held change included. One picture for every language: another
 * language shows it and says where to change it. The default language can change: the new one shows the
 * old one's picture and changes or removes it for every language.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** A picture of the CURRENT site's library (the caller is inside Tenancy::enter). */
function sieMedia(string $slug, array $attrs = []): Media
{
    $hash = hash('sha256', $slug);

    return Media::query()->create(array_merge([
        'collection' => 'library', 'slug' => $slug, 'hash' => $hash, 'original_filename' => $slug.'.png',
        'storage_key' => 'a/library/'.$slug.'-'.substr($hash, 0, 12).'.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
    ], $attrs));
}

/** A draft page of site 1 in vi, with $cover as its cover (the caller is inside Tenancy::enter). */
function siePage(?Media $cover = null, ?Media $share = null): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'cover_media_id' => $cover?->id, 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Trang A', 'slug' => 'trang-a', 'status' => 'draft', 'body' => ['blocks' => []], 'og_image_id' => $share?->id]);

    return $page;
}

/** @param  list<string>  $permissions */
function sieMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'media.view']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'share-'.md5(implode(',', $permissions)), $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh();
}

function sieShareOf(Entry $page, string $locale = 'vi'): ?int
{
    return $page->translations()->where('locale', $locale)->value('og_image_id');
}

it('picks a share image in the shared dialog, says so, and saves it on the page, leaving the cover alone', function (): void {
    $member = sieMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $cover = sieMedia('anh-bia');
        $picked = sieMedia('anh-chia-se');
        $page = siePage($cover);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('shareUlid', '')
            ->assertSee(__('entries.ed.share.note_cover_page'))
            ->assertSee(__('entries.ed.share.thumb_cover_page'))
            ->assertSee(__('entries.ed.share.change'))
            ->assertDontSee(__('entries.ed.share.reset'))
            ->call('openSharePicker')
            ->assertSet('showImagePicker', true)
            ->assertSet('imagePickerMode', 'single')
            ->assertSee(__('media.picker_insert_one'))
            ->assertSee(__('media.picker_note_share'))
            ->call('togglePickerItem', $picked->id)
            ->call('insertPicked')
            ->assertSet('showImagePicker', false)
            ->assertSet('shareUlid', $picked->ulid)
            ->assertSet('coverUlid', $cover->ulid)
            ->assertSet('coverToast', __('entries.ed.share.picked', ['name' => 'anh-chia-se.png']))
            ->assertSee(__('entries.ed.share.note_custom', ['name' => 'anh-chia-se.png']))
            ->assertSee(__('entries.ed.share.thumb_custom', ['name' => 'anh-chia-se.png']))
            ->assertSee(__('entries.ed.share.reset'))
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('shareTouched', false);

        expect(sieShareOf($page))->toBe($picked->id)
            ->and($page->fresh()->cover_media_id)->toBe($cover->id);

        // the form opens on it again
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('shareUlid', $picked->ulid);
    });
});

it('goes back to the cover with «Dùng lại ảnh đại diện», and the save stores no share image', function (): void {
    $member = sieMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $cover = sieMedia('anh-bia');
        $page = siePage($cover, sieMedia('anh-chia-se'));

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('useCoverForShare')
            ->assertSet('shareUlid', '')
            ->assertSet('coverToast', __('entries.ed.share.reset_done_page'))
            ->assertSee(__('entries.ed.share.note_cover_page'))
            ->call('save')
            ->assertHasNoErrors();

        expect(sieShareOf($page))->toBeNull()
            ->and($page->fresh()->cover_media_id)->toBe($cover->id);
    });
});

it('says the website\'s share image stands in with neither a share image nor a cover, and offers «Thêm ảnh chia sẻ»', function (): void {
    $member = sieMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $page = siePage();

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSee(__('entries.ed.share.note_none'))
            ->assertSee(__('entries.ed.share.add'))
            ->assertSeeHtml('wire:click="openSharePicker"')
            ->assertDontSeeHtml('data-share-thumb');
    });
});

it('shows the share image without its buttons to a member who may not open the library, and refuses the picker', function (): void {
    $member = sieMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $page = siePage(null, sieMedia('anh-chia-se'));

        $test = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSee(__('entries.ed.share.note_custom', ['name' => 'anh-chia-se.png']))
            ->assertDontSeeHtml('wire:click="openSharePicker"')
            ->assertDontSeeHtml('wire:click="useCoverForShare"');
        $test->call('openSharePicker')->assertForbidden();
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('useCoverForShare')
            ->assertForbidden();

        expect(sieShareOf($page))->not->toBeNull();
    });
});

it('never takes a share image from the wire: another site\'s picture, one in the Trash and a file that is not a picture are refused', function (): void {
    $member = sieMember();
    $foreign = app(Tenancy::class)->enter(2, fn (): Media => sieMedia('anh-nguoi-khac', ['storage_key' => 'b/library/anh-nguoi-khac-bbbbbbbbbbbb.png']));

    app(Tenancy::class)->enter(1, function () use ($member, $foreign): void {
        $trashed = sieMedia('anh-da-bo');
        $trashed->delete();
        $pdf = sieMedia('ho-so', ['mime' => 'application/pdf', 'storage_key' => 'a/library/ho-so-ffffffffffff.pdf']);
        $page = siePage();

        $test = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        expect(fn () => $test->set('shareUlid', $foreign->ulid))->toThrow(CannotUpdateLockedPropertyException::class);

        $test->call('openSharePicker')
            ->call('togglePickerItem', $foreign->id)      // another site's: invisible under the scope and row security
            ->assertSet('pickerSelected', [])
            ->call('pickImage', $foreign->id)
            ->call('insertPicked')
            ->assertSet('shareUlid', '')
            ->call('openSharePicker')
            ->call('pickImage', $trashed->id)
            ->assertSet('shareUlid', '')
            ->call('openSharePicker')
            ->call('pickImage', $pdf->id)
            ->assertSet('shareUlid', '')
            // nor does a copy kept on this device carry one in
            ->call('restoreKept', ['shareUlid' => $foreign->ulid])
            ->assertSet('shareUlid', '')
            ->call('restoreKept', ['shareUlid' => $trashed->ulid])
            ->assertSet('shareUlid', '')
            ->call('restoreKept', ['shareUlid' => 'not-a-ulid'])
            ->assertSet('shareUlid', '')
            ->call('save')
            ->assertHasNoErrors();

        expect(sieShareOf($page))->toBeNull();
    });
});

it('writes nothing when the picked share image left the library before the save, and says so', function (): void {
    $member = sieMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $picked = sieMedia('anh-chia-se');
        $page = siePage();

        $test = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('openSharePicker')
            ->call('pickImage', $picked->id)
            ->assertSet('shareUlid', $picked->ulid)
            ->set('title', 'Tiêu đề mới');
        $picked->delete();
        $test->call('save')
            ->assertDispatched('bs-toast', text: __('entries.ed.share.gone'))
            ->assertSet('shareUlid', '');

        expect(sieShareOf($page))->toBeNull()
            ->and($page->translations()->value('title'))->toBe('Trang A');
    });
});

it('shows the default language\'s share image in another language and refuses to change it there', function (): void {
    $member = sieMember();
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $shared = sieMedia('anh-chia-se');
        $other = sieMedia('anh-khac');
        $page = siePage(null, $shared);
        $page->translations()->create(['locale' => 'en', 'title' => 'Page A', 'slug' => 'page-a', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $locked = __('entries.ed.share.locked', ['lang' => 'Tiếng Việt']);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->assertSet('shareUlid', $shared->ulid)
            ->assertSee(__('entries.ed.share.note_custom', ['name' => 'anh-chia-se.png']))
            ->call('openSharePicker')
            ->assertSet('showImagePicker', false)
            ->assertDispatched('bs-toast', text: $locked)
            ->call('useCoverForShare')
            ->assertSet('shareUlid', $shared->ulid)
            ->call('restoreKept', ['shareUlid' => $other->ulid])
            ->assertSet('shareUlid', $shared->ulid)
            ->set('title', 'Page A, again')
            ->call('save')
            ->assertHasNoErrors();

        // nothing written to either language's share image
        expect(sieShareOf($page, 'en'))->toBeNull()
            ->and(sieShareOf($page))->toBe($shared->id)
            ->and($page->translations()->where('locale', 'en')->value('title'))->toBe('Page A, again');
    });
});

it('holds a share image change of a live page in its pending change, lists it in «So sánh» and puts it live on «Cập nhật website»', function (): void {
    $publisher = sieMember();
    $writer = sieMember(['entries.view', 'entries.edit.any', 'media.view']);

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $picked = sieMedia('anh-chia-se');
        $page = siePage();
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $publisher);

        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('openSharePicker')
            ->call('pickImage', $picked->id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('bs-toast', text: __('entries.chg.t_saved'));

        $change = EntryDraft::query()->where('entry_id', $page->id)->firstOrFail();
        expect($change->content['locales']['vi']['og_image_id'])->toBe($picked->id)
            ->and(sieShareOf($page))->toBeNull();

        $html = Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('shareUlid', $picked->ulid)
            ->call('openChangeDiff')
            ->html();
        expect(preg_match('~<ul[^>]*data-change-diff>(.*?)</ul>~s', $html, $diff))->toBe(1)
            ->and($diff[1])->toContain(__('entries.ed.share.label'));

        Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('askApplyChange')
            ->call('applyChange')
            ->assertHasNoErrors();

        expect(sieShareOf($page))->toBe($picked->id);
    });
});

it('leaves the product editor\'s and the search settings\' Google card without a share image', function (): void {
    $member = sieMember(['catalog.view', 'catalog.manage', 'settings.manage', 'media.view']);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        foreach ([ProductEditor::class, SeoSettings::class] as $screen) {
            Livewire::actingAs($member)->test($screen)
                ->assertDontSeeHtml('data-share-note')
                ->assertDontSeeHtml('data-share-thumb')
                ->assertDontSeeHtml('openSharePicker')
                ->assertDontSee(__('entries.ed.share.add'));
        }
    });
});

it('keeps this form\'s share image on «Giữ bản của tôi» when another save changed only the share image', function (): void {
    $member = sieMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $mineShare = sieMedia('anh-cua-toi');
        $theirShare = sieMedia('anh-cua-ban');
        $page = siePage(null, $mineShare);

        $mine = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->assertSet('shareUlid', $mineShare->ulid);
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('openSharePicker')->call('togglePickerItem', $theirShare->id)->call('insertPicked')
            ->call('save')->assertHasNoErrors();
        expect(sieShareOf($page))->toBe($theirShare->id);

        // this form never touched the share image, but the question showed it as this form's: keeping this version keeps it
        $mine->set('title', 'Trang A mới')->call('save');
        expect($mine->get('stale'))->not->toBeNull();
        $mine->call('keepMine')->assertHasNoErrors()->assertSet('stale', null);

        expect(sieShareOf($page))->toBe($mineShare->id)
            ->and($page->fresh()->translationFor('vi')->title)->toBe('Trang A mới');
    });
});

it('puts a kept share image and cover back only when the kept form had changed them', function (): void {
    $member = sieMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $theirs = sieMedia('anh-cua-ban');
        $old = sieMedia('anh-cu');
        $page = siePage(null, $theirs);
        $page->update(['cover_media_id' => $theirs->id]);
        $open = fn () => Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('shareUlid', $theirs->ulid)->assertSet('coverUlid', $theirs->ulid);

        // the kept form had no picture and left it so, another member set one since: theirs stays
        foreach ([['shareTouched' => false, 'coverTouched' => false], []] as $said) {
            $open()->call('restoreKept', ['title' => 'Chữ giữ lại', 'shareUlid' => '', 'coverUlid' => '', ...$said])
                ->assertSet('title', 'Chữ giữ lại')
                ->assertSet('shareUlid', $theirs->ulid)->assertSet('shareTouched', false)
                ->assertSet('coverUlid', $theirs->ulid)->assertSet('coverTouched', false);
        }
        // a picture it held but never changed does not come back over theirs either
        $open()->call('restoreKept', ['shareUlid' => $old->ulid, 'shareTouched' => false, 'coverUlid' => $old->ulid, 'coverTouched' => false])
            ->assertSet('shareUlid', $theirs->ulid)->assertSet('coverUlid', $theirs->ulid);
        // taken off in the kept form, or picked there: put back as it was
        $open()->call('restoreKept', ['shareUlid' => '', 'shareTouched' => true, 'coverUlid' => '', 'coverTouched' => true])
            ->assertSet('shareUlid', '')->assertSet('shareTouched', true)
            ->assertSet('coverUlid', '')->assertSet('coverTouched', true);
        $open()->call('restoreKept', ['shareUlid' => $old->ulid, 'shareTouched' => true, 'coverUlid' => $old->ulid, 'coverTouched' => true])
            ->assertSet('shareUlid', $old->ulid)->assertSet('coverUlid', $old->ulid);
    });
});

it('does not ask about the share image in a language where it is locked', function (): void {
    $member = sieMember();
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $kept = sieMedia('anh-cu');
        $page = siePage();
        $page->translations()->create(['locale' => 'en', 'title' => 'Page A', 'slug' => 'page-a', 'status' => 'draft', 'body' => ['blocks' => []]]);

        $form = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en']);
        $page->translations()->where('locale', 'en')->update(['og_image_id' => $kept->id]);
        $form->set('title', 'Page A, again')->call('save')->assertHasNoErrors()->assertSet('stale', null);

        expect($page->translations()->where('locale', 'en')->value('title'))->toBe('Page A, again')
            ->and(sieShareOf($page, 'en'))->toBe($kept->id);
    });
});

/** English beside Vietnamese, then made the website's default (the caller is outside the website context). */
function sieEnglishDefault(): void
{
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Tenancy::class)->enter(1, fn () => app(ChangeDefaultSiteLocale::class)->handle('en'));
}

/** A page written in vi and en, whose vi version set the share picture while vi was the default. */
function sieBilingual(Media $share): Entry
{
    $page = siePage(null, $share);
    $page->translations()->create(['locale' => 'en', 'title' => 'Page A', 'slug' => 'page-a', 'status' => 'draft', 'body' => ['blocks' => []]]);

    return $page;
}

it('shows the picture of the old default in the new one and removes it from every language there', function (): void {
    $member = sieMember();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $shared = sieMedia('anh-chia-se');
        $page = sieBilingual($shared);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])
            ->assertSet('shareUlid', $shared->ulid);
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->assertSet('shareUlid', $shared->ulid)
            ->call('useCoverForShare')
            ->assertSet('shareUlid', '')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('stale', null);

        expect(sieShareOf($page, 'en'))->toBeNull()
            ->and(sieShareOf($page, 'vi'))->toBeNull();
        foreach (['en', 'vi'] as $locale) {
            Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => $locale])->assertSet('shareUlid', '');
        }
    });
});

it('changes the picture for every language from the new default, leaving a save that does not touch it and another page alone', function (): void {
    $member = sieMember();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $old = sieMedia('anh-cu');
        $new = sieMedia('anh-moi');
        $page = sieBilingual($old);
        // on the website, where each save keeps a version (a draft's saves keep none)
        app(PublishEntry::class)->handle($page->fresh(), 'en', $member);
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $member);
        $other = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $other->translations()->create(['locale' => 'vi', 'title' => 'Trang B', 'slug' => 'trang-b', 'status' => 'draft', 'body' => ['blocks' => []], 'og_image_id' => $old->id]);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->set('title', 'Page A, again')->call('save')->assertHasNoErrors();
        expect(sieShareOf($page, 'vi'))->toBe($old->id)->and(sieShareOf($page, 'en'))->toBeNull();

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('openSharePicker')->call('pickImage', $new->id)->call('save')->assertHasNoErrors();

        expect(sieShareOf($page, 'en'))->toBe($new->id)
            ->and(sieShareOf($page, 'vi'))->toBeNull()
            ->and(sieShareOf($other))->toBe($old->id)
            // the other language's history shows that its picture went
            ->and(EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'vi')->orderByDesc('id')->firstOrFail()->snapshot['og_image_id'])->toBeNull();
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])->assertSet('shareUlid', $new->ulid);
    });
});

/** How many reads look at the share pictures of a page's other versions while $do runs. */
function sieVersionReads(Closure $do): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $do();
    $sql = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return count(array_filter($sql, fn (string $query): bool => str_contains($query, 'as "versions"') || str_contains($query, '"og_image_id" is not null')));
}

it('looks at no other version for the share picture with one language, and once an opening and a save with more', function (): void {
    $member = sieMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $picked = sieMedia('anh-chia-se');
        $page = siePage();
        $form = null;
        $open = sieVersionReads(function () use ($member, $page, &$form): void {
            $form = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        });

        expect($open)->toBe(0)
            ->and(sieVersionReads(fn () => $form->set('title', 'Trang A, lần nữa')->call('save')->assertHasNoErrors()))->toBe(0)
            ->and(sieVersionReads(fn () => $form->call('openSharePicker')->call('pickImage', $picked->id)->call('save')->assertHasNoErrors()))->toBe(0)
            ->and(sieShareOf($page))->toBe($picked->id);
    });

    // a second language beside the same default
    sieEnglish();
    app(Tenancy::class)->enter(1, function () use ($member): void {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Trang B', 'slug' => 'trang-b', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $form = null;
        $open = sieVersionReads(function () use ($member, $page, &$form): void {
            $form = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        });

        expect($open)->toBe(1)
            ->and(sieVersionReads(fn () => $form->set('title', 'Trang B, lần nữa')->call('save')->assertHasNoErrors()))->toBe(1);
    });
});

it('asks before writing over a removal of the inherited picture made meanwhile', function (): void {
    $member = sieMember();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $shared = sieMedia('anh-chia-se');
        $new = sieMedia('anh-moi');
        $page = sieBilingual($shared);

        $mine = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en']);
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('useCoverForShare')->call('save')->assertHasNoErrors();

        $mine->call('openSharePicker')->call('pickImage', $new->id)->call('save');
        expect($mine->get('stale'))->not->toBeNull()
            ->and(sieShareOf($page, 'en'))->toBeNull();
        $mine->call('keepMine')->assertHasNoErrors();
        expect(sieShareOf($page, 'en'))->toBe($new->id);
    });
});

it('holds the removal of the old default\'s picture of a live page in its pending change and drops it only when applied', function (): void {
    $publisher = sieMember();
    $writer = sieMember(['entries.view', 'entries.edit.any', 'media.view']);
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $shared = sieMedia('anh-chia-se');
        $page = sieBilingual($shared);
        app(PublishEntry::class)->handle($page->fresh(), 'en', $publisher);
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $publisher);

        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('useCoverForShare')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('bs-toast', text: __('entries.chg.t_saved'));

        $change = EntryDraft::query()->where('entry_id', $page->id)->firstOrFail();
        expect($change->content['shared']['share_from'])->toBe('en')
            ->and(sieShareOf($page, 'vi'))->toBe($shared->id);

        // the change is what both languages' forms open on, the website keeps its picture
        foreach (['en', 'vi'] as $locale) {
            Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => $locale])->assertSet('shareUlid', '');
        }
        $html = Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('openChangeDiff')->html();
        expect(preg_match('~<ul[^>]*data-change-diff>(.*?)</ul>~s', $html, $diff))->toBe(1)
            ->and($diff[1])->toContain(__('entries.ed.share.label'));

        Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('askApplyChange')->call('applyChange')->assertHasNoErrors();

        expect(sieShareOf($page, 'vi'))->toBeNull()->and(sieShareOf($page, 'en'))->toBeNull();
        $newest = EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'vi')->orderByDesc('id')->firstOrFail();
        expect($newest->snapshot['og_image_id'])->toBeNull();
    });
});

it('brings no old share picture back when a version of a language that no longer sets it is restored', function (): void {
    $publisher = sieMember();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $old = sieMedia('anh-cu');
        $new = sieMedia('anh-moi');
        $page = sieBilingual($old);
        app(PublishEntry::class)->handle($page->fresh(), 'en', $publisher);
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $publisher);
        $entry = $page->fresh();
        app(RecordEntryRevision::class)->forLocale($entry, $entry->translationFor('vi'), RevisionKind::Edit, $publisher);
        $withOld = EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'vi')->orderByDesc('id')->firstOrFail();
        expect($withOld->snapshot['og_image_id'])->toBe($old->id);

        Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('openSharePicker')->call('pickImage', $new->id)->call('save')->assertHasNoErrors();
        expect(sieShareOf($page, 'vi'))->toBeNull();

        app(RestoreEntryRevision::class)->handle($withOld, $publisher);

        expect(sieShareOf($page, 'vi'))->toBeNull()->and(sieShareOf($page, 'en'))->toBe($new->id);
    });
});

/** English beside Vietnamese, the default unchanged. */
function sieEnglish(): void
{
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Tenancy::class)->enter(1, fn () => app(SiteLocale::class)->forget());
}

/** A live page in vi and en, each language holding the given picture (the caller is inside Tenancy::enter). */
function sieLive(User $publisher, ?Media $vi = null, ?Media $en = null): Entry
{
    $page = siePage();
    $page->translations()->create(['locale' => 'en', 'title' => 'Page A', 'slug' => 'page-a', 'status' => 'draft', 'body' => ['blocks' => []]]);
    app(PublishEntry::class)->handle($page->fresh(), 'en', $publisher);
    app(PublishEntry::class)->handle($page->fresh(), 'vi', $publisher);
    $page->translations()->where('locale', 'vi')->update(['og_image_id' => $vi?->id]);
    $page->translations()->where('locale', 'en')->update(['og_image_id' => $en?->id]);

    return $page->fresh();
}

/** A recorded version of one language that holds $picture, the page left as it was. */
function sieVersion(Entry $page, string $locale, ?Media $picture, User $by): EntryRevision
{
    $own = sieShareOf($page, $locale);
    $page->translations()->where('locale', $locale)->update(['og_image_id' => $picture?->id]);
    $entry = $page->fresh();
    app(RecordEntryRevision::class)->forLocale($entry, $entry->translationFor($locale), RevisionKind::Edit, $by);
    $page->translations()->where('locale', $locale)->update(['og_image_id' => $own]);

    return EntryRevision::query()->where('entry_id', $page->id)->where('locale', $locale)->orderByDesc('id')->firstOrFail();
}

function sieChange(Entry $page): EntryDraft
{
    return EntryDraft::query()->where('entry_id', $page->id)->firstOrFail();
}

/** A change as it was held before it named the language of its picture. */
function sieUnnamed(Entry $page): void
{
    $change = sieChange($page);
    $content = $change->content;
    unset($content['shared']['share_from']);
    $change->update(['content' => $content]);
}

/** @return list<string> the languages «So sánh» lists a share picture row for */
function sieShareRows(Entry $page): array
{
    $change = sieChange($page);
    $rows = app(PendingChangeDiff::class)->between($page->fresh(), $change, $page->translations()->get()->keyBy('locale'), null, fn (array $ids): array => [], ['en', 'vi'], PendingChangeDiff::coverRefs([$change]))['rows'];
    $codes = array_column(array_filter($rows, fn (array $row): bool => $row['label'] === __('entries.ed.share.label')), 'code');
    sort($codes);

    return $codes;
}

function sieApply(User $publisher, Entry $page): void
{
    Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid])
        ->call('askApplyChange')->call('applyChange')->assertHasNoErrors();
    expect(EntryDraft::query()->where('entry_id', $page->id)->exists())->toBeFalse();
}

/** @return array{0: User, 1: User} who publishes, and who only writes (their edits of live content are held) */
function siePeople(): array
{
    return [sieMember(), sieMember(['entries.view', 'entries.edit.any', 'media.view'])];
}

it('writes a restored version\'s picture held in a change even when the default language changed meanwhile', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglish();
    $page = app(Tenancy::class)->enter(1, function () use ($publisher, $writer): Entry {
        $page = sieLive($publisher, sieMedia('anh-a'));
        app(RestoreEntryRevision::class)->handle(sieVersion($page, 'vi', sieMedia('anh-c'), $publisher), $writer);

        return $page;
    });
    app(Tenancy::class)->enter(1, fn () => app(ChangeDefaultSiteLocale::class)->handle('en'));

    app(Tenancy::class)->enter(1, function () use ($publisher, $page): void {
        expect(sieShareRows($page))->toBe(['vi']);
        sieApply($publisher, $page);
        expect(sieShareOf($page, 'vi'))->toBe(Media::query()->where('slug', 'anh-c')->value('id'));
    });
});

it('lets a version of the new default restored into a change take over the picture named before', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglish();
    $page = app(Tenancy::class)->enter(1, function () use ($publisher, $writer): Entry {
        $page = sieLive($publisher, sieMedia('anh-a'));
        $picked = sieMedia('anh-b');
        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])
            ->call('openSharePicker')->call('pickImage', $picked->id)->call('save')->assertHasNoErrors();

        return $page;
    });
    app(Tenancy::class)->enter(1, fn () => app(ChangeDefaultSiteLocale::class)->handle('en'));

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer, $page): void {
        $new = sieMedia('anh-c');
        app(RestoreEntryRevision::class)->handle(sieVersion($page, 'en', $new, $publisher), $writer);

        // the new default shows the restored picture and the old one's own goes, both listed
        expect(sieChange($page)->content['shared']['share_from'])->toBe('en')
            ->and(sieShareRows($page))->toBe(['en', 'vi']);
        sieApply($publisher, $page);
        expect(sieShareOf($page, 'en'))->toBe($new->id)->and(sieShareOf($page, 'vi'))->toBeNull();
    });
});

it('leaves the live picture when a change that names no language is older than the change of default', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglish();
    $page = app(Tenancy::class)->enter(1, function () use ($publisher, $writer): Entry {
        $page = sieLive($publisher, sieMedia('anh-a'));
        $picked = sieMedia('anh-b');
        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])
            ->call('openSharePicker')->call('pickImage', $picked->id)->call('save')->assertHasNoErrors();
        sieUnnamed($page);

        return $page;
    });
    test()->travel(1)->minutes();
    app(Tenancy::class)->enter(1, fn () => app(ChangeDefaultSiteLocale::class)->handle('en'));

    app(Tenancy::class)->enter(1, function () use ($publisher, $page): void {
        $live = Media::query()->where('slug', 'anh-a')->firstOrFail();
        expect(sieShareRows($page))->toBe([]);
        Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])->assertSet('shareUlid', $live->ulid);
        sieApply($publisher, $page);
        expect(sieShareOf($page, 'vi'))->toBe($live->id)->and(sieShareOf($page, 'en'))->toBeNull();
    });
});

it('writes a change that names no language as before while the default is the one it was made under', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglishDefault();
    test()->travel(1)->minutes();

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $page = sieLive($publisher, sieMedia('anh-a'));
        $new = sieMedia('anh-b');
        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('openSharePicker')->call('pickImage', $new->id)->call('save')->assertHasNoErrors();
        sieUnnamed($page);

        expect(sieShareRows($page))->toBe(['en', 'vi']);
        sieApply($publisher, $page);
        expect(sieShareOf($page, 'en'))->toBe($new->id)->and(sieShareOf($page, 'vi'))->toBeNull();
    });
});

it('takes no share picture into a change from a version of another language than the default', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $old = sieMedia('anh-a');
        $page = sieLive($publisher, $old);
        app(RestoreEntryRevision::class)->handle(sieVersion($page, 'vi', sieMedia('anh-c'), $publisher), $writer);

        expect(sieChange($page)->content['shared'])->not->toHaveKey('share_from')
            ->and(sieShareRows($page))->toBe([]);
        sieApply($publisher, $page);
        expect(sieShareOf($page, 'vi'))->toBe($old->id)->and(sieShareOf($page, 'en'))->toBeNull();
    });
});

it('asks as a change of every language when the default language\'s version brings another picture, and drops the others\' own', function (): void {
    [$publisher] = siePeople();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $old = sieMedia('anh-a');
        $new = sieMedia('anh-c');
        $page = sieLive($publisher, $old);
        $same = sieVersion($page, 'en', null, $publisher);
        $version = sieVersion($page, 'en', $new, $publisher);
        $form = Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en']);

        $form->call('askRestore', $same->ulid);
        expect($form->get('revAsk')['shared'])->toBeFalse()->and($form->get('revAsk')['oneLocale'])->not->toBeNull();

        $form->call('askRestore', $version->ulid)->assertSee(__('entries.rev.ask_shared'));
        expect($form->get('revAsk')['shared'])->toBeTrue()->and($form->get('revAsk')['oneLocale'])->toBeNull();

        // the line after it names the cover and the layout, which did not change
        $form->call('restoreRevision');
        expect($form->get('revNote')['text'])->not->toContain(__('entries.rev.note_shared'))
            ->and(sieShareOf($page, 'en'))->toBe($new->id)
            ->and(sieShareOf($page, 'vi'))->toBeNull()
            ->and(EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'vi')->orderByDesc('id')->firstOrFail()->snapshot['og_image_id'])->toBeNull();
    });
});

it('counts no missing share picture for a version of a language that does not set it', function (): void {
    [$publisher] = siePeople();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $page = sieLive($publisher);
        $gone = sieMedia('anh-da-bo');
        $version = sieVersion($page, 'vi', $gone, $publisher);
        $gone->delete();

        $form = Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])
            ->call('askRestore', $version->ulid);

        expect($form->get('revAsk')['missing'])->toBeNull()
            ->and(app(RestoreEntryRevision::class)->handle($version, $publisher))->toBe(0);
    });
});

it('does not take a share picture that left the library as a removal from the other languages', function (string $road): void {
    [$publisher, $writer] = siePeople();
    sieEnglishDefault();
    test()->travel(1)->minutes();

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer, $road): void {
        $gone = sieMedia('anh-da-bo');
        $kept = sieMedia('anh-giu');
        // the other language holds a picture of its own, from before one picture was every language's
        $page = sieLive($publisher, $kept, in_array($road, ['held', 'unnamed'], true) ? $gone : null);

        if (in_array($road, ['restored', 'restored into a change'], true)) {
            $version = sieVersion($page, 'en', $gone, $publisher);
            $page->translations()->where('locale', 'en')->update(['og_image_id' => sieMedia('anh-hien-tai')->id]);
            $gone->delete();
            app(RestoreEntryRevision::class)->handle($version, $road === 'restored' ? $publisher : $writer);
            if ($road === 'restored into a change') {
                expect(sieChange($page)->content['shared'])->not->toHaveKey('share_from');
                sieApply($publisher, $page);
            }
        } else {
            $form = Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])->set('title', 'Page A, again');
            if ($road === 'held') {
                $form->call('openSharePicker')->call('pickImage', $gone->id);
            }
            $form->call('save')->assertHasNoErrors();
            if ($road === 'unnamed') {
                expect(sieChange($page)->content['shared'])->not->toHaveKey('share_from');
            }
            $gone->delete();
            expect(sieShareRows($page))->not->toContain('vi');
            sieApply($publisher, $page);
        }

        expect(sieShareOf($page, 'vi'))->toBe($kept->id);
    });
})->with(['held', 'unnamed', 'restored', 'restored into a change']);

it('holds the pick of the picture already shown when another version holds its own, which would be lost', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $shared = sieMedia('anh-a');
        $page = sieLive($publisher, $shared);

        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('openSharePicker')->call('pickImage', $shared->id)->call('save')->assertHasNoErrors();

        expect(sieChange($page)->content['shared']['share_from'])->toBe('en');
    });
});

it('takes a picked picture back out of the change when the restored version equals the live one', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $old = sieMedia('anh-a');
        $page = sieLive($publisher, $old);
        $bare = sieVersion($page, 'en', null, $publisher);
        $picked = sieMedia('anh-c');
        $form = Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('openSharePicker')->call('pickImage', $picked->id)->call('save')->assertHasNoErrors();

        $form->call('askRestore', $bare->ulid);
        expect($form->get('revAsk')['shared'])->toBeTrue();
        app(RestoreEntryRevision::class)->handle($bare, $writer);

        expect(sieChange($page)->content['shared']['share_from'])->toBeNull()
            ->and(sieShareRows($page))->toBe([]);
        sieApply($publisher, $page);
        expect(sieShareOf($page, 'vi'))->toBe($old->id)->and(sieShareOf($page, 'en'))->toBeNull();
    });
});

it('says every language changes when a held restore takes back a removal the change holds', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $old = sieMedia('anh-a');
        $page = sieLive($publisher, $old);
        $bare = sieVersion($page, 'en', null, $publisher);
        $form = Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('useCoverForShare')->call('save')->assertHasNoErrors();
        expect(sieChange($page)->content['shared']['share_from'])->toBe('en');

        $form->call('askRestore', $bare->ulid);
        expect($form->get('revAsk')['shared'])->toBeTrue();
        app(RestoreEntryRevision::class)->handle($bare, $writer);

        expect(sieChange($page)->content['shared']['share_from'])->toBeNull()
            ->and(sieShareRows($page))->toBe([]);
        sieApply($publisher, $page);
        expect(sieShareOf($page, 'vi'))->toBe($old->id);
    });
});

it('leaves every live picture when a change named before the default moved gets the new default\'s live version', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglish();
    $page = app(Tenancy::class)->enter(1, function () use ($publisher, $writer): Entry {
        $page = sieLive($publisher, sieMedia('anh-a'));
        $picked = sieMedia('anh-b');
        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])
            ->call('openSharePicker')->call('pickImage', $picked->id)->call('save')->assertHasNoErrors();

        return $page;
    });
    test()->travel(1)->minutes();
    app(Tenancy::class)->enter(1, fn () => app(ChangeDefaultSiteLocale::class)->handle('en'));

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer, $page): void {
        $bare = sieVersion($page, 'en', null, $publisher);
        $form = Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('askRestore', $bare->ulid);
        expect($form->get('revAsk')['shared'])->toBeTrue();
        app(RestoreEntryRevision::class)->handle($bare, $writer);

        expect(sieShareRows($page))->toBe([]);
        sieApply($publisher, $page);
        expect(sieShareOf($page, 'vi'))->toBe(Media::query()->where('slug', 'anh-a')->value('id'))
            ->and(sieShareOf($page, 'en'))->toBeNull();
    });
});

it('says nothing goes empty when a held restore\'s share picture left the library', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglishDefault();

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $page = sieLive($publisher, sieMedia('anh-a'));
        $gone = sieMedia('anh-da-bo');
        $version = sieVersion($page, 'en', $gone, $publisher);
        $gone->delete();

        $form = Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('askRestore', $version->ulid);

        expect($form->get('revAsk')['missing'])->toBeNull()
            ->and($form->get('revAsk')['shared'])->toBeFalse()
            ->and(app(RestoreEntryRevision::class)->handle($version, $writer))->toBe(0);
    });
});

it('compares with the picture visitors see: the former default\'s first, never one in the Trash', function (): void {
    [$publisher, $writer] = siePeople();
    sieEnglishDefault();
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'ja', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Tenancy::class)->enter(1, fn () => app(SiteLocale::class)->forget());

    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $former = sieMedia('anh-vi');
        $third = sieMedia('anh-ja');
        $page = sieLive($publisher, $former);
        $page->translations()->create(['locale' => 'ja', 'title' => 'ページ', 'slug' => 'peji', 'status' => 'published', 'body' => ['blocks' => []], 'og_image_id' => $third->id]);
        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('openSharePicker')->call('pickImage', $third->id)->call('save')->assertHasNoErrors();

        $seen = function () use ($page): array {
            $change = sieChange($page);
            // the versions handed over latest first: the order is the comparison's own
            $live = $page->translations()->get()->sortByDesc('id')->keyBy('locale');
            $rows = app(PendingChangeDiff::class)->between($page->fresh(), $change, $live, null, fn (array $ids): array => [], ['en', 'vi', 'ja'], PendingChangeDiff::coverRefs([$change]))['rows'];

            return array_column(array_filter($rows, fn (array $row): bool => $row['label'] === __('entries.ed.share.label')), 'seen', 'code');
        };

        expect($seen())->toHaveKeys(['en', 'vi'])->not->toHaveKey('ja')
            ->and($seen()['en'])->toBe(__('entries.chg.cover_other'));

        $former->delete();
        $third2 = sieMedia('anh-moi');
        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
            ->call('openSharePicker')->call('pickImage', $third2->id)->call('save')->assertHasNoErrors();
        expect($seen())->not->toHaveKey('vi');
        $third->delete();
        expect($seen())->toBe(['en' => __('entries.chg.diff_empty')]);
    });
});
