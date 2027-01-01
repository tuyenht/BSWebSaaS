<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Entries\PageFrameNames;
use App\Modules\Admin\Support\Entries\PendingChangeDiff;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale as SiteLocaleRow;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Rendering\PageFrame;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;

/*
 * «Khung trang» in the page editor: the select of «Thuộc tính trang» (board 07) and the builder's card
 * (board 27) set one value, kept in the page's meta with every other key left as it is, shared by every
 * language. The server judges each pick; the save, the pending change, the versions, the overwrite
 * question, a form kept on the device and «Hoàn tác» all carry it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    // every header and footer the frame knows, as once the website's pages are drawn with each of them
    config()->set('storefront.page_frame', ['head' => PageFrame::HEADS, 'foot' => PageFrame::FOOTS]);
});

function pgFrEdMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish'], string $role = 'frame-editor'): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role.'-'.count($permissions), $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** A draft page of site 1 with these blocks and this meta. */
function pgFrEdPage(array $blocks = [], array $meta = [], ?PageKind $kind = null, string $slug = 'khuyen-mai'): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => $meta, 'page_kind' => $kind, 'template_override' => PageKind::templateOf($kind)]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Khuyến mãi', 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $page->fresh() ?? $page;
}

/** @return list<array{type: string, props: array<string, mixed>}> */
function pgFrEdBlocks(string ...$headings): array
{
    return array_map(static fn (string $heading): array => ['type' => 'about', 'props' => ['heading' => $heading]], $headings);
}

function pgFrEdForm(User $user, Entry $page, array $with = [])
{
    return Livewire::actingAs($user)->test(Editor::class, ['ulid' => $page->ulid] + $with);
}

it('offers the six frames on a page and stores each one\'s own parts only, every other key of the meta kept', function (string $name, array $stored): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user, $name, $stored): void {
        $from = $name === 'site' ? ['frame' => ['head' => 'none']] : [];
        $page = pgFrEdPage(meta: ['image_url' => 'ri-tools', 'note' => 'giữ'] + $from);
        $form = pgFrEdForm($user, $page)
            ->assertSeeHtml('data-frame-field')
            ->assertSee('Loại trang, khung trang, trang cha')
            ->assertSeeInOrder(['Theo website', 'Ảnh tràn lên đầu trang', 'Trang quảng cáo', 'Trang trống', 'Một trang cuộn', 'Có cột bên'])
            ->call('pickPageFrame', $name)
            ->assertHasNoErrors()
            ->assertSet('pageFramePick', $name)
            ->assertSee(PageFrameNames::text($name))
            ->call('save')
            ->assertHasNoErrors();
        $meta = $page->fresh()->meta;
        expect($meta['frame'] ?? null)->toEqual($stored === [] ? null : $stored)
            ->and($meta)->toHaveKey('note', 'giữ')->toHaveKey('image_url', 'ri-tools')
            ->and(array_key_exists('frame', $meta))->toBe($stored !== [])
            // saved, and read again the same
            ->and($form->get('pageFrame'))->toBe($form->get('pageFrameLoaded'))
            ->and(pgFrEdForm($user, $page)->get('pageFramePick'))->toBe($name);
    });
})->with([
    ['site', []], ['over', ['head' => 'over']], ['ads', ['head' => 'mini', 'foot' => 'mini']],
    ['blank', ['head' => 'none', 'foot' => 'none']], ['one', ['toc' => true]], ['side', ['side' => 'right']],
]);

it('offers only the headers and footers the website is really drawn with, and still names the one a page holds', function (): void {
    config()->set('storefront.page_frame', (require config_path('storefront.php'))['page_frame']);
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $form = pgFrEdForm($user, pgFrEdPage(pgFrEdBlocks('Một')))->call('openBuilder');
        foreach (PageFrame::PRESETS as $name => $own) {
            $frame = PageFrame::read($own);
            $drawn = in_array($frame['head'], PageFrame::drawn('head'), true) && in_array($frame['foot'], PageFrame::drawn('foot'), true);
            $drawn ? $form->assertSeeHtml('data-frame-pick="'.$name.'"')->assertSeeHtml('<option value="'.$name.'"') : $form->assertDontSeeHtml('data-frame-pick="'.$name.'"')->assertDontSeeHtml('<option value="'.$name.'"');
            $before = $form->get('pageFrame');
            $drawn ? $form->call('pickPageFrame', $name)->assertHasNoErrors() : $form->call('pickPageFrame', $name)->assertHasErrors('pageFrame')->assertSet('pageFrame', $before);
        }
        foreach (['head' => PageFrame::HEADS, 'foot' => PageFrame::FOOTS] as $part => $values) {
            foreach ($values as $value) {
                in_array($value, PageFrame::drawn($part), true)
                    ? $form->call('setPageFrame', $part, $value)->assertHasNoErrors()
                    : $form->call('setPageFrame', $part, $value)->assertHasErrors('pageFrame');
            }
        }

        config()->set('storefront.page_frame', ['head' => ['site'], 'foot' => ['site']]);
        $form = pgFrEdForm($user, pgFrEdPage(pgFrEdBlocks('Một'), ['frame' => ['head' => 'mini', 'foot' => 'mini']], slug: 'da-co'))->call('openBuilder');
        expect($form->html())->toMatch('~<option value="ads"[^>]*selected~')->toMatch('~data-frame-part="head"(?:(?!</select>).)*value="mini"[^>]*selected~s');
    });
});

