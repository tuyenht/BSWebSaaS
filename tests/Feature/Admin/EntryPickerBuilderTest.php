<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\BoundSources;
use App\Modules\Admin\Support\Builder\EntryPicker;
use App\Modules\Admin\Support\Search\SearchContext;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * «Trình dựng»'s hand-picked posts of an article grid (board 27): picked by title, numbered in the order
 * shown, and the posts a category list skips. The saved value is the list of ulids.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function epkMember(array $permissions = ['entries.create', 'entries.edit.any', 'entries.view']): User
{
    $user = User::factory()->create();
    grantRole($user, 'epk-'.md5(implode(',', $permissions)), $permissions);

    return $user->fresh();
}

function epkBuilder(?User $user = null): Testable
{
    return Livewire::actingAs($user ?? epkMember())->test(Editor::class)
        ->set('title', 'Trang chọn bài '.Str::lower(Str::random(8)))
        ->call('openBuilder')
        ->assertSet('builderOpen', true);
}

function epkPost(string $title, string $status = 'published', ?int $author = null, ?int $category = null): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'author_id' => $author, 'published_at' => $status === 'published' ? now() : null]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => Str::slug($title).'-'.Str::lower(Str::random(4)), 'status' => 'published', 'body' => ['blocks' => []]]);
    if ($category !== null) {
        $entry->assignCategories([$category]);
    }

    return $entry;
}

/**
 * The «view all» button has its address, so its own list of published pages and posts stays shut: a title on
 * the screen comes from the post picker alone.
 *
 * @param  list<mixed>  $keys
 */
function epkGrid(array $keys = []): array
{
    return [['type' => 'entry_grid', 'props' => ['source' => 'picked', 'entry_keys' => $keys, 'view_all_url' => 'https://a.test/tat-ca']]];
}

function epkJs(Testable $c): string
{
    return implode("\n", array_map(static fn (mixed $x): string => is_array($x) ? (string) ($x['expression'] ?? '') : (string) $x, $c->effects['xjs'] ?? []));
}

it('searches posts without accents, adds, orders and removes them, the focus staying on the list', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $a = epkPost('Trục vít chính xác');
        $b = epkPost('Bánh răng côn');
        $draft = epkPost('Trục nháp', 'draft');

        $c = epkBuilder()->set('blocks', epkGrid())
            ->assertSee('Chưa chọn bài nào')
            ->call('openEntrySearch', 0)
            ->set('entryQuery', ['truc vit'])
            ->assertSet('entryOpen', 0)
            ->assertSee('Trục vít chính xác')
            ->assertDontSee('Bánh răng côn')
            ->assertDontSee('Trục nháp')
            ->set('entryQuery.0', 'khong co gi het')
            ->assertSee('Không tìm thấy')
            ->call('addPickedEntry', 0, $a->ulid)
            ->call('addPickedEntry', 0, $b->ulid)
            ->call('addPickedEntry', 0, $b->ulid)
            ->call('addPickedEntry', 0, $draft->ulid)
            ->call('addPickedEntry', 0, 'not-a-key');
        $keys = [strtoupper($a->ulid), strtoupper($b->ulid)];
        expect($c->get('blocks.0.props.entry_keys'))->toBe($keys);

        $c->call('movePickedEntry', 0, 1, -1)->assertSet('blocks.0.props.entry_keys', [$keys[1], $keys[0]]);
        expect(epkJs($c))->toContain('pb-ep-0-0-down')
            ->and($c->html())->toContain('aria-label="Bỏ khỏi danh sách: Bánh răng côn"');
        $c->call('removePickedEntry', 0, 0)->assertSet('blocks.0.props.entry_keys', [$keys[0]]);
        expect(epkJs($c))->toContain('pb-ep-0-0-del');
        $c->call('removePickedEntry', 0, 0)->assertSet('blocks.0.props.entry_keys', []);
        expect(epkJs($c))->toContain('"pb-ep-0"');
    });
});

