<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Cms\Actions\MoveEntryToSection;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * «Tệp tài liệu» in the post editor: the one file of a post of the document library, saved with the post and
 * asked for before it goes on the website. Posts of other sections have no such card.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->withoutMiddleware(PreventRequestForgery::class);
});

function dleUser(string ...$without): User
{
    $user = User::factory()->create();
    grantRole($user, 'dle-'.substr(md5(implode(',', $without)), 0, 8), array_values(array_diff(['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'media.view', 'media.upload'], $without)));

    return $user->fresh();
}

function dleSection(string $key = DocumentLibrary::KEY): Taxonomy
{
    $root = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $root->translations()->create(['locale' => 'vi', 'name' => 'Mục '.$key, 'slug' => $key]);
    ContentSection::query()->create(['key' => $key, 'label' => 'Mục '.$key, 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);

    return $root->fresh();
}

function dlePost(Taxonomy $category): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Catalogue', 'slug' => 'tl-'.$entry->id, 'status' => 'draft',
        'body' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Nội dung.</p>']]]]]);
    $entry->assignCategories([$category->id]);

    return $entry->fresh();
}

function dleFile(string $slug, string $mime = 'application/pdf', int $size = 2048): Media
{
    $site = app(CurrentSite::class)->id();

    return Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', $site.$slug), 'disk' => 'r2',
        'storage_key' => "s{$site}/library/{$slug}-abcdef123456.bin", 'original_filename' => "{$slug}.pdf", 'mime' => $mime, 'size' => $size,
    ]);
}

/** @return list<string> */
function dleFiles(Entry $entry): array
{
    return array_column(app(LegalDocumentFiles::class)->of([$entry->id])[$entry->id] ?? [], 'ulid');
}

function dleOpen(User $user, Entry $entry): mixed
{
    return Livewire::actingAs($user)->test(Editor::class, ['ulid' => $entry->ulid]);
}

function dlePick(mixed $editor, Media $file): mixed
{
    return $editor->call('openLegalPicker')->call('pickImage', $file->id);
}

/** A document on the website, then its file moved to the Trash. */
function dleLiveBare(Taxonomy $category): Entry
{
    $user = dleUser();
    $post = dlePost($category);
    $file = dleFile('da-mat');
    app(LegalDocumentFiles::class)->attachOne($post, $file->ulid, $user);
    app(PublishEntry::class)->handle($post->fresh(), 'vi', $user);
    // no road of the admin puts it there any more: written straight into the table
    DB::table('media')->where('id', $file->id)->update(['deleted_at' => now()]);

    return $post->fresh();
}

/** A document waiting for its time, its file gone to the Trash meanwhile. */
function dleScheduledBare(User $user): Entry
{
    $post = dlePost(dleSection());
    $file = dleFile('hen-gio');
    app(LegalDocumentFiles::class)->attachOne($post, $file->ulid, $user);
    app(TransitionEntryStatus::class)->handle($post->fresh(), EntryStatus::Scheduled, $user, now()->addDays(2));
    $file->delete();

    return $post->fresh();
}

/** «Hẹn giờ đăng» as the field holds it, that many days from now. */
function dleTime(int $days): string
{
    return app(SiteTime::class)->forDisplay(now()->addDays($days))?->format('Y-m-d\TH:i') ?? '';
}

function dleFocus(mixed $editor): string
{
    return (string) json_encode($editor->effects['xjs'] ?? [], JSON_UNESCAPED_SLASHES);
}

it('draws the card for a post of the library only, beside the cards every post has', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        dleOpen($user, dlePost(dleSection()))
            ->assertSee('Tệp tài liệu')->assertSee('Chưa có tệp. Khách chưa tải được tài liệu này.')->assertSee('Tải tệp tài liệu lên')
            ->assertSee('Nhóm tài liệu')->assertSee(__('entries.ed.card_cover'))->assertDontSee('data-legal-facts', false);
        dleOpen($user, dlePost(dleSection('posts')))->assertDontSee('data-legal-files', false);
    });
});

