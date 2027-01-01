<?php

use App\Modules\Admin\Livewire\Blocks\Library;
use App\Modules\Admin\Livewire\Blocks\Places;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\SetCategoryLayoutBlocks;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\BlockUsage;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Queries\ContentBlockUsages;
use App\Modules\Cms\Support\BlockUsageIndex;
use App\Modules\Cms\Support\LayoutSlotBlocks;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Rendering\LayoutSlots;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

/*
 * The «Vị trí đặt» tab of the block library: the whole website's shared blocks in each of
 * LayoutSlots::SLOTS, per language. It needs `settings.manage` on top of the library's gate, takes
 * only this website's blocks and enabled languages, keeps whatever else a place holds, and counts
 * the categories that show shared blocks of their own on the pages of the language on screen.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

function placesBlock(int $site, string $key, string $region = 'inline', string $status = 'published'): ContentBlock
{
    return app(Tenancy::class)->enter($site, fn (): ContentBlock => ContentBlock::query()->create([
        'key' => $key, 'name' => 'Khối '.$key, 'region' => $region, 'status' => $status,
    ]));
}

/** @return array{type: string, props: array{block: string}} */
function placesRef(ContentBlock $block): array
{
    return ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => strtoupper($block->ulid)]];
}

/** @param array<string, mixed> $value */
function placesStore(array $value): void
{
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => LayoutSlots::SETTING_GROUP, 'key' => LayoutSlots::SETTING_KEY], ['value' => $value],
    ));
}

/** @return array<string, mixed> */
function placesStored(): array
{
    return app(Tenancy::class)->enter(1, fn (): array => SiteSetting::query()
        ->where('group_name', LayoutSlots::SETTING_GROUP)->where('key', LayoutSlots::SETTING_KEY)->first()?->value ?? []);
}

function placesEnglish(bool $enabled = true): void
{
    app(Tenancy::class)->enter(1, fn () => SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => $enabled, 'is_public' => $enabled]));
}

it('covers every place of LayoutSlots, each once, each with its words', function (): void {
    expect(array_merge(...array_values(Places::GROUPS)))->toEqualCanonicalizing(LayoutSlots::SLOTS);
    foreach (LayoutSlots::SLOTS as $slot) {
        expect(__('blocks.where.'.$slot))->not->toBe('blocks.where.'.$slot);
    }
});

it('offers the tab to whoever may change settings, and refuses the places to everyone else', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $editor = blockLibraryUser(1, 'editor');

    $this->actingAs($owner)->get('http://a.test/admin/blocks?view=places')->assertOk()
        ->assertSeeText(__('blocks.view_places'))->assertSee('data-state="empty"', false);
    $this->actingAs($editor)->get('http://a.test/admin/blocks?view=places')->assertOk()
        ->assertDontSeeText(__('blocks.view_places'))->assertDontSee('data-state="empty"', false);

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        Livewire::actingAs($editor)->test(Places::class)->assertForbidden();
        Livewire::actingAs($editor)->test(Library::class)->set('view', 'places')->assertSet('view', 'list');
    });
});

it('refuses every call once the member may no longer change settings', function (string $method, array $args): void {
    $owner = blockLibraryUser(1, 'owner');
    $editor = blockLibraryUser(1, 'editor');

    app(Tenancy::class)->enter(1, function () use ($owner, $editor, $method, $args): void {
        $page = Livewire::actingAs($owner)->test(Places::class);
        $this->actingAs($editor);
        $page->call($method, ...$args)->assertForbidden();
    });
})->with([
    'open' => ['openPick', ['before_list']],
    'save' => ['savePick', []],
    'close' => ['closePick', []],
    'toast' => ['closeToast', []],
]);