it('stops at the most a grid holds', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $keys = [];
        for ($n = 0; $n < SectionProps::ENTRY_PICK_MAX; $n++) {
            $keys[] = strtoupper(epkPost("Bài số {$n}")->ulid);
        }
        $more = epkPost('Bài thêm');
        epkBuilder()->set('blocks', epkGrid($keys))
            ->assertSee('Đã đủ '.SectionProps::ENTRY_PICK_MAX)
            ->call('addPickedEntry', 0, $more->ulid)
            ->assertSet('blocks.0.props.entry_keys', $keys);
    });
});

it('leaves out the settings a picked list has no use for, and keeps what they saved', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = epkBuilder()->set('blocks', [['type' => 'entry_grid', 'props' => ['limit' => 4, 'offset' => 2]]])
            ->assertSee('Theo chuyên mục')
            ->assertSee('Tự hiện bài mới trong chuyên mục chọn bên dưới.')
            ->assertSee('Bỏ qua 2 bài đầu')
            ->assertDontSee('Đã chọn (hiện đúng thứ tự này)')
            ->assertSeeHtml('blocks.0.props.taxonomy_key')
            ->assertSeeHtml('wire:model="blocks.0.props.limit"')
            ->call('setEntrySource', 0, 'picked')
            ->assertSee('Đã chọn (hiện đúng thứ tự này)')
            ->assertSee('Bài mới không tự thêm vào.')
            ->assertDontSee('Bỏ qua 2 bài đầu')
            ->assertDontSeeHtml('blocks.0.props.taxonomy_key')
            ->assertDontSeeHtml('blocks.0.props.limit')
            ->call('setEntrySource', 0, 'latest')
            ->assertSet('blocks.0.props.source', 'picked');

        expect($c->get('blocks.0.props.limit'))->toBe(4)->and($c->get('blocks.0.props.offset'))->toBe(2);
    });
});

it('steps the posts skipped between none and twenty', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = epkBuilder()->set('blocks', [['type' => 'entry_grid', 'props' => []]])
            ->assertSee('Không bỏ qua')
            ->call('stepListOffset', 0, -1)
            ->assertSet('blocks.0.props.offset', 0)
            ->call('stepListOffset', 0, 1)
            ->assertSet('blocks.0.props.offset', 1)
            ->assertSee('Bỏ qua 1 bài đầu')
            ->call('stepListOffset', 0, 5)
            ->assertSet('blocks.0.props.offset', 1)
            ->set('blocks.0.props.offset', 19)
            ->call('stepListOffset', 0, 1)
            ->assertSet('blocks.0.props.offset', 20);
        expect(epkJs($c))->toContain('pb-lo-0-less');
    });
});

it('never names or adds another website\'s post', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => (string) epkPost('Bài của website khác')->ulid);
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        epkBuilder()->set('blocks', epkGrid([$foreign]))
            ->assertSee('Bài viết không còn')
            ->assertDontSee('Bài của website khác')
            ->call('openEntrySearch', 0)
            ->set('entryQuery.0', 'Bai cua website')
            ->assertDontSee('Bài của website khác')
            ->set('blocks', epkGrid())
            ->call('addPickedEntry', 0, $foreign)
            ->assertSet('blocks.0.props.entry_keys', []);
    });
});

it('marks a chosen post the page no longer draws', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $live = epkPost('Đang đăng');
        $draft = epkPost('Đã thôi đăng', 'draft');
        $keys = [$live->ulid, $draft->ulid];
        epkBuilder();

        expect(array_column(app(EntryPicker::class)->chosen(epkGrid($keys), 'vi'), 'gone', 'name'))
            ->toEqual(['Đang đăng' => false, 'Đã thôi đăng' => true]);
    });
});