it('calls one item of the library a document, never by the section\'s name', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        dleOpen($user, dlePost(dleSection()))->assertSee('Sửa tài liệu')->assertSee('Nhập nội dung tài liệu…')
            ->assertDontSee('Sửa thư viện')->assertDontSee('nội dung thư viện');
    });
});

it('saves the picked file with the post, the second in the place of the first', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $post = dlePost(dleSection());
        [$first, $second] = [dleFile('mot'), dleFile('hai')];
        $editor = dlePick(dleOpen(dleUser(), $post), $first)->assertSee('mot.pdf')->assertSee('Thay tệp');
        expect(dleFiles($post))->toBe([]);
        $editor->call('save')->assertHasNoErrors();
        expect(dleFiles($post))->toBe([$first->ulid]);

        dlePick($editor, $second)->assertSet('legalFiles', [$second->ulid])->call('save')->assertHasNoErrors();
        expect(dleFiles($post))->toBe([$second->ulid]);
    });
});

it('takes the file off, puts it back, and saves a draft without one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dlePost(dleSection());
        $file = dleFile('catalogue');
        app(LegalDocumentFiles::class)->attachOne($post, $file->ulid, $user);
        $editor = dleOpen($user, $post)->call('dropLegalFile', $file->ulid)->assertSee('Đã bỏ tệp «catalogue.pdf»')->assertSee('Hoàn tác');
        $editor->call('undoLegalFile')->assertSet('legalFiles', [$file->ulid])->call('dropLegalFile', $file->ulid)->call('save')->assertHasNoErrors();
        expect(dleFiles($post))->toBe([]);
    });
});

it('still offers a removed file back after the draft saved by itself, and saves it again', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dlePost(dleSection());
        $file = dleFile('catalogue');
        app(LegalDocumentFiles::class)->attachOne($post, $file->ulid, $user);
        $waits = 'Đã bỏ tệp «catalogue.pdf» (chưa bỏ hẳn cho tới khi lưu).';
        $stored = 'Đã bỏ tệp «catalogue.pdf». Muốn đưa tệp trở lại, hãy bấm «Hoàn tác».';
        $editor = dleOpen($user, $post)->call('dropLegalFile', $file->ulid)->assertSee($waits)->assertDontSee($stored)
            ->call('autosave')->assertHasNoErrors()->assertSee($stored)->assertDontSee($waits);
        expect(dleFiles($post))->toBe([]);

        $editor->call('undoLegalFile')->assertSet('legalFiles', [$file->ulid])->assertSet('legalUndo', null)->call('autosave')->assertHasNoErrors();
        expect(dleFiles($post))->toBe([$file->ulid]);

        // another choice of the file ends the offer
        dlePick($editor->call('dropLegalFile', $file->ulid)->call('autosave'), dleFile('khac'))->assertSet('legalUndo', null);
    });
});

it('ends the offer with a save the member presses, also when the draft had saved the removal by itself', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dlePost(dleSection());
        $file = dleFile('catalogue');
        app(LegalDocumentFiles::class)->attachOne($post, $file->ulid, $user);
        dleOpen($user, $post)->call('dropLegalFile', $file->ulid)->call('autosave')->assertSeeHtml('id="entry-legal-undo"')
            ->call('save')->assertHasNoErrors()->assertSet('legalUndo', null)->assertDontSeeHtml('id="entry-legal-undo"');
        expect(dleFiles($post))->toBe([]);
    });
});

it('refuses a file of another kind or too large, the one there kept', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dlePost(dleSection());
        $file = dleFile('catalogue');
        app(LegalDocumentFiles::class)->attachOne($post, $file->ulid, $user);
        $editor = dlePick(dleOpen($user, $post), dleFile('bang-gia', 'application/vnd.ms-excel'))->assertSee('không phải PDF hay ảnh nên chưa nhận')->assertSet('legalFiles', [$file->ulid]);
        dlePick($editor, dleFile('ban-in', size: LegalDocumentFiles::MAX_BYTES + 1))->assertSee('quá 10 MB. Nén tệp rồi tải lại.')->assertDontSee('phụ lục')->assertSet('legalFiles', [$file->ulid]);
    });
});