it('counts a pick as one unsaved change, none on a form just opened, and none once picked back', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $form = pgFrEdForm($user, pgFrEdPage(meta: ['frame' => ['toc' => true]]));
        $differs = fn (): bool => $form->get('saved')['pageFrame'] !== json_encode($form->get('pageFrame'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        expect($differs())->toBeFalse();
        $form->call('pickPageFrame', 'ads');
        expect($differs())->toBeTrue();
        $form->call('pickPageFrame', 'one');
        expect($differs())->toBeFalse();
    });
});

it('sets one part at a time, each value its list holds, and shows a frame that is none of the six as a custom one', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = pgFrEdPage();
        pgFrEdForm($user, $page)
            ->assertDontSee('Tự chỉnh trong Trình dựng')
            ->call('setPageFrame', 'head', 'scroll')->call('setPageFrame', 'toc', '1')
            ->call('setPageFrame', 'side', 'left')->call('setPageFrame', 'side_from', 'shared')
            ->assertHasNoErrors()
            ->assertSet('pageFramePick', 'custom')
            ->assertSee('Tự chỉnh trong Trình dựng')
            ->call('save')->assertHasNoErrors();
        expect($page->fresh()->meta['frame'])->toMatchArray(['head' => 'scroll', 'toc' => true, 'side' => 'left', 'side_from' => 'shared'])
            // a ready-made choice keeps where the column reads from
            ->and(pgFrEdForm($user, $page)->call('pickPageFrame', 'side')->get('pageFrame'))->toMatchArray(['head' => 'site', 'side' => 'right', 'side_from' => 'shared']);
    });
});

it('refuses what is no frame and changes nothing', function (string $method, array $arguments): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user, $method, $arguments): void {
        $form = pgFrEdForm($user, pgFrEdPage(meta: ['frame' => ['head' => 'mini']]));
        $before = $form->get('pageFrame');
        $form->call($method, ...$arguments)->assertHasErrors('pageFrame')->assertSet('pageFrame', $before);
    });
})->with([
    ['pickPageFrame', ['custom']], ['pickPageFrame', [['site']]], ['pickPageFrame', [null]],
    ['setPageFrame', ['head', 'evil']], ['setPageFrame', ['toc', 'yes']], ['setPageFrame', ['evil', 'site']],
    ['setPageFrame', [['head'], 'site']], ['setPageFrame', ['foot', ['none']]],
]);

it('never takes the frame from the browser itself', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, fn () => pgFrEdForm($user, pgFrEdPage())->set('pageFrame', ['head' => 'none']));
})->throws(CannotUpdateLockedPropertyException::class);

it('asks the policy on each pick', function (string $method, array $arguments): void {
    $own = pgFrEdMember(['entries.view', 'entries.create', 'entries.edit.own'], 'frame-author');
    app(Tenancy::class)->enter(1, function () use ($own, $method, $arguments): void {
        $mine = pgFrEdPage();
        $mine->update(['author_id' => $own->id]);
        $form = pgFrEdForm($own, $mine);
        $mine->update(['author_id' => null]);
        $form->call($method, ...$arguments)->assertForbidden();
    });
})->with([['pickPageFrame', ['ads']], ['setPageFrame', ['head', 'none']], ['toggleContentsEntry', [0, 'x']]]);

it('keeps the Home page\'s footer: «Trang trống» is not in the select, off in the card, and never accepted', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $home = pgFrEdPage(pgFrEdBlocks('Một'), ['frame' => ['foot' => 'none']], slug: 'home');
        $form = pgFrEdForm($user, $home)
            ->assertDontSeeHtml('<option value="blank"')
            // stored before the page was the Home page: read as the website's
            ->assertSet('pageFramePick', 'site')
            ->call('pickPageFrame', 'blank')->assertHasErrors('pageFrame')
            ->call('setPageFrame', 'foot', 'none')->assertHasErrors('pageFrame')
            ->assertSet('pageFramePick', 'site')
            ->call('openBuilder')
            ->assertSee('Trang chủ phải giữ thông tin công ty');
        expect($form->html())->toMatch('~data-frame-pick="blank"\s+aria-pressed="false"\s+disabled~')
            ->toMatch('~data-frame-part="foot"(?:(?!</select>).)*value="mini"~s')
            ->not->toMatch('~data-frame-part="foot"(?:(?!</select>).)*value="none"~s');
    });
});