it('shows a member without the posts list only their own posts, within their categories', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin tức']));
        $other = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Khác']));
        $user = epkMember(['entries.create', 'entries.edit.own']);
        $mine = epkPost('Của tôi trong mục', author: $user->id, category: $news->id);
        $outside = epkPost('Của tôi ngoài mục', author: $user->id, category: $other->id);
        $theirs = epkPost('Của người khác', category: $news->id);
        DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $user->id, 'taxonomy_id' => $news->id]);
        app(CategoryScopes::class)->forget();
        $keys = [$mine->ulid, $outside->ulid, $theirs->ulid];

        Auth::login($user);
        $picker = app(EntryPicker::class);
        expect(array_column($picker->chosen(epkGrid($keys), 'vi'), 'name'))->toEqualCanonicalizing(['Của tôi trong mục', null, null])
            ->and(array_column($picker->results('', [], 'vi'), 'name'))->toBe(['Của tôi trong mục'])
            ->and(array_map($picker->mayPick(...), $keys))->toBe([true, false, false]);

        // the posts list shows every post to a member who may view it, category limits or not
        $viewer = epkMember();
        DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $viewer->id, 'taxonomy_id' => $news->id]);
        app(CategoryScopes::class)->forget();
        app()->forgetInstance(EntryPicker::class);
        Auth::login($viewer);
        expect(array_map(app(EntryPicker::class)->mayPick(...), $keys))->toBe([true, true, true]);
    });
});

it('names no post on the screen that the member may not see', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $theirs = epkPost('Của người khác');

        epkBuilder(epkMember(['entries.create', 'entries.edit.own']))->set('blocks', epkGrid([$theirs->ulid]))
            ->assertSee('Bài viết bạn không có quyền xem')
            ->assertDontSee('Của người khác')
            ->call('openEntrySearch', 0)
            ->assertDontSee('Của người khác');
    });
});

it('lets no member without the right to edit change a picked list', function (string $method, array $args): void {
    app(Tenancy::class)->enter(1, function () use ($method, $args): void {
        $post = epkPost('Một bài');
        $member = epkMember();
        $c = epkBuilder($member)->set('blocks', epkGrid([$post->ulid, epkPost('Hai bài')->ulid]));
        Role::findByName('epk-'.md5('entries.create,entries.edit.any,entries.view'))->syncPermissions(['entries.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $c->call($method, ...$args)->assertForbidden();
    });
})->with([
    'open the search' => ['openEntrySearch', [0]],
    'add' => ['addPickedEntry', [0, '01HZX3Q9K7M2N4P6R8S0T2V4W6']],
    'move' => ['movePickedEntry', [0, 0, 1]],
    'remove' => ['removePickedEntry', [0, 0]],
    'source' => ['setEntrySource', [0, 'category']],
    'skip' => ['stepListOffset', [0, 1]],
    'filter' => ['setListFilter', [0, 'has_cover', true]],
]);

it('reads the names in one query and searches only for the grid whose search is open', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $keys = [epkPost('Một')->ulid, epkPost('Hai')->ulid, epkPost('Ba')->ulid];
        $reads = static function (Closure $draw): array {
            app()->forgetInstance(EntryPicker::class);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $draw();
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return [
                count(array_filter($log, static fn (string $q): bool => str_contains($q, '"name_here"') && ! str_contains($q, 'as "category"'))),
                array_values(array_filter($log, static fn (string $q): bool => str_contains($q, 'as "category"'))),
            ];
        };
        $c = epkBuilder();
        $blocks = [...epkGrid([$keys[0]]), ...epkGrid([$keys[1]]), ...epkGrid([$keys[2]])];

        [$names, $search] = $reads(fn () => $c->set('blocks', $blocks));
        expect($names)->toBe(1)->and($search)->toBe([]);

        [, $search] = $reads(fn () => $c->call('openEntrySearch', 1));
        expect($search)->toHaveCount(1)->and($search[0])->toContain('entries.published_at DESC NULLS LAST, entries.id DESC');
    });
});

