<?php

declare(strict_types=1);

use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Actions\ReopenPaidSites;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Navigation\MenuRules;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Support\CopyWebsiteLook;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Support\CustomerWebsites;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * CopyWebsiteLook: a website still being made (id cwlTarget()) gets the look of website A of the same customer.
 * What goes along, what stays behind, and that the source is only ever read.
 */
const CWL_HOST = 'chi-nhanh.platform.test';

beforeEach(function (): void {
    Cache::flush();
    Queue::fake();
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->source = (string) DB::table('sites')->where('id', 1)->value('ulid');
    $this->owner = blockLibraryUser(1, 'owner');
    $this->newSite = cwlTarget();
});

/** A website of customer 1, set up as every new one is and not open yet. */
function cwlTarget(string $host = CWL_HOST): int
{
    return app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'T1', siteName: 'Chi nhánh', hostname: $host, ownerEmail: test()->owner->email, ownerName: 'Chủ', defaultLocale: 'vi', locales: ['vi'],
        tenantId: 1, actorUserId: test()->owner->id, deferActivation: true, allowOverLimit: true,
    ))->id;
}

function cwlIn(int $site, Closure $use): mixed
{
    return app(Tenancy::class)->enter($site, $use);
}

function cwlCopy(?string $source = null, int $customer = 1): bool
{
    return app(CopyWebsiteLook::class)->handle($source ?? test()->source, test()->newSite, $customer, 'vi', test()->owner->id);
}

/** @param  array<string, mixed>  $value */
function cwlSet(int $site, string $group, string $key, array $value): void
{
    cwlIn($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => $group, 'key' => $key], ['value' => $value]));
}

function cwlSetting(string $group, string $key): mixed
{
    return cwlIn(test()->newSite, fn (): mixed => SiteSetting::query()->where('group_name', $group)->where('key', $key)->first()?->value);
}

/**
 * A menu of website $site shown by $areas, from [label, columns, children]; the ids by label.
 *
 * @param  list<string>  $areas
 * @param  list<array{0: string, 1: array<string, mixed>, 2?: list<mixed>}>  $tree
 * @return array<string, int>
 */
function cwlMenu(array $areas, array $tree, string $locale = 'vi', int $site = 1): array
{
    return cwlIn($site, function () use ($areas, $tree, $locale): array {
        $menu = Menu::query()->create(['handle' => 'm-'.$areas[0].'-'.$locale, 'name' => 'Menu '.$areas[0]]);
        foreach ($areas as $area) {
            MenuAssignment::query()->create(['region_key' => $area, 'locale' => $locale, 'menu_id' => $menu->id]);
        }
        $ids = [];
        $add = function (array $nodes, ?int $parent) use (&$add, &$ids, $menu, $locale): void {
            foreach ($nodes as $position => $node) {
                $item = MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $parent, 'position' => $position, ...$node[1]]);
                $item->translations()->create(['locale' => $locale, 'label' => $node[0]]);
                $ids[$node[0]] = $item->id;
                $add($node[2] ?? [], $item->id);
            }
        };
        $add($tree, null);

        return $ids;
    });
}

/** @return array<string, mixed> */
function cwlUrl(string $url, array $meta = []): array
{
    return ['link_type' => 'url', 'url' => $url, 'meta' => $meta];
}

/** @return array<string, mixed> */
function cwlTo(string $type, int $id): array
{
    return ['link_type' => $type, 'routable_type' => $type, 'routable_id' => $id];
}

function cwlCategory(string $name, string $slug, ?Taxonomy $parent = null, string $vocabulary = 'post_cat'): Taxonomy
{
    return cwlIn(1, fn (): Taxonomy => app(CreateTaxonomy::class)->handle($vocabulary, $parent, new TaxonomyData(
        names: ['vi' => $name], slugs: ['vi' => $slug], descriptions: ['vi' => 'Mô tả của '.$name], seoTitles: ['vi' => 'SEO '.$name])));
}

/** @return list<mixed> [label, what it leads to, children] of the menu area $area of the new website shows */
function cwlTree(string $area = 'primary'): array
{
    return cwlIn(test()->newSite, function () use ($area): array {
        $menu = MenuAssignment::query()->where('region_key', $area)->where('locale', 'vi')->value('menu_id');
        $items = MenuItem::query()->where('menu_id', $menu)->with('translations')->orderBy('position')->get();
        $slugs = DB::table('taxonomy_translations')->pluck('slug', 'taxonomy_id');
        $under = function (?int $parent) use (&$under, $items, $slugs): array {
            return $items->where('parent_id', $parent)->map(fn (MenuItem $i): array => [$i->translationFor('vi')?->label,
                $i->url ?? $i->dynamic_key ?? ($i->link_type === 'taxonomy' ? 'cat:'.$slugs[$i->routable_id] : $i->link_type), ...(($c = $under($i->id)) === [] ? [] : [$c])])->values()->all();
        };

        return $under(null);
    });
}