it('places, changes and clears the shared blocks of one language and keeps the rest', function (): void {
    placesEnglish();
    $owner = blockLibraryUser(1, 'owner');
    $one = placesBlock(1, 'one');
    $two = placesBlock(1, 'two', 'inline', 'draft');
    $english = ['blocks' => [placesRef($one)]];
    $own = ['type' => 'cta', 'props' => ['heading' => 'Giữ nguyên']];
    placesStore(['after_post' => ['en' => $english, 'vi' => ['blocks' => [$own]]], 'before_list' => ['vi' => $english]]);

    app(Tenancy::class)->enter(1, function () use ($owner, $one, $two): void {
        Livewire::actingAs($owner)->test(Places::class)
            ->assertSee(__('blocks.places.other_content'))
            ->call('openPick', 'after_post')->assertSet('pickOpen', true)->assertSet('picked', [])
            ->set('picked', [strtoupper($two->ulid), strtoupper($one->ulid)])->call('savePick')
            ->assertSet('pickOpen', false)
            ->assertSet('toastMsg', __('blocks.places.toast_saved', ['name' => __('blocks.slot.after_post'), 'lang' => 'VI']))
            ->assertSee(__('blocks.places.draft_note'));
    });
    $stored = placesStored();
    expect($stored['after_post']['en'])->toEqual($english)
        ->and($stored['before_list']['vi'])->toEqual($english)
        ->and($stored['after_post']['vi']['blocks'][0]['type'])->toBe('cta')
        ->and(array_column(array_column($stored['after_post']['vi']['blocks'], 'props'), 'block'))->toBe([strtoupper($two->ulid), strtoupper($one->ulid)]);
    // the index of where blocks are used follows the save
    expect(app(Tenancy::class)->enter(1, fn (): int => BlockUsage::query()->where('content_block_id', $two->id)->where('slot', 'after_post')->where('locale', 'vi')->count()))->toBe(1);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(Places::class)
            ->call('openPick', 'before_list')->set('picked', [])->call('savePick')
            ->assertSet('toastMsg', __('blocks.places.toast_saved', ['name' => __('blocks.slot.before_list'), 'lang' => 'VI']));
    });
    expect(placesStored())->not->toHaveKey('before_list')->toHaveKey('after_post');
});

it('writes nothing when a language that follows the main one is saved as it was', function (): void {
    placesEnglish();
    $owner = blockLibraryUser(1, 'owner');
    $one = placesBlock(1, 'one');
    $value = ['after_list' => ['vi' => ['blocks' => [placesRef($one)]]]];
    placesStore($value);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(Places::class)->set('lang', 'en')
            ->assertSee(__('blocks.places.follows_main', ['lang' => 'VI']))
            ->call('openPick', 'after_list')->assertSet('picked', [])->call('savePick')->assertSet('pickOpen', false)
            ->assertSet('toastMsg', __('blocks.places.toast_same', ['name' => __('blocks.slot.after_list'), 'lang' => 'EN']));
    });
    expect(placesStored())->toEqual($value);
});

it('keeps the blocks of a language turned off for the website', function (): void {
    placesEnglish(false);
    $owner = blockLibraryUser(1, 'owner');
    $one = placesBlock(1, 'one');
    $english = ['blocks' => [placesRef($one)]];
    placesStore(['after_list' => ['en' => $english]]);

    app(Tenancy::class)->enter(1, function () use ($owner, $one): void {
        Livewire::actingAs($owner)->test(Places::class)->set('lang', 'en')->assertSet('lang', 'vi')
            ->call('openPick', 'after_list')->set('picked', [strtoupper($one->ulid)])->call('savePick')->assertSet('pickOpen', false);
    });
    expect(placesStored()['after_list']['en'])->toEqual($english)
        ->and(placesStored()['after_list'])->toHaveKey('vi');
});

it('takes no other website\'s block, no menu panel\'s block and no place that takes none', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $theirs = placesBlock(2, 'theirs');
    $panel = placesBlock(1, 'panel', 'menu');
    placesBlock(1, 'mine');

    app(Tenancy::class)->enter(1, function () use ($owner, $theirs, $panel): void {
        $page = Livewire::actingAs($owner)->test(Places::class)->call('openPick', 'after_post')
            ->assertSee('Khối mine')->assertDontSee('Khối theirs')->assertDontSee('Khối panel');
        foreach ([$theirs->ulid, $panel->ulid, 'x'] as $ulid) {
            $page->set('picked', [$ulid])->call('savePick')->assertSet('toastMsg', __('blocks.toast_gone'));
        }
        foreach (['product_tabs', 'footer'] as $slot) {
            Livewire::actingAs($owner)->test(Places::class)->call('openPick', $slot)
                ->assertSet('pickOpen', false)->assertSet('toastMsg', __('blocks.places.err_slot'));
        }
    });
    expect(placesStored())->toBe([]);
});