it('pastes a picked list without the posts that are not this website\'s', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => (string) epkPost('Bài nơi khác')->ulid);
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        $here = epkPost('Bài ở đây');
        $trashed = epkPost('Bài đã bỏ');
        $trashed->delete();
        $member = epkMember();
        $c = epkBuilder($member)->set('blocks', epkGrid([$here->ulid, $trashed->ulid, $foreign]))
            ->call('copyBlock', 0)
            ->call('pasteBlock');

        expect($c->get('blocks.1.props.entry_keys'))->toBe([strtoupper($here->ulid)]);
    });
});

it('binds the source radios, so another screen can point at them and a step back shows in them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $radios = static function (string $html): array {
            preg_match_all('/<input type="radio"[^>]*value="(category|picked)"[^>]*>/', $html, $found);

            return array_combine($found[1], $found[0]);
        };
        $c = epkBuilder()->set('blocks', [['type' => 'entry_grid', 'props' => ['heading' => 'Tin']]]);
        $unsaved = $radios($c->html());
        expect($unsaved['category'])->toContain('checked')->not->toContain('wire:model')
            ->and($unsaved['picked'])->toContain('wire:model.live="blocks.0.props.source"')->not->toContain('checked');

        $before = json_encode($c->get('blocks'));
        $c->set('blocks.0.props.source', 'picked')->call('setEntrySource', 0, 'picked');
        $picked = $radios($c->html());
        expect($picked['category'])->toContain('wire:model.live="blocks.0.props.source"')
            ->and($picked['picked'])->toContain('checked');
        expect(app(BoundSources::class)->of($c->get('blocks'), 'vi')[0]['field'])->toBe('source');

        $c->call('restoreLayout', $before, $c->get('layoutVersion'));
        expect($radios($c->html())['category'])->toContain('checked')->not->toContain('wire:model');
    });
});

it('offers no tabs for a picked list', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        epkBuilder()->set('blocks', [['type' => 'entry_grid', 'props' => ['variant' => 'news-cards']]])
            ->assertSeeHtml('blocks.0.props.tabs')
            ->call('setEntrySource', 0, 'picked')
            ->assertDontSeeHtml('blocks.0.props.tabs');
    });
});

it('says on the row that a chosen post has no published version in this language', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $post = epkPost('Chỉ tiếng Việt');
        epkBuilder();
        $of = static fn (string $locale): array => array_values(app(EntryPicker::class)->chosen(epkGrid([$post->ulid]), $locale))[0];

        expect($of('vi')['untranslated'])->toBeFalse()
            ->and($of('en'))->toMatchArray(['gone' => false, 'untranslated' => true]);
    });
});

it('names a trashed post only to a member who could see it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = epkMember(['entries.create', 'entries.edit.own']);
        $mine = epkPost('Của tôi đã bỏ', author: $user->id);
        $theirs = epkPost('Của người khác đã bỏ');
        $mine->delete();
        $theirs->delete();
        Auth::login($user);

        $named = app(EntryPicker::class)->trashed([(string) $mine->ulid, (string) $theirs->ulid]);
        expect($named->pluck('ulid')->all())->toBe([$mine->ulid]);
    });
});

it('pastes without a word about what the present source does not use', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $kept = epkPost('Bài ở đây');
        $c = epkBuilder()->set('blocks', [['type' => 'entry_grid', 'props' => ['source' => 'picked', 'entry_keys' => [$kept->ulid], 'taxonomy_key' => (string) Str::ulid()]]])
            ->call('copyBlock', 0)
            ->call('pasteBlock')
            ->assertDispatched('bs-toast', text: 'Đã dán khối: '.__('entries.block.entry_grid'));

        expect($c->get('blocks.1.props'))->not->toHaveKey('taxonomy_key');

        // a category list keeps no foreign picks, and says nothing of them either
        $c->set('blocks', [['type' => 'entry_grid', 'props' => ['entry_keys' => [(string) Str::ulid()]]]])
            ->call('copyBlock', 0)
            ->call('pasteBlock')
            ->assertDispatched('bs-toast', text: 'Đã dán khối: '.__('entries.block.entry_grid'));
        expect($c->get('blocks.1.props.entry_keys'))->toBe([]);
    });
});