/** @return array<string, string> table → a digest of every row website A has in it, its times included */
function cwlSnapshot(): array
{
    return cwlIn(1, function (): array {
        $out = [];
        foreach (['site_settings', 'menus', 'menu_items', 'menu_item_translations', 'menu_assignments', 'taxonomies', 'taxonomy_translations', 'routes', 'entries', 'entry_translations', 'audit_logs'] as $table) {
            $out[$table] = (string) DB::scalar("select count(*) || ':' || coalesce(md5(string_agg(t::text, '|' order by t::text)), '') from {$table} t where t.site_id = 1");
        }

        return $out;
    });
}

it('copies the tokens the theme takes, the decoration without the picture and two switches of the header', function (): void {
    cwlSet(1, 'theme', 'tokens', ['color-accent' => '#123456', 'font-size' => '16px', 'bad' => 'red;}body{', 'Bad Key' => '1', 'list' => ['x']]);
    cwlSet(1, 'theme', 'heading_decor', ['style' => 'gear', 'color' => '300', 'gradient' => true, 'mask_ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'mask_keep_color' => true, 'other' => 'x']);
    cwlSet(1, 'storefront', 'header', ['sticky' => false, 'text_size' => true, 'search' => false, 'rows_version' => 1, 'rows' => [], 'phone_row' => ['id' => 'p'], 'drawer' => ['items' => []], 'saved_as' => ['by' => 1], 'top_bar' => ['items' => [['kind' => 'phone', 'text' => '0901 234 567']]]]);
    foreach ([['storefront', 'footer'], ['storefront', 'floating_contact'], ['general', 'brand'], ['general', 'site_name'], ['seo', 'defaults']] as [$group, $key]) {
        cwlSet(1, $group, $key, ['secret' => 'của A']);
    }
    $before = cwlIn($this->newSite, fn (): array => SiteSetting::query()->get()->mapWithKeys(fn (SiteSetting $s): array => [$s->group_name.'.'.$s->key => json_encode($s->value)])->all());

    expect(cwlCopy())->toBeTrue()
        ->and(cwlSetting('theme', 'tokens'))->toEqual(['color-accent' => '#123456', 'font-size' => '16px'])
        ->and(cwlSetting('theme', 'heading_decor'))->toEqual(['style' => 'gear', 'color' => '300', 'custom_color' => '', 'gradient' => false, 'custom_color_2' => '',
            'align' => 'title', 'width' => 'medium', 'weight' => 'medium', 'mask_ulid' => '', 'mask_keep_color' => false])
        ->and(cwlSetting('storefront', 'header'))->toEqual(['sticky' => false, 'text_size' => true]);
    $after = cwlIn($this->newSite, fn (): array => SiteSetting::query()->get()->mapWithKeys(fn (SiteSetting $s): array => [$s->group_name.'.'.$s->key => json_encode($s->value)])->all());
    unset($after['theme.tokens'], $after['theme.heading_decor'], $after['storefront.header'], $after['general.look_copied']);
    expect($after)->toEqual($before);
});

it('no longer says who saved the header of the new website once it was copied over', function (): void {
    cwlSet(1, 'storefront', 'header', ['sticky' => false]);
    cwlSet($this->newSite, 'storefront', 'header', ['sticky' => true, 'search' => false, 'saved_as' => ['by' => $this->owner->id, 'platform' => false, 'at' => '2026-12-01T00:00:00+00:00']]);

    expect(cwlCopy())->toBeTrue()->and(cwlSetting('storefront', 'header'))->toEqual(['sticky' => false, 'search' => false]);
});

it('copies the menus with what each item leads to, and nothing that names the source', function (): void {
    cwlIn(1, fn () => DB::table('domains')->insert(['site_id' => 1, 'hostname' => 'www.'.idn_to_ascii('anvính.test'), 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]));
    DB::table('domains')->insert(['site_id' => 2, 'hostname' => 'b-khac.test', 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);
    $machines = cwlCategory('Máy móc', 'may-moc');
    $lathes = cwlCategory('Máy tiện', 'may-tien', $machines);
    $news = cwlCategory('Tin của A', 'tin-tuc');
    [$page, $contact] = cwlIn(1, function (): array {
        $made = [];
        foreach (['gioi-thieu', 'lien-he-a'] as $slug) {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $slug, 'slug' => $slug, 'status' => 'published', 'body' => ['blocks' => []]]);
            $made[] = $entry;
        }

        return $made;
    });
    cwlSet(1, 'catalog', 'contact_page', ['entry' => $contact->ulid]);
    $ids = cwlMenu(['primary', 'footer'], [
        ['Trang chủ', ['link_type' => 'dynamic', 'dynamic_key' => 'home', 'meta' => ['icon' => 'none', 'target' => '_blank', 'device' => 'phone', 'badge' => 'new', 'description' => ['vi' => 'Về đầu', 'en' => 'Home'],
            'mega' => ['type' => 'columns', 'columns' => 3], 'image' => 'media/a/secret.webp']]],
        ['Giới thiệu', cwlTo('entry', $page->id), [
            ['Máy tiện', cwlTo('taxonomy', $lathes->id)],
            ['Gọi', cwlUrl('tel:0901234567')],
        ]],
        ['Thư', cwlUrl('mailto:a@anvinh.test')],
        ['Đối tác', cwlUrl('https://doi-tac.example/x?y=1')],
        ['Trang A', cwlUrl('https://anvính.test/a')],
        ['Trang B', cwlUrl('HTTP://WWW.B-Khac.test./b')],
        ['Có mật khẩu', cwlUrl('https://doi-tac.example@b-khac.test/')],
        ['Có đường dẫn', cwlUrl('/lien-he?x=1#map')],
        ['Không có đường dẫn', cwlUrl('/gioi-thieu')],
        ['Tin', cwlTo('taxonomy', $news->id)],
        ['Liên hệ', cwlTo('entry', $contact->id)],
        ['Nhóm', ['link_type' => 'dynamic', 'dynamic_key' => 'group'], [['Bài', cwlTo('entry', $page->id)]]],
        ['Nhóm máy', cwlUrl('#'), [['Máy móc', cwlTo('taxonomy', $machines->id)]]],
        ['Khối', ['link_type' => 'dynamic', 'dynamic_key' => 'search', 'meta' => ['mega' => ['type' => 'block', 'block' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']]]],
        ['Đã xoá', cwlUrl('https://doi-tac.example/xoa'), [['Con', cwlUrl('https://doi-tac.example/con')]]],
        ['Ẩn', cwlTo('entry', $page->id) + ['meta' => ['hidden' => true]], [['Con ẩn', cwlUrl('https://doi-tac.example/an')]]],
    ]);
    cwlIn(1, function () use ($ids): void {
        MenuItem::query()->whereKey($ids['Đã xoá'])->delete();
        MenuAssignment::query()->create(['region_key' => 'handheld', 'locale' => 'vi', 'same_as_region' => 'primary']);
    });
    $source = cwlSnapshot();
    $other = DB::table('sites')->orderBy('id')->get()->toJson();

    expect(cwlCopy())->toBeTrue()->and(cwlTree())->toBe([
        ['Trang chủ', 'home'],
        ['Máy tiện', 'cat:may-tien'],
        ['Đối tác', 'https://doi-tac.example/x?y=1'],
        ['Có đường dẫn', '/lien-he?x=1#map'],
        ['Tin', 'cat:tin-tuc'],
        ['Liên hệ', 'entry'],
        ['Nhóm máy', '#', [['Máy móc', 'cat:may-moc']]],
        ['Khối', 'search'],
        ['Con ẩn', 'https://doi-tac.example/an'],
    ])->and(cwlTree('footer'))->toBe(cwlTree())
        ->and(cwlSnapshot())->toBe($source)
        ->and(DB::table('sites')->orderBy('id')->get()->toJson())->toBe($other);

    cwlIn($this->newSite, function (): void {
        $of = fn (string $label): MenuItem => MenuItem::query()->whereHas('translations', fn ($q) => $q->where('label', $label))->firstOrFail();
        // the footer opens no panel but the header does; what is not the menu's own stays behind; a group of the
        // starter's menu keeps its code (the home and the news), and the others get none of the two
        expect($of('Trang chủ')->meta)->toEqual(['code' => 'g1', 'icon' => 'none', 'target' => '_blank', 'device' => 'phone', 'badge' => 'new', 'description' => ['vi' => 'Về đầu'], 'mega' => ['type' => 'columns', 'columns' => 3]])
            ->and($of('Tin')->meta)->toBe(['code' => 'g2'])
            ->and($of('Khối')->meta)->toBe(['code' => 'g8'])
            ->and($of('Con ẩn')->meta)->toEqual(['code' => 'g9', 'hidden' => true])
            ->and($of('Liên hệ')->routable_id)->toBe(SiteRoute::query()->where('path', '/lien-he')->value('entry_id'))
            // the starter's menu was taken over, with none of its items left, in the trash either
            ->and(Menu::query()->count())->toBe(1)
            ->and(MenuItem::withTrashed()->count())->toBe(10)
            ->and(MenuAssignment::query()->where('region_key', 'handheld')->value('same_as_region'))->toBe('primary')
            // made empty, under the ones above them; the news one is the starter's
            ->and(DB::table('taxonomy_translations')->orderBy('slug')->get(['name', 'slug', 'description', 'seo_title'])->map(fn (stdClass $r): array => array_values((array) $r))->all())
            ->toBe([['Máy móc', 'may-moc', null, null], ['Máy tiện', 'may-tien', null, null], ['Tin tức', 'tin-tuc', null, null]])
            ->and(Taxonomy::query()->whereNotNull('parent_id')->sole()->parent_id)->toBe(DB::table('taxonomy_translations')->where('slug', 'may-moc')->value('taxonomy_id'))
            ->and(SiteRoute::query()->whereIn('path', ['/may-moc', '/may-tien', '/tin-tuc'])->count())->toBe(3);
        $row = AuditLog::query()->where('action', CopyWebsiteLook::ACTION)->sole();
        expect($row->site_id)->toBe(test()->newSite)->and($row->meta)->toEqual(['from' => test()->source, 'tokens' => 0, 'areas' => 3, 'items' => 10, 'categories' => 2]);
    });
});

it('leaves out a category the new website refuses, with its item, and keeps the rest', function (): void {
    cwlIn($this->newSite, fn () => SiteRoute::query()->create(['locale' => 'vi', 'path' => '/thep', 'entry_id' => SiteRoute::query()->where('path', '/')->value('entry_id')]));
    $steel = cwlCategory('Thép', 'thep');
    cwlMenu(['primary'], [['Thép', cwlTo('taxonomy', $steel->id), [['Đối tác', cwlUrl('https://doi-tac.example/')]]]]);
    expect(cwlCopy())->toBeTrue()->and(cwlTree())->toBe([['Đối tác', 'https://doi-tac.example/']]);
    cwlIn($this->newSite, fn () => expect(Taxonomy::query()->count())->toBe(1));
});

it('keeps no more levels than the areas that show the menu draw', function (): void {
    $tree = [['5', cwlUrl('https://doi-tac.example/5')]];
    foreach (['4', '3', '2', '1'] as $n) {
        $tree = [[$n, cwlUrl('https://doi-tac.example/'.$n), $tree]];
    }
    cwlMenu(['primary'], $tree);
    cwlMenu(['handheld'], [['Riêng', cwlUrl('https://dien-thoai.example/')]]);
    cwlCopy();
    cwlIn($this->newSite, fn () => expect(MenuItem::query()->where('url', 'like', 'https://doi-tac.example/%')->count())->toBe(3));
});

it('keeps the levels of the header under a handheld menu with nothing to show', function (bool $post, int $kept): void {
    $tree = [['5', cwlUrl('https://doi-tac.example/5')]];
    foreach (['4', '3', '2', '1'] as $n) {
        $tree = [[$n, cwlUrl('https://doi-tac.example/'.$n), $tree]];
    }
    cwlMenu(['primary'], $tree);
    // a page stays behind with the website it is of
    cwlMenu(['handheld'], $post ? [['Bài', cwlTo('entry', (int) cwlIn(1, fn () => SiteRoute::query()->where('path', '/')->value('entry_id')))]] : []);
    expect(cwlCopy())->toBeTrue();
    cwlIn($this->newSite, fn () => expect(MenuItem::query()->where('url', 'like', 'https://doi-tac.example/%')->count())->toBe($kept));
})->with(['no item at all' => [false, 4], 'only a page that is not copied' => [true, 4]]);

it('leaves out an address on the host of the media libraries, however it is written', function (): void {
    config(['media.cloudflare.base' => 'https://media.example.test/cdn', 'media.imgproxy.base' => 'http://www.img.example.test:8081']);
    cwlMenu(['primary'], [
        ['Tải catalogue', cwlUrl('https://media.example.test/aaaaaa/catalogue-0123456789ab.pdf')],
        ['Chữ hoa, www, cổng', cwlUrl('HTTPS://WWW.Media.Example.Test.:8443/aaaaaa/catalogue-0123456789ab.pdf')],
        ['Ảnh', cwlUrl('http://img.example.test/insecure/plain/aaaaaa/anh-0123456789ab.webp')],
        ['Không giao thức', cwlUrl('//media.example.test/aaaaaa/catalogue-0123456789ab.pdf')],
        ['Đối tác', cwlUrl('https://example.test/catalogue.pdf')],
    ]);
    expect(cwlCopy())->toBeTrue()->and(cwlTree())->toBe([['Đối tác', 'https://example.test/catalogue.pdf']]);
});

it('keeps the levels the deepest of the areas that show a menu draws', function (array $areas, ?string $follower, int $kept): void {
    $tree = [['5', cwlUrl('https://doi-tac.example/5')]];
    foreach (['4', '3', '2', '1'] as $n) {
        $tree = [[$n, cwlUrl('https://doi-tac.example/'.$n), $tree]];
    }
    cwlMenu($areas, $tree);
    if ($follower !== null) {
        cwlIn(1, fn () => MenuAssignment::query()->create(['region_key' => $follower, 'locale' => 'vi', 'same_as_region' => $areas[0]]));
    }
    expect(cwlCopy())->toBeTrue();
    cwlIn($this->newSite, fn () => expect(MenuItem::query()->where('url', 'like', 'https://doi-tac.example/%')->count())->toBe($kept));
})->with([
    'the footer alone' => [['footer'], null, 2],
    'the header and the footer, the handheld panel showing the header\'s' => [['primary', 'footer'], null, 4],
    'the header, and the handheld panel with nothing of its own' => [['primary'], null, 4],
    'the header, and the handheld panel that follows it' => [['primary'], 'handheld', 4],
]);

it('keeps no label whose items are all deeper than its areas draw', function (): void {
    $deep = cwlCategory('Sâu', 'sau');
    cwlMenu(['footer'], [['Nhóm', cwlUrl('#'), [
        ['Nhãn', cwlUrl('#'), [['Sâu', cwlTo('taxonomy', $deep->id)]]],
        ['Nhóm con', ['link_type' => 'dynamic', 'dynamic_key' => 'group'], [['Đối tác sâu', cwlUrl('https://doi-tac.example/sau')]]],
        ['Đối tác', cwlUrl('https://doi-tac.example/')],
    ]]]);
    expect(cwlCopy())->toBeTrue()->and(cwlTree('footer'))->toBe([['Nhóm', '#', [['Đối tác', 'https://doi-tac.example/']]]]);
    // nor a category only such an item leads to
    cwlIn($this->newSite, fn () => expect(Taxonomy::query()->count())->toBe(1));
});

it('hands the devices of an item left out down to what was under it', function (string $above, string $own, array $meta): void {
    cwlMenu(['primary'], [['Gọi', cwlUrl('tel:0901234567', ['device' => $above]), [['Con', cwlUrl('https://doi-tac.example/', ['device' => $own])]]]]);
    expect(cwlCopy())->toBeTrue()->and(cwlTree())->toBe([['Con', 'https://doi-tac.example/']]);
    cwlIn($this->newSite, fn () => expect(MenuItem::query()->sole()->meta)->toEqual(['code' => 'g3', ...$meta]));
})->with([
    'the one above on phones only' => ['phone', 'all', ['device' => 'phone']],
    'the same for both' => ['phone', 'phone', ['device' => 'phone']],
    'its own only' => ['all', 'desktop', ['device' => 'desktop']],
    'on no device both are on' => ['phone', 'desktop', ['device' => 'desktop', 'hidden' => true]],
]);

it('takes over no menu that is shown elsewhere too', function (string $area, string $locale): void {
    $starter = cwlIn($this->newSite, function () use ($area, $locale): int {
        $menu = (int) MenuAssignment::query()->where('region_key', 'primary')->sole()->menu_id;
        MenuAssignment::query()->create(['region_key' => $area, 'locale' => $locale, 'menu_id' => $menu]);

        return $menu;
    });
    cwlMenu(['primary'], [['Đối tác', cwlUrl('https://doi-tac.example/')]]);
    expect(cwlCopy())->toBeTrue()->and(cwlTree())->toBe([['Đối tác', 'https://doi-tac.example/']]);
    cwlIn($this->newSite, fn () => expect(MenuAssignment::query()->where('region_key', $area)->where('locale', $locale)->sole()->menu_id)->toBe($starter)
        ->and(MenuItem::query()->where('menu_id', $starter)->count())->toBe(2)->and(Menu::query()->count())->toBe(2));
})->with(['in another area' => ['footer', 'vi'], 'in another language' => ['primary', 'en']]);

it('leaves out a category under one the new website refuses, with its item', function (): void {
    cwlIn($this->newSite, fn () => SiteRoute::query()->create(['locale' => 'vi', 'path' => '/thep', 'entry_id' => SiteRoute::query()->where('path', '/')->value('entry_id')]));
    $plate = cwlCategory('Thép tấm', 'thep-tam', cwlCategory('Thép', 'thep'));
    cwlMenu(['primary'], [['Thép tấm', cwlTo('taxonomy', $plate->id)], ['Đối tác', cwlUrl('https://doi-tac.example/')]]);
    expect(cwlCopy())->toBeTrue()->and(cwlTree())->toBe([['Đối tác', 'https://doi-tac.example/']]);
    cwlIn($this->newSite, fn () => expect(Taxonomy::query()->count())->toBe(1));
});

it('makes a category of products as one, and a tag not at all', function (): void {
    $pumps = cwlCategory('Máy bơm', 'may-bom', cwlCategory('Máy', 'may', null, 'product_cat'), 'product_cat');
    $tag = cwlCategory('Nhãn', 'nhan', null, 'post_tag');
    cwlMenu(['primary'], [['Máy bơm', cwlTo('taxonomy', $pumps->id)], ['Nhãn', cwlTo('taxonomy', $tag->id)]]);
    expect(cwlCopy())->toBeTrue()->and(cwlTree())->toBe([['Máy bơm', 'cat:may-bom']]);
    cwlIn($this->newSite, fn () => expect(Taxonomy::query()->orderBy('id')->pluck('vocabulary')->all())->toBe(['post_cat', 'product_cat', 'product_cat']));
});

it('makes a hundred categories at most, the ones above them counted', function (): void {
    $items = array_map(fn (int $n): array => ["Loại {$n}", cwlTo('taxonomy', cwlCategory("Loại {$n}", "loai-{$n}")->id)], range(1, 99));
    $under = cwlCategory('Dưới', 'duoi', cwlCategory('Trên', 'tren'));
    $last = cwlCategory('Cuối', 'cuoi');
    $over = cwlCategory('Thừa', 'thua');
    cwlMenu(['primary'], [...$items, ['Dưới', cwlTo('taxonomy', $under->id)], ['Cuối', cwlTo('taxonomy', $last->id)], ['Thừa', cwlTo('taxonomy', $over->id)]]);
    expect(cwlCopy())->toBeTrue()->and(array_column(cwlTree(), 0))->toBe([...array_column($items, 0), 'Cuối']);
    cwlIn($this->newSite, fn () => expect(Taxonomy::query()->count())->toBe(101)); // and the starter's news
});

it('copies no more items than a menu may hold', function (): void {
    cwlMenu(['primary'], [['Đối tác', cwlUrl('https://doi-tac.example/')]]);
    cwlIn(1, function (): void {
        $first = MenuItem::query()->sole();
        MenuItem::query()->insert(array_map(fn (int $n): array => ['site_id' => 1, 'menu_id' => $first->menu_id, 'position' => $n, 'link_type' => 'url', 'url' => 'https://doi-tac.example/'.$n, 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()], range(1, MenuRules::ITEMS_MAX)));
    });
    expect(cwlCopy())->toBeTrue();
    cwlIn($this->newSite, fn () => expect(MenuItem::query()->count())->toBe(MenuRules::ITEMS_MAX));
});

it('locks the website before it asks whether the look is there already', function (): void {
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(cwlCopy())->toBeTrue();
    $log = collect(DB::getQueryLog());
    DB::disableQueryLog();
    $locked = $log->search(fn (array $q): bool => str_contains($q['query'], 'from "sites"') && str_contains($q['query'], 'for no key update'));
    $asked = $log->search(fn (array $q): bool => str_starts_with($q['query'], 'select') && in_array(CopyWebsiteLook::KEY, $q['bindings'], true));
    expect($locked)->toBeInt()->and($asked)->toBeInt()->toBeGreaterThan($locked)
        ->and($log[$locked]['bindings'])->toContain($this->newSite);
});

it('keeps the starter menu when the source has none in the language, or none of its items can go along', function (): void {
    $starter = [['Trang chủ', 'home'], ['Tin tức', 'cat:tin-tuc']];
    expect(cwlTree())->toBe($starter);
    cwlMenu(['primary'], [['Home', ['link_type' => 'dynamic', 'dynamic_key' => 'home']]], 'en');
    cwlMenu(['primary'], [['Gọi', cwlUrl('tel:0901234567')]]);
    expect(cwlCopy())->toBeTrue()->and(cwlTree())->toBe($starter);
});

it('copies once, and never onto a website that is open', function (): void {
    cwlSet(1, 'theme', 'tokens', ['color-accent' => '#111111']);
    expect(cwlCopy())->toBeTrue();
    cwlSet($this->newSite, 'theme', 'tokens', ['color-accent' => '#222222']);
    cwlIn($this->newSite, fn () => MenuItem::query()->delete());
    $rows = cwlIn($this->newSite, fn (): array => [SiteSetting::query()->count(), AuditLog::query()->count()]);
    expect(cwlCopy())->toBeTrue()->and(cwlSetting('theme', 'tokens'))->toBe(['color-accent' => '#222222'])->and(cwlTree())->toBe([])
        ->and(cwlIn($this->newSite, fn (): array => [SiteSetting::query()->count(), AuditLog::query()->count()]))->toBe($rows);

    $this->newSite = cwlTarget('chi-nhanh-2.platform.test');
    DB::table('sites')->where('id', $this->newSite)->update(['status' => 'active']);
    expect(cwlCopy())->toBeFalse()->and(cwlSetting('theme', 'tokens'))->toBeNull()->and(cwlSetting(CopyWebsiteLook::GROUP, CopyWebsiteLook::KEY))->toBeNull();
});

it('copies onto a website paused before it ever opened, not onto one paused after', function (): void {
    cwlSet(1, 'theme', 'tokens', ['color-accent' => '#111111']);
    $pause = fn (string $from, array $meta): bool => DB::transaction(fn (): bool => app(TrialSiteGuard::class)->pause($this->newSite, 'over_limit', $meta, $from));
    expect($pause('provisioning', ['via' => 'paid_website']))->toBeTrue();
    // it opened, and was paused again
    DB::table('sites')->where('id', $this->newSite)->update(['status' => 'active']);
    expect($pause('active', []))->toBeTrue()->and(cwlCopy())->toBeFalse()->and(cwlSetting('theme', 'tokens'))->toBeNull();

    $this->newSite = cwlTarget('chi-nhanh-2.platform.test');
    expect($pause('provisioning', ['via' => 'paid_website']))->toBeTrue()->and(cwlCopy())->toBeTrue()->and(cwlSetting('theme', 'tokens'))->toBe(['color-accent' => '#111111'])
        ->and(DB::table('sites')->where('id', $this->newSite)->value('status'))->toBe('paused');

    // a member or staff opened it, or paying did, or it was paused for being idle: the status alone says nothing of it
    foreach ([PauseIdleTrialSites::AUDIT, ResumeIdleSite::AUDIT, ReopenPaidSites::AUDIT] as $i => $action) {
        $this->newSite = cwlTarget('chi-nhanh-mo-'.$i.'.platform.test');
        expect($pause('provisioning', ['via' => 'paid_website']))->toBeTrue();
        Audit::record($action, ['site_id' => $this->newSite]);
        expect(cwlCopy())->toBeFalse($action)->and(cwlSetting('theme', 'tokens'))->toBeNull();
    }

    // the same website taken back to being made: what it was before still counts
    DB::table('sites')->where('id', $this->newSite)->update(['status' => 'provisioning']);
    expect(cwlCopy())->toBeFalse()->and(cwlSetting('theme', 'tokens'))->toBeNull();
    $this->newSite = cwlTarget('chi-nhanh-lai.platform.test');
    expect($pause('provisioning', ['via' => 'paid_website']))->toBeTrue();
    DB::table('sites')->where('id', $this->newSite)->update(['status' => 'provisioning']);
    expect(cwlCopy())->toBeTrue();

    // paused with no word of why
    $this->newSite = cwlTarget('chi-nhanh-3.platform.test');
    DB::table('sites')->where('id', $this->newSite)->update(['status' => 'paused']);
    expect(cwlCopy())->toBeFalse();
});

it('says that a look was copied, whatever became of the website it is from', function (): void {
    $looks = app(CopyWebsiteLook::class);
    $b = (string) DB::table('sites')->where('id', 2)->value('ulid');
    expect($looks->hasOne($this->newSite))->toBeFalse()->and(cwlCopy())->toBeTrue()->and(cwlCopy($b))->toBeFalse();
    DB::table('sites')->where('id', 1)->update(['deleted_at' => now()]);
    expect($looks->hasOne($this->newSite))->toBeTrue()->and(cwlSetting(CopyWebsiteLook::GROUP, CopyWebsiteLook::KEY))->toBe(['from' => $this->source]);
});

it('reads no website that is not a live one of the customer', function (Closure $change, ?string $source = null, int $customer = 1): void {
    cwlSet(1, 'theme', 'tokens', ['color-accent' => '#111111']);
    $change();
    $entered = [];
    DB::listen(function (QueryExecuted $query) use (&$entered): void {
        if (str_contains($query->sql, 'set_config')) {
            $entered[] = $query->bindings;
        }
    });
    expect(cwlCopy($source, $customer))->toBeFalse()->and($entered)->toBe([])
        ->and(cwlSetting('theme', 'tokens'))->toBeNull();
})->with([
    'in the trash' => [fn () => DB::table('sites')->where('id', 1)->update(['deleted_at' => now()])],
    'stopped by staff' => [fn () => DB::table('sites')->where('id', 1)->update(['status' => 'suspended'])],
    'another customer\'s' => [function (): void {
        DB::connection('pgsql_admin')->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['tenant_id' => 2]);
    }],
    'unknown' => [fn (): null => null, '01ARZ3NDEKTSV4RRFFQ69G5FAV'],
]);

it('leaves the starter look whole when a fault comes at any step', function (string $needle): void {
    $category = cwlCategory('Máy móc', 'may-moc');
    cwlSet(1, 'theme', 'tokens', ['color-accent' => '#111111']);
    cwlMenu(['primary'], [['Máy', cwlTo('taxonomy', $category->id)]]);
    $state = fn (): array => cwlIn($this->newSite, fn (): array => [cwlRows('site_settings'), cwlRows('menus'), cwlRows('menu_items'), cwlRows('menu_item_translations'), cwlRows('menu_assignments'), cwlRows('taxonomies'), cwlRows('routes')]);
    $before = $state();
    $left = 1;
    DB::listen(function (QueryExecuted $query) use ($needle, &$left): void {
        if ($left > 0 && str_starts_with($query->sql, $needle)) {
            $left--;
            throw new RuntimeException('fault');
        }
    });
    expect(fn (): bool => cwlCopy())->toThrow(RuntimeException::class, 'fault')
        ->and($left)->toBe(0)->and($state())->toBe($before)->and(cwlTree())->toBe([['Trang chủ', 'home'], ['Tin tức', 'cat:tin-tuc']]);
    // the next try copies all of it
    expect(cwlCopy())->toBeTrue()->and(cwlTree())->toBe([['Máy', 'cat:may-moc']]);
})->with(['insert into "site_settings"', 'insert into "taxonomies"', 'insert into "taxonomy_translations"', 'delete from "menu_items"', 'insert into "menu_items"', 'insert into "menu_item_translations"']);

function cwlRows(string $table): string
{
    return (string) DB::scalar("select coalesce(string_agg(t::text, '|' order by t.id), '') from {$table} t where t.site_id = ?", [test()->newSite]);
}

it('asks as many queries for four hundred items as for four', function (): void {
    $queries = function (int $many): int {
        $this->newSite = cwlTarget("dem-{$many}.platform.test");
        cwlIn(1, function (): void {
            MenuAssignment::query()->delete();
            Menu::query()->delete();
        });
        cwlMenu(['primary'], array_map(fn (int $n): array => ["Mục {$n}", cwlUrl("https://doi-tac.example/{$n}"), [["Con {$n}", cwlUrl('/lien-he')]]], range(1, $many)));
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect(cwlCopy())->toBeTrue();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    $few = $queries(2);
    expect($queries(200))->toBe($few)->and($few)->toBeLessThanOrEqual(60);
});

it('offers the live websites of the customer by name, the current one always', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $row = fn (int $n, array $with): array => [...['ulid' => sprintf('SITEX%021d', $n), 'tenant_id' => 1, 'code' => 'x000'.$n.'x', 'name' => 'X', 'status' => 'active', 'deleted_at' => null, 'created_at' => now(), 'updated_at' => now()], ...$with];
    $admin->table('sites')->insert([$row(1, ['tenant_id' => 2]), $row(2, ['deleted_at' => now()]), $row(3, ['status' => 'suspended']), $row(4, ['status' => 'paused', 'name' => '1 tạm dừng'])]);
    expect(array_column(CustomerWebsites::of(1, 100), 'name'))->toBe(['1 tạm dừng', 'A', 'B'])
        ->and(array_column(CustomerWebsites::of(2, 2), 'name'))->toBe(['1 tạm dừng', 'B']);
});