it('draws the card in the open: it wears no class of the builder\'s preview frames, which are hidden until drawn', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $html = pgFrEdForm($user, pgFrEdPage(pgFrEdBlocks('Một')))->call('openBuilder')->html();
        expect($html)->toContain('data-frame-card')->and(preg_match_all('~<(\w+)\b[^>]*\sclass="(?:[^"]*\s)?pb-fr(?:\s[^"]*)?"~', $html, $worn))->toBe(2);
        expect($worn[1])->toBe(['iframe', 'iframe']);
    });
});

it('offers a legal text no contents bar and no side column', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = pgFrEdPage(pgFrEdBlocks('Một'), kind: PageKind::Legal);
        pgFrEdForm($user, $page)->call('openBuilder')
            ->assertSeeHtml('data-frame-pick="ads"')->assertDontSeeHtml('data-frame-pick="one"')->assertDontSeeHtml('data-frame-pick="side"')
            ->assertSeeHtml('data-frame-part="foot"')->assertDontSeeHtml('data-frame-part="toc"')->assertDontSeeHtml('data-frame-part="side"')
            ->call('pickPageFrame', 'one')->assertHasErrors('pageFrame')
            ->call('setPageFrame', 'side', 'left')->assertHasErrors('pageFrame')
            ->assertSet('pageFramePick', 'site');
    });
});

it('leaves the frame to the website\'s default language, and stores nothing from another one', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        SiteLocaleRow::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
        $page = pgFrEdPage(meta: ['frame' => ['toc' => true]]);
        $page->translations()->create(['locale' => 'en', 'title' => 'Sale', 'slug' => 'sale', 'status' => 'draft', 'body' => ['blocks' => []]]);

        $form = pgFrEdForm($user, $page, ['locale' => 'en'])
            ->call('pickPageFrame', 'blank')->assertSet('pageFramePick', 'one')->assertDispatched('bs-toast')
            ->call('setPageFrame', 'head', 'none')->assertSet('pageFramePick', 'one')
            ->call('restoreKept', ['pageFrame' => ['head' => 'none']])->assertSet('pageFramePick', 'one');
        expect($form->html())->toMatch('~<select id="entry-frame"[^>]*\sdisabled~');
        $form->set('title', 'Big sale')->call('save')->assertHasNoErrors();
        expect($page->fresh()->meta['frame'])->toBe(['toc' => true]);

        // changed meanwhile in the default language, its kind too: a save here writes neither, so it asks nothing
        $form = pgFrEdForm($user, $page, ['locale' => 'en']);
        $page->fresh()->update(['meta' => ['frame' => ['side' => 'left']], 'page_kind' => PageKind::Legal]);
        $form->set('title', 'Bigger sale')->call('save')->assertHasNoErrors()->assertSet('stale', null);
        expect($page->fresh()->meta['frame'])->toBe(['side' => 'left'])
            ->and($page->fresh()->page_kind)->toBe(PageKind::Legal);
    });
});

it('gives a post no frame: not shown, not set, not written', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Máy phay', 'slug' => 'may-phay', 'status' => 'draft', 'body' => ['blocks' => pgFrEdBlocks('Một')]]);
        $post->assignCategories([$category->id]);

        pgFrEdForm($user, $post)->assertSet('pageFrame', [])->assertDontSeeHtml('data-frame-field')
            ->call('openBuilder')->assertDontSeeHtml('data-frame-card')
            ->call('restoreKept', ['pageFrame' => ['head' => 'none']])->assertSet('pageFrame', [])
            ->set('title', 'Máy phay mới')->call('save')->assertHasNoErrors();
        expect($post->fresh()->meta)->not->toHaveKey('frame');
        pgFrEdForm($user, $post)->call('pickPageFrame', 'ads')->assertNotFound();
        pgFrEdForm($user, $post)->call('setPageFrame', 'head', 'none')->assertNotFound();
    });
});