it('does not publish without a file, says so in the card and leads to its button', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $post = dlePost(dleSection());
        $editor = dleOpen(dleUser(), $post)->call('publish')
            ->assertSee('Chưa đăng được: tài liệu chưa có tệp. Hãy chọn tệp rồi đăng lại; bản nháp vẫn được giữ.');
        expect($post->fresh()->status)->toBe('draft')->and(dleFocus($editor))->toContain('entry-legal-add');
        dlePick($editor, dleFile('catalogue'))->call('publish')->assertHasNoErrors();
        expect($post->fresh()->status)->toBe('published');
    });
});

it('does not save a live document whose file was taken off', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dlePost(dleSection());
        $file = dleFile('catalogue');
        app(LegalDocumentFiles::class)->attachOne($post, $file->ulid, $user);
        app(PublishEntry::class)->handle($post->fresh(), 'vi', $user);
        dleOpen($user, $post)->set('title', 'Tên khác')->call('dropLegalFile', $file->ulid)->call('save')->assertHasErrors('legalFiles')
            ->assertSee('Đã bỏ tệp «catalogue.pdf» (chưa bỏ hẳn cho tới khi lưu).');   // nothing was stored: the offer stands
        expect(dleFiles($post))->toBe([$file->ulid])->and($post->fresh()->translationFor('vi')?->title)->toBe('Catalogue');
    });
});

it('asks when a colleague changed the file since, and never writes over it unseen', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dlePost(dleSection());
        [$mine, $theirs] = [dleFile('cua-toi'), dleFile('cua-ho')];
        $editor = dlePick(dleOpen($user, $post), $mine);
        app(LegalDocumentFiles::class)->attachOne($post->fresh(), $theirs->ulid, $user);
        $editor->call('save')->assertHasErrors('workflow')->assertSee('Người khác vừa thay tệp của tài liệu này');
        expect(dleFiles($post))->toBe([$theirs->ulid]);
        $editor->call('keepMyLegal')->call('save')->assertHasNoErrors();
        expect(dleFiles($post))->toBe([$mine->ulid]);
    });
});

it('takes no file from a crafted request', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): int => dleFile('nguoi-khac')->id);
    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        $user = dleUser();
        $news = dlePost(dleSection('posts'));
        $post = dlePost(dleSection());
        $file = dleFile('cua-minh');
        rescue(fn () => dleOpen($user, $post)->call('openLegalPicker')->call('pickImage', $foreign)->call('save'), report: false);
        rescue(fn () => dlePick(dleOpen($user, $news), $file)->call('save'), report: false);
        expect([...dleFiles($post), ...dleFiles($news)])->toBe([]);
        expect(fn () => dleOpen($user, $post)->set('legalFiles', [$file->ulid]))->toThrow(CannotUpdateLockedPropertyException::class);
        dleOpen(dleUser('media.view'), $post)->call('openLegalPicker')->assertForbidden();
    });
});

it('reads no document file for a post of another section', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $news = dlePost(dleSection('posts'));
        DB::flushQueryLog();
        DB::enableQueryLog();
        dleOpen($user, $news);
        $asked = array_filter(DB::getQueryLog(), static fn (array $q): bool => in_array(LegalDocumentFiles::COLLECTION, $q['bindings'], true));
        DB::disableQueryLog();
        expect($asked)->toBe([]);
    });
});

it('leads to the name of the card where the file is only read in another language, and says which version chooses it', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function (): void {
        app(SiteLocale::class)->forget();
        $post = dlePost(dleSection());
        $post->translations()->create(['locale' => 'en', 'title' => 'Catalogue EN', 'slug' => 'tl-en', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $source = LangBar::name('vi');

        $editor = Livewire::actingAs(dleUser())->test(Editor::class, ['ulid' => $post->ulid, 'locale' => 'en'])
            ->assertDontSeeHtml('data-legal-source')
            ->call('publish')->assertHasErrors('legalFiles')
            ->assertSee("Tệp được chọn ở bản {$source}, ngôn ngữ mặc định của website")
            ->assertSeeHtml('id="entry-legal-files-h" tabindex="-1"')
            ->assertSeeHtml('data-legal-source')->assertSee('Mở bản '.$source)
            ->assertSeeHtml('href="'.route('admin.entries.edit', ['ulid' => $post->ulid]).'"');
        expect(dleFocus($editor))->toContain('entry-legal-files-h')->not->toContain('entry-legal-add')
            ->and($post->fresh()->status)->toBe('draft');
    });
});