/** Makes every word that starts with «truc» too common to start a search from. */
function epkCommonWord(Entry $entry): void
{
    DB::statement("insert into entry_search_words (site_id, locale, word, entry_id, weight)
        select 1, 'vi', 'truc' || lpad(g::text, 5, '0'), ?, 3 from generate_series(1, ?) as g", [$entry->id, SearchContext::GATHER + 1]);
}

it('finds a post by a title in another language, and only with every word typed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => false, 'is_default' => false]);
        $post = epkPost('Trục vít');
        $post->translations()->create(['locale' => 'en', 'title' => 'Worm gear', 'slug' => 'worm-gear', 'status' => 'published', 'body' => ['blocks' => []]]);
        Auth::login(epkMember());
        $found = static fn (string $typed): array => array_column(app(EntryPicker::class)->results($typed, [], 'vi'), 'name');

        expect($found('worm'))->toBe(['Trục vít'])
            ->and($found('truc vit'))->toBe(['Trục vít'])
            ->and($found('truc khongco'))->toBe([]);
    });
});

it('finds posts by a word too common to start from', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        epkCommonWord(epkPost('Trục vít'));
        epkPost('Bánh răng');
        Auth::login(epkMember());

        expect(array_column(app(EntryPicker::class)->results('truc', [], 'vi'), 'name'))->toBe(['Trục vít']);
    });
});

it('finds a member\'s own older post by a common word, however many newer posts others have', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = epkMember(['entries.create', 'entries.edit.own']);
        $mine = epkPost('Trục cũ của tôi', author: $user->id);
        $mine->forceFill(['published_at' => now()->subMonth()])->save();
        DB::statement("insert into entries (ulid, site_id, type, status, created_at, updated_at, published_at)
            select 'H' || lpad(g::text, 25, '0'), 1, 'post', 'published', now(), now(), now() - g * interval '1 second' from generate_series(1, ?) as g", [EntryPicker::WALK]);
        epkCommonWord(epkPost('Của người khác'));
        Auth::login($user);

        expect(array_column(app(EntryPicker::class)->results('truc', [], 'vi'), 'name'))->toBe(['Trục cũ của tôi']);
    });
});

it('finds an older post of the member\'s categories by a common word, however many newer posts lie outside them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = epkMember(['entries.create', 'entries.edit.any']);
        $news = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin riêng']));
        $mine = epkPost('Trục trong chuyên mục', category: $news->id);
        $mine->forceFill(['published_at' => now()->subMonth()])->save();
        DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $user->id, 'taxonomy_id' => $news->id]);
        app(CategoryScopes::class)->forget();
        DB::statement("insert into entries (ulid, site_id, type, status, created_at, updated_at, published_at)
            select 'H' || lpad(g::text, 25, '0'), 1, 'post', 'published', now(), now(), now() - g * interval '1 second' from generate_series(1, ?) as g", [EntryPicker::WALK]);
        epkCommonWord(epkPost('Ngoài chuyên mục'));
        Auth::login($user);

        expect(array_column(app(EntryPicker::class)->results('truc', [], 'vi'), 'name'))->toBe(['Trục trong chuyên mục']);
    });
});

it('finds a post by a common word behind any number of newer documents the plan leaves out', function (): void {
    $plan = static fn (string $on) => DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on, 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
    $plan('true');
    app(Tenancy::class)->enter(1, function (): void {
        app(OpenLegalDocumentSection::class)->handle();
        $documents = ContentSection::query()->where('key', LegalDocumentSection::KEY)->sole()->taxonomy_id;
        $seen = epkPost('Trục vẫn thấy');
        $seen->forceFill(['published_at' => now()->subMonth()])->save();
        epkCommonWord($seen);
        DB::statement("with made as (insert into entries (ulid, site_id, type, status, created_at, updated_at, published_at)
                select 'H' || lpad(g::text, 25, '0'), 1, 'post', 'published', now(), now(), now() - g * interval '1 second' from generate_series(1, ?) as g returning id)
            insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position) select 1, id, ?, 0 from made", [EntryPicker::WALK, $documents]);
    });

    $plan('false');
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function (): void {
        Auth::login(epkMember());

        expect(array_column(app(EntryPicker::class)->results('truc', [], 'vi'), 'name'))->toBe(['Trục vẫn thấy']);
    });
});