it('holds a changed frame alone in the pending change: visitors keep theirs until it is applied', function (): void {
    $publisher = pgFrEdMember();
    $writer = pgFrEdMember(['entries.view', 'entries.edit.any'], 'frame-writer');
    app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
        $page = pgFrEdPage(pgFrEdBlocks('Một'), ['note' => 'giữ']);
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $publisher);

        // picked and picked back: nothing to hold
        pgFrEdForm($writer, $page)->call('pickPageFrame', 'ads')->call('pickPageFrame', 'site')->call('save')->assertHasNoErrors();
        expect(EntryDraft::query()->where('entry_id', $page->id)->exists())->toBeFalse();

        pgFrEdForm($writer, $page)->call('pickPageFrame', 'ads')->call('save')->assertHasNoErrors()
            ->assertDispatched('bs-toast', text: __('entries.chg.t_saved'));
        $live = $page->fresh();
        $change = EntryDraft::query()->where('entry_id', $page->id)->firstOrFail();
        expect($live->meta)->not->toHaveKey('frame')
            ->and($change->content['shared']['meta'] ?? null)->toMatchArray(['note' => 'giữ', 'frame' => ['head' => 'mini', 'foot' => 'mini']]);

        $diff = app(PendingChangeDiff::class)->between($live, $change, $live->translations()->get()->keyBy('locale'), null, fn (array $ids): array => [], ['vi'], MediaRefs::rows([]));
        expect(collect($diff['rows'])->firstWhere('label', 'Khung trang'))->toMatchArray(['now' => 'Trang quảng cáo', 'seen' => 'Theo website']);

        // a text edit on top keeps the frame the change holds
        pgFrEdForm($writer, $page)->assertSet('pageFramePick', 'ads')->set('title', 'Khuyến mãi lớn')->call('save')->assertHasNoErrors();
        expect(EntryDraft::query()->where('entry_id', $page->id)->firstOrFail()->content['shared']['meta']['frame'] ?? null)->toMatchArray(['head' => 'mini', 'foot' => 'mini']);

        pgFrEdForm($publisher, $page)->assertSet('pageFramePick', 'ads')->call('askApplyChange')->call('applyChange')->assertHasNoErrors();
        expect($page->fresh()->meta)->toMatchArray(['note' => 'giữ', 'frame' => ['head' => 'mini', 'foot' => 'mini']]);
    });
});

it('keeps the frame in each version, shows it beside the form, and a restore puts it back', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = pgFrEdPage(pgFrEdBlocks('Một'), ['frame' => ['head' => 'none', 'foot' => 'none']]);
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $user);
        $page = $page->fresh();
        app(RecordEntryRevision::class)->forLocale($page, $page->translationFor('vi'), RevisionKind::Edit, $user);
        $version = EntryRevision::query()->where('entry_id', $page->id)->orderByDesc('id')->firstOrFail();

        pgFrEdForm($user, $page)->call('pickPageFrame', 'site')->call('save')->assertHasNoErrors();
        expect($page->fresh()->meta)->not->toHaveKey('frame');

        $view = pgFrEdForm($user, $page)->call('viewRevision', $version->ulid)->get('revView');
        expect(collect($view['fields'])->firstWhere('label', 'Khung trang'))->toMatchArray(['value' => 'Trang trống', 'now' => 'Theo website', 'differs' => true]);

        app(RestoreEntryRevision::class)->handle($version->fresh(), $user);
        expect($page->fresh()->meta['frame'])->toMatchArray(['head' => 'none', 'foot' => 'none']);
    });
});

it('asks before writing over a frame another member saved meanwhile, naming «Khung trang» by what each side has', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = pgFrEdPage();
        $form = pgFrEdForm($user, $page);
        $page->update(['meta' => ['frame' => ['head' => 'scroll', 'toc' => true]]]);
        $form->call('pickPageFrame', 'ads')->call('save');
        expect(collect($form->get('stale')['rows'] ?? [])->firstWhere('label', 'Khung trang'))
            ->toMatchArray(['mine' => 'Trang quảng cáo', 'theirs' => 'Đầu trang: Chỉ hiện khi khách cuộn xuống · Thanh mục lục: Có, đi tới từng khối']);

        // a frame two members did not touch is no question and stays
        pgFrEdForm($user, $page)->set('title', 'Tên mới')->call('save')->assertHasNoErrors()->assertSet('stale', null);
        expect($page->fresh()->meta['frame'])->toMatchArray(['head' => 'scroll', 'toc' => true]);
    });
});

it('leaves the frame as stored when a form opened before the field existed is saved', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = pgFrEdPage();
        $form = pgFrEdForm($user, $page);
        // another member sets it meanwhile
        $page->update(['meta' => ['frame' => ['toc' => true]]]);

        $snapshot = $form->snapshot;
        unset($snapshot['checksum'], $snapshot['data']['pageFrame'], $snapshot['data']['pageFrameLoaded'], $snapshot['data']['pageFramePick'], $snapshot['data']['storedPrint'][0]['frame']);
        $snapshot['checksum'] = Checksum::generate($snapshot);
        $form->snapshot = $snapshot;

        $form->set('title', 'Tên mới')->call('pickPageFrame', 'ads')->assertSet('pageFrame', [])
            ->call('save')->assertHasNoErrors()->assertSet('stale', null);
        expect($page->fresh()->meta['frame'])->toBe(['toc' => true])
            ->and($page->fresh()->translationFor('vi')?->title)->toBe('Tên mới');
    });
});