it('leads to the name of the card while the edits of a live document wait for approval', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $post = dleLiveBare(dleSection());
        $editor = dleOpen(dleUser('entries.publish'), $post)->call('publish')->assertHasErrors('legalFiles')->assertDontSeeHtml('data-legal-source');
        expect(dleFocus($editor))->toContain('entry-legal-files-h')->not->toContain('entry-legal-add');

        $own = dleOpen(dleUser(), $post)->call('publish')->assertHasErrors('legalFiles');
        expect(dleFocus($own))->toContain('entry-legal-add');
    });
});

it('does not schedule a document without a file', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $post = dlePost(dleSection());
        dleOpen(dleUser(), $post)->set('statusTo', 'scheduled')->call('save')
            ->assertHasErrors('legalFiles')->assertSee('Chưa đăng được: tài liệu chưa có tệp.');
        expect($post->fresh()->status)->toBe('draft');
    });
});

it('says under the time that a colleague took the file off since, and leaves the draft as it is', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dlePost(dleSection());
        app(LegalDocumentFiles::class)->attachOne($post, dleFile('catalogue')->ulid, $user);
        $editor = dleOpen($user, $post);
        app(LegalDocumentFiles::class)->attachOne($post->fresh(), null, $user);

        $editor->set('statusTo', 'scheduled')->set('scheduleAt', dleTime(3))->call('save')
            ->assertHasErrors('scheduleAt')->assertHasNoErrors('workflow')->assertSee('Chưa đăng được: tài liệu chưa có tệp.');
        expect($editor->errors()->first('scheduleAt'))->toBe(__('document_library.ed_no_file'))
            ->and($post->fresh()->only(['status', 'published_at']))->toBe(['status' => 'draft', 'published_at' => null]);
    });
});

it('keeps the time of a scheduled document whose file is gone, and says so', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dleScheduledBare($user);
        $says = 'Chưa đăng và chưa đổi được giờ đăng vì tài liệu chưa có tệp. Giờ đã hẹn vẫn giữ nguyên, nhưng đến giờ đó tài liệu chỉ lên website khi đã có tệp. Hãy chọn tệp rồi thử lại.';

        $editor = dleOpen($user, $post)->set('scheduleAt', dleTime(5))->call('save')
            ->assertHasErrors('scheduleAt')->assertHasNoErrors('workflow')->assertSee('Chưa lưu được: tài liệu chưa có tệp nên chưa đổi được giờ đăng.')->assertDontSee('bản nháp vẫn được giữ');
        expect($editor->errors()->first('scheduleAt'))->toBe('Chưa lưu được: tài liệu chưa có tệp nên chưa đổi được giờ đăng. Giờ đã hẹn vẫn giữ nguyên. Hãy chọn tệp rồi lưu lại; những gì bạn sửa vẫn còn trên màn hình.');

        $editor = dleOpen($user, $post)->call('publish')->assertHasErrors('legalFiles');
        expect($editor->errors()->first('legalFiles'))->toBe($says)
            ->and($post->fresh()->status)->toBe('scheduled')
            ->and($post->fresh()->published_at?->equalTo($post->published_at))->toBeTrue();
    });
});