it('looks for a common word among the newest published posts only', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = epkMember(['entries.create', 'entries.edit.any']);
        $news = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin riêng']));
        $mine = epkPost('Trục rất cũ', category: $news->id);
        $mine->forceFill(['published_at' => now()->subMonth()])->save();
        epkCommonWord($mine);
        DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $user->id, 'taxonomy_id' => $news->id]);
        app(CategoryScopes::class)->forget();
        // newer posts the member may not see: they fill the newest ones looked at, not the ones tested by title
        DB::statement("insert into entries (ulid, site_id, type, status, created_at, updated_at, published_at)
            select 'H' || lpad(g::text, 25, '0'), 1, 'post', 'published', now(), now(), now() - g * interval '1 second' from generate_series(1, ?) as g", [SearchContext::SCAN - 1]);
        Auth::login($user);
        $found = static function (): array {
            app()->forgetInstance(EntryPicker::class);

            return array_column(app(EntryPicker::class)->results('truc', [], 'vi'), 'name');
        };

        expect($found())->toBe(['Trục rất cũ']);

        DB::statement("insert into entries (ulid, site_id, type, status, created_at, updated_at, published_at)
            values ('H' || repeat('9', 25), 1, 'post', 'published', now(), now(), now())");

        expect($found())->toBe([]);
    });
});

it('tells a published post the website leaves out for now from one that is gone', function (): void {
    $keys = app(Tenancy::class)->enter(1, function (): array {
        $section = static function (string $key, string $name): int {
            $category = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => $name]));
            ContentSection::query()->create(['key' => $key, 'label' => $name, 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

            return $category->id;
        };
        $trashed = epkPost('Bài đã xóa');
        $trashed->delete();

        return array_map(static fn (Entry $entry): string => strtoupper($entry->ulid), [
            'plan' => epkPost('Bài ngoài gói', category: $section('posts', 'Tin tức')),
            'switch' => epkPost('Văn bản đã tắt', category: $section(LegalDocumentSection::KEY, 'Văn bản')),
            'draft' => epkPost('Bài đã thôi đăng', 'draft'),
            'trash' => $trashed,
        ]);
    });
    config(['tenancy.writes_by_plan' => true]);
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        array_map(static fn (string $feature): array => ['site_id' => 1, 'feature_key' => $feature, 'value' => 'false', 'created_at' => now(), 'updated_at' => now()], ['sections.news', LegalDocumentSection::FEATURE]),
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();

    app(Tenancy::class)->enter(1, function () use ($keys): void {
        $c = epkBuilder();
        $chosen = app(EntryPicker::class)->chosen(epkGrid(array_values($keys)), 'vi');
        $state = static fn (string $which): array => [$chosen[$keys[$which]]['gone'], $chosen[$keys[$which]]['off']];

        expect($state('plan'))->toBe([true, true])
            ->and($state('switch'))->toBe([true, true])
            ->and($state('draft'))->toBe([true, false])
            ->and($state('trash'))->toBe([true, false]);

        foreach (['plan', 'switch'] as $which) {
            $c->set('blocks', epkGrid([$keys[$which]]))
                ->assertSee(__('entries.post_pick_off'))
                ->assertDontSee(__('entries.post_pick_gone'));
        }
        foreach (['draft', 'trash'] as $which) {
            $c->set('blocks', epkGrid([$keys[$which]]))
                ->assertSee(__('entries.post_pick_gone'))
                ->assertDontSee(__('entries.post_pick_off'));
        }
    });
});