it('puts back a frame kept on this device as a frame, whatever it holds', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        pgFrEdForm($user, pgFrEdPage())
            ->call('restoreKept', ['pageFrame' => ['head' => 'mini', 'foot' => 'mini', 'toc' => false, 'side' => 'none', 'side_from' => 'group']])
            ->assertSet('pageFramePick', 'ads')
            ->call('restoreKept', ['title' => 'Không có khung'])->assertSet('pageFramePick', 'ads')
            ->call('restoreKept', ['pageFrame' => 'evil'])->assertSet('pageFramePick', 'ads')
            ->call('restoreKept', ['pageFrame' => ['head' => ['x'], 'toc' => 'yes', 'evil' => 1]])
            ->assertSet('pageFrame', PageFrame::SITE);
    });
});

it('takes a change of the frame as a step, and puts the frame back with the layout exactly', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $form = pgFrEdForm($user, pgFrEdPage(pgFrEdBlocks('Một', 'Hai')))->call('openBuilder');
        $start = [json_encode($form->get('blocks')), json_encode($form->get('pageFrame'))];
        $v = $form->get('layoutVersion');

        $form->call('pickPageFrame', 'blank')->assertSet('layoutVersion', $v + 1);
        $form->call('pickPageFrame', 'blank')->assertSet('layoutVersion', $v + 1);
        $form->call('removeBlock', 1);
        $now = $form->get('layoutVersion');

        // from a version the browser did not see: nothing goes back, the frame neither
        $form->call('restoreLayout', $start[0], $v, $start[1])->assertReturned(null)->assertSet('pageFramePick', 'blank');
        expect($form->get('blocks'))->toHaveCount(1);

        $form->call('restoreLayout', $start[0], $now, $start[1])->assertReturned($now + 1)->assertSet('pageFramePick', 'site');
        expect(json_encode($form->get('blocks')))->toBe($start[0])
            ->and(json_encode($form->get('pageFrame')))->toBe($start[1]);

        // the frame alone is a step too; a step without one leaves it, and a malformed one is no frame
        $form->call('restoreLayout', $start[0], $now + 1, '{"head":"mini","foot":"mini"}')->assertReturned($now + 2)->assertSet('pageFramePick', 'ads');
        $form->call('restoreLayout', $start[0], $now + 2)->assertReturned($now + 2)->assertSet('pageFramePick', 'ads');
        $form->call('restoreLayout', $start[0], $now + 2, '{')->assertSet('pageFramePick', 'ads');
    });
});

it('draws the card with the frame pressed, its parts, and the header and footer screen only for who may open it', function (): void {
    $user = pgFrEdMember();
    $owner = pgFrEdMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'settings.manage'], 'frame-owner');
    app(PlatformAccess::class)->onPlatform(fn () => $owner->assignRole('super_admin'));
    app(Tenancy::class)->enter(1, function () use ($user, $owner): void {
        $page = pgFrEdPage(pgFrEdBlocks('Một'));
        $form = pgFrEdForm($user, $page)->assertDontSeeHtml('data-frame-card')->call('openBuilder')
            ->assertSeeHtml('data-frame-card')->assertDontSee('Đang tự chỉnh')->assertDontSee('Cột bên lấy từ')
            ->assertDontSee('Sửa nội dung đầu trang, chân trang chung');
        expect($form->html())->toMatch('~data-frame-pick="site"\s+aria-pressed="true"~')->toMatch('~data-frame-pick="ads"\s+aria-pressed="false"~');
        $form->call('setPageFrame', 'side', 'left')->assertSee('Đang tự chỉnh')->assertSee('Cột bên lấy từ');

        pgFrEdForm($owner, $page)->call('openBuilder')->assertSee('Sửa nội dung đầu trang, chân trang chung')
            ->assertSeeHtml('href="'.route('admin.settings.chrome').'" target="_blank"');
    });
});