it('counts the categories that show shared blocks of their own, per place and language, with a link', function (): void {
    placesEnglish();
    $owner = blockLibraryUser(1, 'owner');
    $one = placesBlock(1, 'one');
    app(Tenancy::class)->enter(1, function () use ($one): void {
        foreach (['Tin tức', 'Dự án'] as $name) {
            $category = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => $name]));
            app(BlockUsageIndex::class)->syncTaxonomy(Taxonomy::query()->findOrFail($category->id), ['after_post' => ['vi' => ['blocks' => [placesRef($one)]]]]);
        }
    });
    placesBlock(2, 'theirs');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(Places::class)
            ->assertSee(trans_choice('blocks.places.overrides', 2, ['n' => 2]))
            ->assertSee(route('admin.taxonomies.index'))
            // their pages in a language with no list of its own show the main language's list
            ->set('lang', 'en')->assertSee(trans_choice('blocks.places.overrides', 2, ['n' => 2]));
    });
});

it('counts a category in the languages where the website shows its shared blocks, and only there', function (): void {
    placesEnglish();
    $owner = blockLibraryUser(1, 'owner');
    $one = placesBlock(1, 'one');
    $list = ['blocks' => [placesRef($one)]];
    $inline = ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'English only']]]];

    app(Tenancy::class)->enter(1, function () use ($owner, $list, $inline): void {
        $this->actingAs($owner);
        $values = ['Theo' => ['vi' => $list], 'Trống' => ['vi' => $list, 'en' => ['blocks' => []]], 'Riêng' => ['vi' => $list, 'en' => $inline],
            'Anh' => ['en' => $list], 'Ẩn' => 'none'];
        $shown = ['vi' => 0, 'en' => 0];
        foreach ($values as $name => $value) {
            $id = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => $name]))->id;
            $category = app(SetCategoryLayoutBlocks::class)->handle(Taxonomy::query()->findOrFail($id), ['after_post' => $value]);
            foreach (array_keys($shown) as $locale) {
                $shown[$locale] += BlockReference::ulids(app(LayoutSlotBlocks::class)->blocks('after_post', $locale, $category)) === [] ? 0 : 1;
            }
        }
        expect($shown)->toBe(['vi' => 3, 'en' => 2])
            ->and(app(ContentBlockUsages::class)->categoryOverrides('vi'))->toBe(['after_post' => 3])
            ->and(app(ContentBlockUsages::class)->categoryOverrides('en'))->toBe(['after_post' => 2]);
        Livewire::actingAs($owner)->test(Places::class)
            ->assertSee(trans_choice('blocks.places.overrides', 3, ['n' => 3]))
            ->set('lang', 'en')->assertSee(trans_choice('blocks.places.overrides', 2, ['n' => 2]));
    });
});

it('counts the categories once per view of the places, and not again to open the dialog or close a toast', function (): void {
    placesEnglish();
    $owner = blockLibraryUser(1, 'owner');
    placesBlock(1, 'one');
    $counts = 0;
    DB::listen(function ($query) use (&$counts): void {
        $counts += str_contains($query->sql, 'as categories') ? 1 : 0;
    });

    app(Tenancy::class)->enter(1, function () use ($owner, &$counts): void {
        $page = Livewire::actingAs($owner)->test(Places::class);
        expect($counts)->toBe(1);
        $page->call('openPick', 'after_post')->assertSee(__('blocks.places.no_overrides'))->call('closeToast');
        expect($counts)->toBe(1);
        $page->set('lang', 'en');
        expect($counts)->toBe(2);
        $page->call('$refresh');
        expect($counts)->toBe(3);
    });
});