it('asks for the file before another time is saved, so nothing is stored and the file taken off can be put back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dlePost(dleSection());
        $file = dleFile('catalogue');
        app(LegalDocumentFiles::class)->attachOne($post, $file->ulid, $user);
        app(TransitionEntryStatus::class)->handle($post->fresh(), EntryStatus::Scheduled, $user, now()->addDays(2));
        $at = $post->fresh()->published_at;

        $editor = dleOpen($user, $post)->set('title', 'Tên mới')->call('dropLegalFile', $file->ulid)->set('scheduleAt', dleTime(5))->call('save')
            ->assertHasErrors('scheduleAt')->assertSet('saveFailed', true)->assertSeeHtml('id="entry-legal-undo"');
        expect($editor->errors()->first('scheduleAt'))->toBe(__('document_library.ed_time_no_file'))
            ->and(dleFiles($post))->toBe([$file->ulid])
            ->and($post->translations()->value('title'))->toBe('Catalogue')
            ->and($post->fresh()->published_at?->equalTo($at))->toBeTrue();

        $editor->call('undoLegalFile')->assertSet('legalFiles', [$file->ulid])->call('save')->assertHasNoErrors();
        expect(dleFiles($post))->toBe([$file->ulid])
            ->and($post->translations()->value('title'))->toBe('Tên mới')
            ->and($post->fresh()->published_at?->greaterThan($at))->toBeTrue();
    });
});

it('names the version that chooses the file of a scheduled document, in another language', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function (): void {
        app(SiteLocale::class)->forget();
        $user = dleUser();
        $post = dleScheduledBare($user);
        $post->translations()->create(['locale' => 'en', 'title' => 'Catalogue EN', 'slug' => 'tl-en', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $source = LangBar::name('vi');

        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $post->ulid, 'locale' => 'en'])->call('publish')->assertHasErrors('legalFiles')
            ->assertSee("Giờ đã hẹn vẫn giữ nguyên, nhưng đến giờ đó tài liệu chỉ lên website khi đã có tệp. Tệp được chọn ở bản {$source}, ngôn ngữ mặc định của website.");
        expect($post->fresh()->status)->toBe('scheduled');

        // another time is asked for in that language too
        $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $post->ulid, 'locale' => 'en'])->set('scheduleAt', dleTime(5))->call('save')->assertHasErrors('scheduleAt');
        expect($editor->errors()->first('scheduleAt'))->toBe(__('document_library.ed_time_no_file_lang', ['lang' => $source]))
            ->and($post->fresh()->published_at?->equalTo($post->published_at))->toBeTrue();
    });
});

it('leaves the answer to the plan when a scheduled post is filed under a library it does not give, before a missing file is told', function (): void {
    deleteAllPlans();
    $plan = (int) DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'dle-khong-tai-lieu', 'name' => 'Gói', 'is_active' => true, 'is_free' => false, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'sections.services', 'value' => 'true']);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
    config(['tenancy.writes_by_plan' => true]);
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $library = dleSection();
        $post = dlePost(dleSection('services'));
        app(TransitionEntryStatus::class)->handle($post->fresh(), EntryStatus::Scheduled, $user, now()->addDays(2));
        $at = $post->fresh()->published_at;

        dleOpen($user, $post->fresh())->set('categoryId', $library->id)->set('scheduleAt', dleTime(5))->call('save')
            ->assertDontSee('tài liệu chưa có tệp nên chưa đổi được giờ đăng')
            ->assertSee(__('entries.err_plan_section_read_only', ['section' => 'Mục '.DocumentLibrary::KEY]));
        expect($post->fresh()->published_at?->equalTo($at))->toBeTrue();
    });
})->after(fn () => deleteAllPlans());

it('saves the words of a scheduled document that has no time stored', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $post = dleScheduledBare($user);
        Entry::query()->whereKey($post->id)->update(['published_at' => null]);

        $editor = dleOpen($user, $post->fresh())->set('title', 'Tên mới')->call('save')->assertHasErrors('scheduleAt');
        expect($editor->errors()->first('scheduleAt'))->toBe(__('document_library.no_file'))
            ->and($post->translations()->value('title'))->toBe('Tên mới')
            ->and($post->fresh()->published_at)->toBeNull();
    });
});