it('says what a visitor would not get from the frame with the page\'s own blocks', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $over = 'Khối đầu tiên không phải ảnh lớn';
        $dead = 'khách vào sẽ không có lối đi tiếp';
        $text = pgFrEdForm($user, pgFrEdPage(pgFrEdBlocks('Một', 'Hai')))->call('openBuilder')
            ->assertDontSee($over)
            ->call('pickPageFrame', 'over')->assertSee($over)
            ->call('pickPageFrame', 'blank')->assertSee($dead)->assertDontSee($over)
            ->call('pickPageFrame', 'one')->assertSee('Mục lục cần ít nhất 3 khối có tiêu đề. Hiện có 2')->assertDontSee($dead);
        $text->set('blocks.1.props.nav_hide', 'yes')->assertSee('Hiện có 1');

        // a wide photo first, its button, and a slide's: the header can lie over it and there is a way on
        foreach ([
            ['type' => 'hero', 'props' => ['heading' => 'Ảnh', 'cta_label' => 'Xem', 'cta_url' => '/san-pham']],
            ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Ảnh', 'cta_label' => 'Xem', 'cta_url' => '/san-pham']]]],
            ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay', 'button_label' => 'Gọi', 'button_url' => '/lien-he']],
        ] as $n => $block) {
            pgFrEdForm($user, pgFrEdPage([$block, ...pgFrEdBlocks('Một')], slug: 'trang-'.$n))->call('openBuilder')
                ->call('pickPageFrame', 'over')->assertDontSee($over)
                ->call('pickPageFrame', 'blank')->assertDontSee($dead);
        }
    });
});

it('calls a page with neither header nor footer a dead end only when no block of it leads on', function (array $block, bool $deadEnd): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user, $block, $deadEnd): void {
        $dead = 'khách vào sẽ không có lối đi tiếp';
        $form = pgFrEdForm($user, pgFrEdPage([$block, ...pgFrEdBlocks('Một')]))->call('openBuilder')->call('pickPageFrame', 'blank');
        $deadEnd ? $form->assertSee($dead) : $form->assertDontSee($dead);
    });
})->with([
    'a form' => [['type' => 'form', 'props' => ['heading' => 'Liên hệ']], false],
    'a button to a page' => [['type' => 'hero', 'props' => ['heading' => 'H', 'cta_label' => 'Xem', 'cta_url_do' => ['k' => 'page', 'page' => '01HZZZZZZZZZZZZZZZZZZZZZZZ']]], false],
    'a button that calls' => [['type' => 'hero', 'props' => ['heading' => 'H', 'cta_label' => 'Gọi', 'cta_url_do' => ['k' => 'tel', 'phone' => '0900000000']]], false],
    'a button in a column' => [['type' => 'columns', 'props' => ['items' => [['kind' => 'button', 'col' => '1', 'label' => 'Xem', 'url' => '/x']]]], false],
    'a card that links' => [['type' => 'features', 'props' => ['heading' => 'F', 'items' => [['title' => 'X', 'url' => '/x']]]], false],
    'a button that names nothing yet' => [['type' => 'hero', 'props' => ['heading' => 'H', 'cta_label' => 'Xem', 'cta_url_do' => ['k' => 'page', 'page' => '']]], true],
    'a button emptied, with an older address left' => [['type' => 'hero', 'props' => ['heading' => 'H', 'cta_label' => 'Xem', 'cta_url' => '/x', 'cta_url_do' => ['k' => 'page', 'page' => '']]], true],
    'a video, whose address is no link' => [['type' => 'video', 'props' => ['heading' => 'V', 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']], true],
    'a photo kept by its address' => [['type' => 'hero', 'props' => ['heading' => 'H', 'image_url' => '/images/a.jpg']], true],
    'a closing call without a button' => [['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']], true],
    'a link in a text' => [['type' => 'richtext_html', 'props' => ['html' => '<p><a href="/lien-he">Liên hệ</a></p>']], false],
    'a text without a link' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Liên hệ</p>']], true],
    'a list of posts' => [['type' => 'entry_grid', 'props' => ['heading' => 'Tin']], false],
    'a list of products' => [['type' => 'product_grid', 'props' => ['heading' => 'SP']], false],
    'a slider beside the website\'s categories' => [['type' => 'hero_slider', 'props' => ['cat_from' => 'cats', 'slides' => [['heading' => 'x']]]], false],
    'a slider alone' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'x']]]], true],
    'branches, which print no link' => [['type' => 'branches', 'props' => ['heading' => 'Chi nhánh']], true],
    'a contact block with a number' => [['type' => 'contact', 'props' => ['phone' => '0900 000 000']], false],
    'a contact block with an address alone' => [['type' => 'contact', 'props' => ['address' => '1 Phố Huế']], true],
    'a slider whose menu is not picked yet' => [['type' => 'hero_slider', 'props' => ['cat_from' => 'menu', 'slides' => [['heading' => 'x']]]], true],
    'a slider beside a menu' => [['type' => 'hero_slider', 'props' => ['cat_from' => 'menu', 'cat_menu' => '01hzzzzzzzzzzzzzzzzzzzzzzz', 'slides' => [['heading' => 'x']]]], false],
    'an advertising photo that links' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'x']], 'ads' => [['image_url' => '/images/a.jpg', 'url' => '/x']]]], false],
    'an advertising link without its photo' => [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'x']], 'ads' => [['alt' => 'Giảm giá', 'url' => '/x']]]], true],
    'a button without its text' => [['type' => 'hero', 'props' => ['heading' => 'H', 'cta_url' => '/x']], true],
    'a photo that links in a column' => [['type' => 'columns', 'props' => ['items' => [['kind' => 'image', 'col' => '1', 'image' => '/images/a.jpg', 'url' => '/x']]]], false],
    'a button turned into a text in a column' => [['type' => 'columns', 'props' => ['items' => [['kind' => 'text', 'col' => '1', 'text' => 'Chữ', 'label' => 'Xem', 'url' => '/x']]]], true],
    'a card that links, without a title' => [['type' => 'features', 'props' => ['items' => [['text' => 'Chữ', 'url' => '/x']]]], false],
    'a slide the page leaves out' => [['type' => 'hero_slider', 'props' => ['cat_from' => 'cats', 'slides' => [['cta_label' => 'Xem', 'cta_url' => '/x']]]], true],
    'two plans with a button' => [['type' => 'pricing', 'props' => ['plans' => [['name' => 'A', 'cta_label' => 'Chọn', 'cta_url' => '/x'], ['name' => 'B']]]], false],
    'a table of one named plan' => [['type' => 'pricing', 'props' => ['plans' => [['name' => 'A', 'cta_label' => 'Chọn', 'cta_url' => '/x'], ['name' => '']]]], true],
    'a card without a link' => [['type' => 'features', 'props' => ['heading' => 'F', 'items' => [['title' => 'X', 'url' => '']]]], true],
]);