it('refuses a save over a list that changed since the dialog opened, and keeps that list', function (): void {
    placesEnglish();
    $owner = blockLibraryUser(1, 'owner');
    [$a, $b, $c] = [placesBlock(1, 'a'), placesBlock(1, 'b'), placesBlock(1, 'c')];
    placesStore(['after_post' => ['vi' => ['blocks' => [placesRef($a)]]]]);

    app(Tenancy::class)->enter(1, function () use ($owner, $a, $b, $c): void {
        $ulids = fn (ContentBlock ...$blocks): array => array_map(fn (ContentBlock $block): string => strtoupper($block->ulid), $blocks);
        $mine = Livewire::actingAs($owner)->test(Places::class)->call('openPick', 'after_post');
        $theirs = Livewire::actingAs($owner)->test(Places::class)->call('openPick', 'after_post');
        $theirs->set('picked', $ulids($a, $b))->call('savePick')->assertSet('toastTone', 'success');

        $mine->set('picked', $ulids($a, $c))->call('savePick')
            ->assertSet('toastTone', 'error')->assertSet('toastMsg', __('blocks.places.err_stale'))->assertSet('pickOpen', false);
        expect(SiteSetting::query()->where('key', LayoutSlots::SETTING_KEY)->firstOrFail()->value['after_post']['vi']['blocks'])->toEqual([placesRef($a), placesRef($b)]);

        // opened again it starts from the new list; a save of another language in between is no clash
        $mine->call('openPick', 'after_post')->assertSet('picked', $ulids($a, $b));
        $theirs->set('lang', 'en')->call('openPick', 'after_post')->set('picked', $ulids($b))->call('savePick')->assertSet('toastTone', 'success');
        $mine->set('picked', $ulids($a, $b, $c))->call('savePick')->assertSet('toastTone', 'success');
    });
    expect(placesStored()['after_post']['vi']['blocks'])->toEqual([placesRef($a), placesRef($b), placesRef($c)])
        ->and(placesStored()['after_post']['en']['blocks'])->toEqual([placesRef($b)]);
});

it('follows the main language again once a language\'s blocks are all unticked, and says so', function (): void {
    placesEnglish();
    $owner = blockLibraryUser(1, 'owner');
    [$a, $b] = [placesBlock(1, 'a'), placesBlock(1, 'b')];
    placesStore(['after_post' => ['vi' => ['blocks' => [placesRef($a)]], 'en' => ['blocks' => [placesRef($b)]]]]);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(Places::class)->set('lang', 'en')
            ->call('openPick', 'after_post')->set('picked', [])->call('savePick')->assertSet('toastTone', 'success')
            ->assertSet('toastMsg', __('blocks.places.toast_follows', ['name' => __('blocks.slot.after_post'), 'lang' => 'EN', 'main' => 'VI']))
            ->assertSee(__('blocks.places.follows_main', ['lang' => 'VI']));
    });
    expect(placesStored()['after_post'])->toEqual(['vi' => ['blocks' => [placesRef($a)]]]);
    app(Tenancy::class)->enter(1, function () use ($a): void {
        expect(app(LayoutSlotBlocks::class)->blocks('after_post', 'en'))->toEqual([placesRef($a)]);
    });
});

it('keeps the blocks in the order they were ticked, around the other content of the place', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    [$a, $b, $c] = [placesBlock(1, 'a'), placesBlock(1, 'b'), placesBlock(1, 'c')];
    $own = ['type' => 'cta', 'props' => ['heading' => 'Giữ nguyên']];
    placesStore(['after_post' => ['vi' => ['blocks' => [placesRef($a), $own, placesRef($b)]]]]);
    $save = function (ContentBlock ...$blocks) use ($owner): array {
        app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(Places::class)
            ->call('openPick', 'after_post')->assertSee(__('blocks.places.pick_note'))
            ->set('picked', array_map(fn (ContentBlock $block): string => strtoupper($block->ulid), $blocks))
            ->call('savePick')->assertSet('toastTone', 'success'));

        return placesStored()['after_post']['vi']['blocks'];
    };

    expect($save($b, $a))->toEqual([placesRef($b), $own, placesRef($a)])
        ->and($save($b, $c, $a))->toEqual([placesRef($b), $own, placesRef($c), placesRef($a)])
        ->and($save($a))->toEqual([$own, placesRef($a)]);
});

it('writes one line in the activity log for a save that changes a place, and none for one that does not', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $one = placesBlock(1, 'one');
    $rows = fn () => DB::connection('pgsql_admin')->table('audit_logs')->where('site_id', 1)->where('action', 'settings.layout_blocks.changed');

    app(Tenancy::class)->enter(1, function () use ($owner, $one): void {
        $page = Livewire::actingAs($owner)->test(Places::class);
        $page->call('openPick', 'after_post')->set('picked', [strtoupper($one->ulid)])->call('savePick')->assertSet('toastTone', 'success');
        $page->call('openPick', 'after_post')->call('savePick')->assertSet('toastTone', 'success');
    });
    expect($rows()->count())->toBe(1)
        ->and(json_decode((string) $rows()->value('meta'), true))->toMatchArray(['slots' => ['after_post']]);
});