it('goes to review without a file, and past the review only with one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = User::factory()->create();
        grantRole($user, 'dle-reviewer', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit', 'entries.review', 'entries.approve', 'media.view', 'media.upload']);
        $post = dlePost(dleSection());
        app(InstantiateWorkflow::class)->handle('admin_approval', DocumentLibrary::KEY, active: true);

        $editor = dleOpen($user->fresh(), $post)->call('applyTransition', 'submit')->assertHasNoErrors();
        expect($post->fresh()->workflow_state)->toBe('pending');
        $editor->call('applyTransition', 'approve')->assertHasErrors('legalFiles');
        expect($post->fresh()->workflow_state)->toBe('pending')->and(dleFocus($editor))->toContain('entry-legal-add');

        dlePick($editor, dleFile('catalogue'))->call('applyTransition', 'approve')->assertHasNoErrors();
        expect($post->fresh()->status)->toBe('published');
    });
});

it('counts the file chosen in the default language while the form of another language was open', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function (): void {
        app(SiteLocale::class)->forget();
        $user = dleUser();
        $post = dleLiveBare(dleSection());
        $post->translations()->create(['locale' => 'en', 'title' => 'Catalogue EN', 'slug' => 'tl-en', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Text.</p>']]]]]);

        $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $post->ulid, 'locale' => 'en'])
            ->call('publish')->assertHasErrors('legalFiles');
        app(LegalDocumentFiles::class)->attachOne($post->fresh(), dleFile('moi')->ulid, $user);
        $editor->call('publish')->assertHasNoErrors('legalFiles');
        expect($post->fresh()->translationFor('en')?->status)->toBe('published');
    });
});

it('lets go of an undo offer that does not hold the files', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $post = dlePost(dleSection());
        $editor = dlePick(dleOpen(dleUser(), $post), $file = dleFile('mot'));
        $editor->instance()->legalUndo = ['name' => 'mot.pdf'];
        $editor->instance()->undoLegalFile();
        expect($editor->instance()->legalUndo)->toBeNull()->and($editor->instance()->legalFiles)->toBe([$file->ulid]);
    });
});

it('does not take a live post of another section into the library through the form', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $news = dleSection('posts');
        $library = dleSection();
        $post = dlePost($news);
        app(PublishEntry::class)->handle($post, 'vi', $user);

        dleOpen($user, $post->fresh())->set('categoryId', $library->id)->call('save')
            ->assertHasErrors('categoryId');
        expect($post->fresh()->primaryCategory()?->id)->toBe($news->id);
    });
});

it('tells how to bring a live post of another section into the library, where its file is chosen', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $library = dleSection();
        $post = dlePost(dleSection('posts'));
        app(PublishEntry::class)->handle($post->fresh(), 'vi', $user);

        $editor = dleOpen($user, $post->fresh())->call('moveToSection', DocumentLibrary::KEY, $library->ulid)->assertHasErrors('move');
        expect($editor->errors()->first('move'))->toContain('Hãy gỡ bài khỏi website, chuyển mục, chọn tệp rồi đăng lại.')
            ->and($post->fresh()->status)->toBe('published');
    });
});

it('leaves no hidden annex behind when the file is taken off, and puts back exactly what was there', function (): void {
    DB::connection('pgsql_admin')->table('site_features')->upsert([['site_id' => 1, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at']);
    app(Tenancy::class)->enter(1, function (): void {
        $user = dleUser();
        $library = dleSection();
        $post = dlePost(dleSection(LegalDocumentSection::KEY));
        $this->actingAs($user);
        $all = [dleFile('chinh')->ulid, dleFile('phu-luc-1')->ulid, dleFile('phu-luc-2')->ulid];
        app(LegalDocumentFiles::class)->sync($post, $all, $user);
        app(MoveEntryToSection::class)->handle($post->fresh(), DocumentLibrary::KEY, $library, $user, 'vi');

        $editor = dleOpen($user, $post->fresh())->assertSet('legalFiles', [$all[0]])
            ->assertSee('chinh.pdf')->assertDontSee('phu-luc-1.pdf')
            ->call('dropLegalFile', $all[0])->assertSet('legalFiles', [])->assertDontSee('phu-luc-1.pdf')
            ->call('undoLegalFile')->assertSet('legalFiles', [$all[0]])->call('save')->assertHasNoErrors();
        expect(dleFiles($post))->toBe($all);

        $editor->call('dropLegalFile', $all[0])->call('save')->assertHasNoErrors();
        expect(dleFiles($post))->toBe([]);
    });
});