it('says of a frame the website does not draw yet that visitors see the website\'s own', function (array $frame): void {
    $user = pgFrEdMember();
    config()->set('storefront.page_frame', ['head' => ['site', 'none'], 'foot' => ['site', 'none']]);
    app(Tenancy::class)->enter(1, function () use ($user, $frame): void {
        $page = pgFrEdPage(pgFrEdBlocks('Một'), ['frame' => $frame]);
        pgFrEdForm($user, $page)->assertSee('khách đang thấy đầu trang và chân trang chung của website')
            ->call('openBuilder')->assertSee('chưa áp dụng được: khách đang thấy phần chung của website')
            ->assertDontSee('Khối đầu tiên không phải ảnh lớn');
        expect($page->fresh()->meta)->toEqual(['frame' => $frame]);
    });
})->with([
    'a small header and footer' => [['head' => 'mini', 'foot' => 'mini']],
    'a header over the photo' => [['head' => 'over']],
]);

it('counts the side column as a way on', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => ['post_aside' => ['vi' => ['blocks' => [['type' => 'consult', 'props' => ['heading' => 'Cần tư vấn?']]]]]]]);
        pgFrEdForm($user, pgFrEdPage(pgFrEdBlocks('Một')))->call('openBuilder')
            ->call('pickPageFrame', 'blank')->assertSee('khách vào sẽ không có lối đi tiếp')
            ->call('setPageFrame', 'side', 'right')->call('setPageFrame', 'side_from', 'shared')->assertDontSee('khách vào sẽ không có lối đi tiếp');
    });
});

it('says when the side column has nothing to show, and no longer once it has', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $group = 'Chưa có trang đã đăng nào cùng nhóm với trang này';
        $shared = 'Cột này lấy nội dung ở «Cột bên của bài viết»';
        $page = pgFrEdPage(pgFrEdBlocks('Một'));
        $form = pgFrEdForm($user, $page)->call('openBuilder')->assertDontSee($group)
            ->call('pickPageFrame', 'side')->assertSee($group)->assertDontSee($shared)
            ->call('setPageFrame', 'side_from', 'shared')->assertSee($shared)->assertDontSee($group);

        $child = pgFrEdPage(pgFrEdBlocks('Hai'), slug: 'trang-con');
        $child->update(['parent_id' => $page->id, 'status' => 'published', 'published_at' => now()]);
        $child->translations()->update(['status' => 'published']);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/khuyen-mai/trang-con', 'entry_id' => $child->id]);
        $form->call('setPageFrame', 'side_from', 'group')->assertDontSee($group)->assertDontSee($shared);
    });
});