it('says where «Dưới danh sách» is as the theme draws it: after the page links', function (): void {
    $checked = 0;
    foreach (File::allFiles(base_path('themes/default')) as $file) {
        $view = $file->getContents();
        $band = strrpos($view, "\$slotHtml['after_list'] !!}");
        $pages = strrpos($view, 'class="pagination"');
        if ($band !== false && $pages !== false) {
            expect($pages)->toBeLessThan($band, $file->getRelativePathname());
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThan(1);
    foreach (['vi' => 'sau các nút chuyển trang', 'en' => 'after the page links', 'ja' => 'ページ送りの後', 'zh' => '翻页链接之后'] as $locale => $words) {
        expect(__('blocks.where.after_list', locale: $locale))->toContain($words);
    }
});

it('names a deleted block as gone', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $gone = placesBlock(1, 'gone');
    placesBlock(1, 'stays');
    placesStore(['after_list' => ['vi' => ['blocks' => [placesRef($gone)]]]]);
    app(Tenancy::class)->enter(1, fn () => ContentBlock::query()->whereKey($gone->id)->delete());

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(Places::class)->assertSee(__('blocks.places.gone'))->assertSee(__('blocks.places.gone_note'));
    });
});

it('says in plain words that the places could not be read, with «Thử lại»', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    DB::beforeExecuting(function (string $query): void {
        if (str_contains($query, 'block_usages')) {
            throw new QueryException('pgsql', $query, [], new PDOException('down'));
        }
    });

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(Places::class)
            ->assertSee(__('blocks.places.error_title'))->assertSee(__('blocks.retry'));
    });
});

it('keeps the tab on a flat query count however many blocks and places it shows', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $first = placesBlock(1, 'b1');
    placesStore(['after_list' => ['vi' => ['blocks' => [placesRef($first)]]]]);
    $this->actingAs($owner)->get('http://a.test/admin/blocks?view=places')->assertOk();
    $few = countQueries(fn () => $this->actingAs($owner)->get('http://a.test/admin/blocks?view=places')->assertOk());

    $blocks = array_map(fn (int $i): ContentBlock => placesBlock(1, 'n'.$i), range(1, 12));
    placesStore(array_fill_keys(array_slice(LayoutSlots::SLOTS, 0, 7), ['vi' => ['blocks' => array_map(placesRef(...), $blocks)]]));
    $many = countQueries(fn () => $this->actingAs($owner)->get('http://a.test/admin/blocks?view=places')->assertOk());

    expect($many)->toBe($few);
});

it('opens a place that holds a deleted block and saves it without that reference', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $gone = placesBlock(1, 'gone');
    $stays = placesBlock(1, 'stays');
    placesStore(['after_list' => ['vi' => ['blocks' => [placesRef($gone)]]]]);
    app(Tenancy::class)->enter(1, fn () => ContentBlock::query()->whereKey($gone->id)->delete());

    app(Tenancy::class)->enter(1, function () use ($owner, $stays): void {
        Livewire::actingAs($owner)->test(Places::class)->call('openPick', 'after_list')->assertSet('picked', [])
            ->set('picked', [strtoupper($stays->ulid)])->call('savePick')->assertSet('pickOpen', false)
            ->assertSet('toastTone', 'success');
    });
    expect(placesStored()['after_list']['vi']['blocks'])->toEqual([placesRef($stays)]);
});

it('promises no header or footer placement in any sentence of the screen, in any language', function (string $locale): void {
    $words = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);
    $named = array_filter($words, fn (mixed $text, string $key): bool => is_string($text) && str_starts_with($key, 'blocks.')
        && ! str_starts_with($key, 'blocks.region.')
        && preg_match('/chân trang|đầu trang|header|footer|フッター|ヘッダー|页脚|页眉/iu', $text) === 1, ARRAY_FILTER_USE_BOTH);

    expect($named)->toBe([]);
})->with(['vi', 'en', 'ja', 'zh']);