it('reads the website\'s own side column as a visitor gets it beside a page', function (array $blocks, bool $empty): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user, $blocks, $empty): void {
        $held = ContentBlock::query()->create(['key' => 'cot-ben', 'name' => 'Cột bên', 'region' => 'inline', 'status' => in_array('draft', $blocks, true) ? 'draft' : 'published']);
        $held->translations()->create(['locale' => 'vi', 'body' => ['blocks' => [['type' => 'consult', 'props' => ['heading' => 'Cần tư vấn?']]]]]);
        $list = array_map(static fn (string $type): array => in_array($type, ['draft', 'published'], true)
            ? ['type' => 'reusable_ref', 'props' => ['block' => $held->ulid]] : ['type' => strtok($type, ' '), 'props' => ['heading' => 'Khối', 'title' => 'Bảng giá', 'url' => str_ends_with($type, 'linked') ? '/bang-gia.pdf' : '']], $blocks);
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => ['post_aside' => ['vi' => ['blocks' => $list]]]]);

        $shared = 'Cột này lấy nội dung ở «Cột bên của bài viết»';
        $form = pgFrEdForm($user, pgFrEdPage(pgFrEdBlocks('Một')))->call('openBuilder')->call('pickPageFrame', 'side')->call('setPageFrame', 'side_from', 'shared');
        $empty ? $form->assertSee($shared) : $form->assertDontSee($shared);
    });
})->with([
    'only the newest posts, which a page has none of' => [['recent_posts', 'category_list'], true],
    'a shared block still a draft' => [['draft'], true],
    'a document card with no document yet' => [['file_card'], true],
    'a document card' => [['file_card linked'], false],
    'a shared block' => [['published'], false],
    'a box to ask for advice' => [['recent_posts', 'consult'], false],
]);

it('gives a shared block no row in the names of the contents bar, and its place keeps only which block it is', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $held = ContentBlock::query()->create(['key' => 'chung', 'name' => 'Khối chung', 'region' => 'inline', 'status' => 'published']);
        $held->translations()->create(['locale' => 'vi', 'body' => ['blocks' => pgFrEdBlocks('Trong khối')]]);
        $page = pgFrEdPage([...pgFrEdBlocks('Một'), ['type' => 'reusable_ref', 'props' => ['block' => $held->ulid]], ...pgFrEdBlocks('Hai')]);
        $form = pgFrEdForm($user, $page)->call('openBuilder')->call('pickPageFrame', 'one')
            ->assertSeeHtml('wire:model="blocks.0.props.nav_label"')->assertDontSeeHtml('wire:model="blocks.1.props.nav_label"')->assertSeeHtml('wire:model="blocks.2.props.nav_label"');
        $form->call('toggleContentsEntry', 1, $form->get('blocks')[1]['id']);
        expect($form->get('blocks')[1]['props'])->toBe(['block' => $held->ulid]);
        $form->call('save')->assertHasNoErrors();
    });
});

it('lists the sections of the contents bar with their short names, and hides and shows one by its id', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = pgFrEdPage([['type' => 'hero', 'props' => ['heading' => 'Ảnh mở đầu']], ...pgFrEdBlocks('Ưu điểm', 'Quy trình', 'Bảng giá')]);
        $form = pgFrEdForm($user, $page)->call('openBuilder')->assertDontSeeHtml('data-frame-contents')
            ->call('pickPageFrame', 'one')->assertSeeHtml('data-frame-contents')
            ->assertSee('Ẩn Ưu điểm khỏi mục lục')->assertDontSee('Ẩn Ảnh mở đầu khỏi mục lục')
            ->assertSeeHtml('wire:model="blocks.1.props.nav_label" maxlength="40"');
        $id = $form->get('blocks')[2]['id'];
        $form->call('toggleContentsEntry', 1, $id)->call('toggleContentsEntry', 'x', $id)->call('toggleContentsEntry', 9, null);
        expect(array_column(array_column($form->get('blocks'), 'props'), 'nav_hide'))->toBe([]);

        $form->call('toggleContentsEntry', 2, $id)->assertSee('Hiện Quy trình trong mục lục')
            ->set('blocks.1.props.nav_label', 'Lợi ích')->call('save')->assertHasNoErrors();
        $stored = $page->fresh()->translationFor('vi')->body['blocks'];
        expect($stored[2]['props']['nav_hide'] ?? null)->toBe('yes')
            ->and($stored[1]['props']['nav_label'] ?? null)->toBe('Lợi ích');

        $form->call('toggleContentsEntry', 2, $id);
        expect($form->get('blocks')[2]['props'])->not->toHaveKey('nav_hide');
    });
});

it('opens a page for the same number of queries with a frame and without, a side column alone costing two more', function (): void {
    $user = pgFrEdMember();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $plain = pgFrEdPage(pgFrEdBlocks('Một'), slug: 'mot');
        $framed = pgFrEdPage(pgFrEdBlocks('Một'), ['frame' => ['head' => 'none', 'foot' => 'none', 'toc' => true]], slug: 'hai');
        $beside = pgFrEdPage(pgFrEdBlocks('Một'), ['frame' => ['side' => 'left']], slug: 'ba');
        $count = function (Entry $page) use ($user): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            pgFrEdForm($user, $page)->call('openBuilder');

            return count(DB::getQueryLog());
        };
        $count($plain);
        expect($count($framed))->toBe($count($plain))
            ->and($count($beside))->toBe($count($plain) + 2); // the page's place in the tree, and its group
    });
});
