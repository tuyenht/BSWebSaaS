<?php

declare(strict_types=1);

use App\Modules\Admin\Models\SiteChromeVersion;
use App\Modules\Admin\Support\Settings\ChromeSiteFacts;
use App\Modules\Admin\Support\Settings\ChromeVersions;
use App\Modules\Admin\Support\Settings\SavedChrome;
use App\Modules\Admin\Support\Settings\SetNoticeBar;
use App\Modules\Admin\Support\Settings\SetPlaces;
use App\Modules\Admin\Support\Settings\SetSiteChrome;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Actions\Menus\SettleAreaCodes;
use App\Modules\Cms\Models\BlockUsage;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSettingPlacement;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\SiteLocale as Languages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Rows\RowsProblem;
use App\Modules\Theme\Chrome\Rows\RowsRejected;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function crIn(int $site, Closure $do): mixed
{
    return app(Tenancy::class)->enter($site, $do);
}

function crAdmin(string $role = 'super_admin'): User
{
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));

    return $user->fresh();
}

function crMember(): User
{
    $user = User::factory()->create(['name' => 'Chị Lan']);
    crIn(1, fn () => grantRole($user, 'site-admin', ['settings.manage']));

    return $user->fresh();
}

function crValue(string $key, int $site = 1): ?array
{
    return crIn($site, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', $key)->first()?->value);
}

function crPut(string $key, array $value, int $site = 1): void
{
    crIn($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => $key], ['value' => $value]));
}

/** @return array<string, string> */
function crSeen(): array
{
    return SetSiteChrome::seen(crValue('header'), crValue('footer'), crValue('notice'));
}

/** @param  array<string, array<array-key, mixed>>  $parts  header, footer, last, notice */
function crSave(array $parts, ?array $seen = null): SavedChrome
{
    $seen ??= crSeen();

    return crIn(1, fn () => app(SetSiteChrome::class)->saveRows($parts['header'] ?? null, $parts['footer'] ?? null, $parts['last'] ?? null, $parts['notice'] ?? null, $seen));
}

/** @return list<string> what a save is refused for */
function crRefused(Closure $save): array
{
    try {
        $save();
    } catch (RowsRejected $e) {
        return array_map(static fn (RowsProblem $p): string => "{$p->fault->value} {$p->path}", $e->problems);
    } catch (SettingsChangeRejected $e) {
        return ["{$e->reason} {$e->field}"];
    }

    return [];
}

/** @param  list<array<string, mixed>>  ...$cells */
function crFooter(array ...$cells): array
{
    return ['rows_version' => 1, 'rows' => [['id' => 'r1', 'bg' => 'dark', 'cells' => $cells]]];
}

/** @param  list<array<string, mixed>>  $left */
function crHeader(array $left = [], array $row = []): array
{
    return [
        'rows_version' => 1,
        'rows' => [['id' => 'top', 'bg' => 'dark', ...$row, 'cells' => [$left, [], []]], ['id' => 'main', 'bg' => 'light', 'cells' => [[['id' => 'logo', 't' => 'logo']], [], []]]],
        'phone_row' => ['id' => 'phone', 'bg' => 'dark', 'cells' => [[['id' => 'burger', 't' => 'burger']], [], []]],
        'drawer' => ['items' => []],
    ];
}

/** @return array{block: string, form: string, media: string, file: string, page: string} ulids */
function crThings(int $site, string $key = 'khoi'): array
{
    return crIn($site, function () use ($site, $key): array {
        $media = static fn (string $name, string $mime): string => Media::query()->create([
            'collection' => 'library', 'slug' => $key, 'hash' => hash('sha256', $site.$key.$name), 'storage_key' => ($site === 1 ? 'aaaaaa' : 'bbbbbb')."/{$key}-{$name}", 'disk' => 'r2',
            'original_filename' => $name, 'mime' => $mime, 'size' => 10,
        ])->refresh()->ulid;

        return [
            'block' => ContentBlock::query()->create(['key' => $key, 'name' => $key, 'status' => 'published'])->refresh()->ulid,
            'form' => Form::query()->create(['key' => $key, 'name' => ['vi' => $key], 'status' => 'active'])->refresh()->ulid,
            'media' => $media('anh.png', 'image/png'),
            'file' => $media('bang-gia.pdf', 'application/pdf'),
            'page' => Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()])->refresh()->ulid,
        ];
    });
}

/** @return list<list<array<string, mixed>>> the cells of a footer that points at all of them */
function crCells(array $things, string $group = 'g1'): array
{
    return [
        [['id' => 'a', 't' => 'block', 'pick' => $things['block']], ['id' => 'b', 't' => 'form', 'pick' => $things['form']]],
        [['id' => 'c', 't' => 'img', 'text' => ['vi' => 'Ảnh'], 'pics' => [$things['media']]], ['id' => 'd', 't' => 'link', 'text' => ['vi' => 'Bảng giá'], 'do' => ['k' => 'file', 'media' => $things['file']]]],
        [['id' => 'e', 't' => 'link', 'text' => ['vi' => 'Liên hệ'], 'do' => ['k' => 'page', 'page' => $things['page']]], ['id' => 'f', 't' => 'branch', 'pick' => 'kho'], ['id' => 'g', 't' => 'menu', 'pick' => $group]],
    ];
}

/** @param  list<string>  $labels  one group each */
function crMenu(string $area, array $labels, string $locale = 'vi', int $site = 1): int
{
    return crIn($site, function () use ($area, $labels, $locale): int {
        $menu = Menu::query()->create(['name' => $area.$locale, 'handle' => $area.'-'.$locale]);
        foreach ($labels as $i => $label) {
            $group = MenuItem::query()->create(['menu_id' => $menu->id, 'link_type' => 'url', 'url' => '/'.$area.$i, 'position' => $i]);
            $group->translations()->create(['locale' => $locale, 'label' => $label]);
        }
        MenuAssignment::query()->updateOrCreate(['region_key' => $area, 'locale' => $locale], ['menu_id' => $menu->id, 'same_as_region' => null]);

        return $menu->id;
    });
}

it('saves the rows, what they use and the version they replace together, and keeps the keys of other screens', function (): void {
    $things = crThings(1);
    $menu = crMenu('footer', ['Sản phẩm', 'Hỗ trợ']);
    crPut('header', ['sticky' => true, 'search' => false, 'drawer_tone' => 'dark', 'drawer_products' => false]);
    crPut('footer', ['about' => ['vi' => 'Cũ'], 'factories' => [['key' => 'kho', 'title' => 'Kho']], 'copyright' => ['start_year' => 2010]]);
    $this->actingAs($admin = crAdmin());

    $saved = crSave(['header' => crHeader(), 'footer' => crFooter(...crCells($things)), 'last' => ['copyright' => ['holder' => ['vi' => 'Công ty Mẫu'], 'links' => 'g2'], 'credit' => []]]);

    $header = crValue('header');
    $footer = crValue('footer');
    expect($saved->warnings)->toBe([])
        ->and($header)->toMatchArray(['sticky' => true, 'search' => false, 'drawer_tone' => 'dark', 'drawer_products' => false, 'rows_version' => 1])
        ->and($footer)->toMatchArray(['about' => ['vi' => 'Cũ'], 'factories' => [['key' => 'kho', 'title' => 'Kho']], 'rows_version' => 1])
        ->and($footer['copyright'])->toEqual(['holder' => ['vi' => 'Công ty Mẫu'], 'links' => 'g2'])
        ->and($footer)->not->toHaveKey('credit')
        ->and($footer['saved_as'])->toMatchArray(['by' => $admin->id, 'platform' => true]);
    crIn(1, function () use ($menu): void {
        expect(BlockUsage::query()->count())->toBe(1)->and(FormSettingPlacement::query()->count())->toBe(1)
            ->and(Mediable::query()->where('mediable_type', 'site_setting')->count())->toBe(2)
            ->and(MenuItem::query()->where('menu_id', $menu)->orderBy('position')->get()->map(fn (MenuItem $row) => $row->meta['code'] ?? null)->all())->toBe(['g1', 'g2'])
            ->and(Menu::query()->findOrFail($menu)->meta['next_group'])->toBe(3);
        $version = SiteChromeVersion::query()->sole();
        expect($version->header)->toEqual(['sticky' => true, 'search' => false, 'drawer_tone' => 'dark', 'drawer_products' => false])
            ->and($version->footer['about'])->toBe(['vi' => 'Cũ'])->and($version->footer)->not->toHaveKey('rows_version');
        $log = AuditLog::query()->where('action', 'settings.chrome.changed')->sole();
        expect($log->meta)->toEqual(['parts' => ['header', 'footer'], 'rows' => true]);
    });
});

it('writes nothing at all when one of its steps fails', function (): void {
    $things = crThings(1);
    $menu = crMenu('footer', ['Sản phẩm']);
    crPut('header', ['sticky' => true]);
    crPut('footer', ['factories' => [['key' => 'kho', 'title' => 'Kho']]]);
    $this->actingAs(crAdmin());

    // the last step: a notice that is on without words in the default language
    expect(crRefused(fn () => crSave(['header' => crHeader(), 'footer' => crFooter(...crCells($things)), 'notice' => ['on' => true, 'texts' => ['en' => 'Closed']]])))
        ->toBe(['no_words notice.texts.vi'])
        ->and(crValue('header'))->toBe(['sticky' => true])
        ->and(crValue('footer'))->toBe(['factories' => [['key' => 'kho', 'title' => 'Kho']]])
        ->and(crValue('notice'))->toBeNull();
    crIn(1, function () use ($menu): void {
        expect(SiteChromeVersion::query()->count())->toBe(0)->and(BlockUsage::query()->count())->toBe(0)
            ->and(Menu::query()->findOrFail($menu)->meta['next_group'] ?? null)->toBeNull()
            ->and(AuditLog::query()->where('action', 'settings.chrome.changed')->count())->toBe(0);
    });
});

it('refuses what another save changed meanwhile, and only for the part it changed', function (): void {
    crPut('header', ['sticky' => true]);
    crPut('footer', ['about' => ['vi' => 'Cũ']]);
    $this->actingAs(crAdmin());
    $seen = crSeen();
    crPut('footer', ['about' => ['vi' => 'Người khác']]);

    expect(crRefused(fn () => crSave(['header' => crHeader(), 'footer' => crFooter([])], $seen)))->toBe(['conflict footer'])
        ->and(crValue('header'))->toBe(['sticky' => true]);
    crSave(['header' => crHeader()], $seen);
    expect(crValue('header')['rows_version'])->toBe(1)
        ->and(crRefused(fn () => crSave(['header' => crHeader([['id' => 'x', 't' => 'email']])], $seen)))->toBe(['conflict header'])
        ->and(crRefused(fn () => crSave(['notice' => ['on' => false, 'texts' => []]], ['notice' => 'khac'])))->toBe(['conflict notice'])
        ->and(crRefused(fn () => crSave(['header' => crHeader()], [])))->toBe(['conflict header']);
});

it('refuses a last line another save changed meanwhile, and writes nothing', function (array $theirs): void {
    $this->actingAs(crAdmin());
    crSave(['footer' => crFooter([]), 'last' => ['copyright' => ['start_year' => 2010]]]);
    $seen = crSeen();
    crPut('footer', $now = [...crValue('footer'), ...$theirs]);

    expect(crRefused(fn () => crSave(['last' => ['copyright' => ['start_year' => 2012]]], $seen)))->toBe(['conflict last_line'])
        ->and(crValue('footer'))->toEqual($now);
    crSave(['footer' => crFooter([['id' => 'm', 't' => 'email']])], $seen);   // the rows are a part of their own
    expect(crValue('footer'))->toMatchArray($theirs);
})->with(['the copyright' => [['copyright' => ['start_year' => 2011]]], 'the credit' => [['credit' => ['label' => 'Họ']]]]);

it('gives up when somebody else holds the menu whose codes it settles, and writes nothing', function (): void {
    $menu = crMenu('footer', ['Sản phẩm']);
    $this->actingAs(crAdmin());
    $other = DB::connection('pgsql_admin');
    $other->beginTransaction();
    try {
        $other->table('menus')->where('id', $menu)->lockForUpdate()->first();
        expect(crRefused(fn () => crSave(['header' => crHeader(), 'footer' => crFooter([])])))->toBe(['busy chrome']);
    } finally {
        $other->rollBack();
    }

    expect(crValue('header'))->toBeNull()->and(crValue('footer'))->toBeNull();
});

it('takes no change of the places, the search or the phone menu for a conflict', function (): void {
    crPut('header', ['sticky' => true]);
    $this->actingAs(crAdmin());
    $seen = crSeen();
    crPut('header', ['sticky' => true, 'search' => false, 'drawer_products' => false, 'drawer_tone' => 'dark']);
    crIn(1, fn () => app(SetPlaces::class)->handle([['key' => 'kho', 'title' => 'Kho']], SetSiteChrome::fingerprint([])));

    crSave(['header' => crHeader(), 'footer' => crFooter([['id' => 'f', 't' => 'branch', 'pick' => 'kho']])], $seen);

    expect(crValue('header')['drawer_products'])->toBeFalse()
        ->and(crValue('footer')['factories'][0]['key'])->toBe('kho')
        ->and(crValue('footer'))->not->toHaveKey(StorefrontChrome::PLACES_ONLY);
});

it('refuses what is not on this website, each with its place', function (): void {
    $theirs = crThings(2);
    crMenu('footer', ['A', 'B', 'C'], site: 2);
    crPut('footer', ['factories' => [['key' => 'kho', 'title' => 'Kho']]], 2);
    crPut('footer', ['legal' => ['show_contact' => true]]);
    crMenu('footer', ['Sản phẩm']);
    $this->actingAs(crAdmin());

    expect(crRefused(fn () => crSave([
        'header' => crHeader([['id' => 'x', 't' => 'link', 'text' => ['vi' => 'Trang'], 'do' => ['k' => 'page', 'page' => $theirs['page']]]]),
        'footer' => crFooter(...crCells($theirs, 'g3')),
        'last' => ['copyright' => ['links' => 'g2']],
    ])))->toBe([
        'gone header.rows.0.cells.0.0.do.page',
        'gone footer.rows.0.cells.0.0.pick', 'gone footer.rows.0.cells.0.1.pick',
        'gone footer.rows.0.cells.1.0.pics.0', 'gone footer.rows.0.cells.1.1.do.media',
        'gone footer.rows.0.cells.2.0.do.page', 'gone footer.rows.0.cells.2.1.pick', 'gone footer.rows.0.cells.2.2.pick',
        'gone last_line.copyright.links',
    ])
        ->and(crRefused(fn () => crSave(['notice' => ['on' => false, 'texts' => [], 'do' => ['k' => 'page', 'page' => $theirs['page']]]])))->toBe(['gone notice.do.page'])
        ->and(crValue('footer'))->toBe(['legal' => ['show_contact' => true]])->and(crValue('notice'))->toBeNull();
});

it('takes no picture for a document, nor a document for a picture', function (): void {
    $things = crThings(1);
    $this->actingAs(crAdmin());

    expect(crRefused(fn () => crSave(['footer' => crFooter([
        ['id' => 'c', 't' => 'img', 'text' => ['vi' => 'Ảnh'], 'pics' => [$things['file']]],
        ['id' => 'd', 't' => 'link', 'text' => ['vi' => 'Tệp'], 'do' => ['k' => 'file', 'media' => $things['media']]],
    ])])))->toBe(['gone footer.rows.0.cells.0.0.pics.0', 'gone footer.rows.0.cells.0.1.do.media']);
});

it('names every problem of every part at once', function (): void {
    $this->actingAs(crAdmin());

    expect(crRefused(fn () => crSave([
        'header' => crHeader([['id' => 'x', 't' => 'phone'], ['id' => 'x', 't' => 'email']]),
        'footer' => [...crFooter([]), 'factories' => []],
        'last' => ['copyright' => ['start_year' => 1800]],
        'notice' => ['on' => true, 'texts' => ['vi' => 'Nghỉ'], 'bg' => 'pink'],
    ])))->toBe(['id header.rows.0.cells.0.1.id', 'unknown_field footer.factories', 'year last_line.copyright.start_year', 'option notice.bg'])
        ->and(crRefused(fn () => crSave(['footer' => [...crFooter([]), 'columns_fallback' => 'khac']])))->toBe(['unknown_field footer.columns_fallback']);
});

it('does not judge again an item left as it was, so one whose block is gone holds nothing up', function (): void {
    $things = crThings(1);
    $this->actingAs(crAdmin());
    $item = ['id' => 'a', 't' => 'block', 'pick' => $things['block']];
    crSave(['footer' => crFooter([$item])]);
    crIn(1, fn () => ContentBlock::query()->where('ulid', $things['block'])->firstOrFail()->delete());

    crSave(['footer' => crFooter([['id' => 'm', 't' => 'email']], [$item])]);
    expect(crValue('footer')['rows'][0]['cells'][1][0]['pick'])->toBe($things['block'])
        ->and(crRefused(fn () => crSave(['footer' => crFooter([$item], [[...$item, 'id' => 'moi']])])))->toBe(['gone footer.rows.0.cells.1.0.pick']);
});

it('writes nothing, keeps no version and says nothing when nothing changed', function (): void {
    $this->actingAs(crAdmin());
    $notice = ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ'], 'until' => '2030-02-20', 'bg' => 'soft'];
    $parts = ['header' => crHeader(), 'footer' => crFooter([['id' => 'm', 't' => 'email']]), 'last' => ['copyright' => ['start_year' => 2010], 'credit' => []], 'notice' => $notice];
    crSave($parts);
    $before = [crValue('header'), crValue('footer'), crValue('notice')];
    $this->travel(5)->minutes();
    crSave($parts);

    expect([crValue('header'), crValue('footer'), crValue('notice')])->toBe($before);
    crIn(1, fn () => expect(SiteChromeVersion::query()->count())->toBe(0)   // the website had neither before the first save
        ->and(AuditLog::query()->whereIn('action', ['settings.chrome.changed', 'settings.notice_bar.changed'])->count())->toBe(2));
});

it('names the platform for a save in a support session, and a later save of the places does not change whose it is', function (): void {
    request()->setLaravelSession(app('session')->driver());
    $member = crMember();
    $this->actingAs($member);
    app(SupportSession::class)->start(crAdmin(), $member, 1, 'Kiểm tra', now()->addMinutes(30));
    crSave(['footer' => crFooter([])]);
    app(SupportSession::class)->end();
    $savedAt = crValue('footer')['saved_as']['at'];

    $this->travel(5)->minutes();
    crIn(1, fn () => app(SetPlaces::class)->handle([['title' => 'Kho']], SetSiteChrome::fingerprint([])));
    $this->actingAs(crAdmin());
    crSave(['footer' => crFooter([['id' => 'm', 't' => 'email']])]);

    crIn(1, function () use ($member, $savedAt): void {
        $version = app(ChromeVersions::class)->latest()->sole();
        expect($version->by_platform)->toBeTrue()->and($version->saved_by)->toBe($member->id)
            ->and($version->saved_at->toIso8601String())->toBe($savedAt)
            ->and(ChromeVersions::savedByName($version))->toBe(__('admin.support.staff'))
            ->and(app(ChromeVersions::class)->find($version->ulid)?->footer)->not->toHaveKey('saved_as');
    });
});

it('names the platform for the older screen saved in a support session too', function (): void {
    request()->setLaravelSession(app('session')->driver());
    $member = crMember();
    $this->actingAs($member);
    app(SupportSession::class)->start(crAdmin(), $member, 1, 'Kiểm tra', now()->addMinutes(30));
    crIn(1, fn () => app(SetSiteChrome::class)->handle([], ['about' => ['vi' => 'Cũ']], null, ''));
    app(SupportSession::class)->end();
    $savedAt = crValue('footer')['saved_as']['at'];

    $this->travel(5)->minutes();
    $this->actingAs(crAdmin());
    crSave(['footer' => crFooter([])]);

    $version = crIn(1, fn () => app(ChromeVersions::class)->latest()->sole());
    expect($version->by_platform)->toBeTrue()->and($version->saved_by)->toBe($member->id)
        ->and($version->saved_at->toIso8601String())->toBe($savedAt)->and(ChromeVersions::savedByName($version))->toBe(__('admin.support.staff'));
});

it('names for a version who saved last of the header and the footer', function (Closure $first, Closure $second, ?bool $byPlatform): void {
    $this->freezeSecond();
    $this->actingAs(crAdmin());
    $first();
    $this->travel(2)->days();
    $this->actingAs($last = crAdmin());
    $second();
    $savedAt = now()->toIso8601String();

    $this->travel(2)->days();
    $this->actingAs(crAdmin());
    crSave(['footer' => crFooter([['id' => 'moi', 't' => 'email']])]);

    $version = crIn(1, fn () => app(ChromeVersions::class)->latest()->first());
    expect($version->saved_by)->toBe($byPlatform === null ? null : $last->id)->and($version->by_platform)->toBe($byPlatform)->and($version->saved_at->toIso8601String())->toBe($savedAt);
})->with([
    'both as rows' => [fn () => crSave(['header' => crHeader()]), fn () => crSave(['footer' => crFooter([])]), true],
    'the footer on the older screen' => [fn () => crSave(['header' => crHeader()]), fn () => crIn(1, fn () => app(SetSiteChrome::class)->handle([], ['about' => ['vi' => 'B']], null, '')), true],
    'the footer by a save without a mark' => [fn () => crSave(['header' => crHeader()]), fn () => crPut('footer', ['about' => ['vi' => 'B']]), null],
    'the header, after a footer without a mark' => [fn () => crPut('footer', ['about' => ['vi' => 'A']]), fn () => crSave(['header' => crHeader()]), true],
]);

it('does not name who saved only the places for the header of a website without a footer of its own', function (): void {
    $this->freezeSecond();
    $this->actingAs($author = crAdmin());
    crSave(['header' => crHeader()]);
    $savedAt = now()->toIso8601String();
    $this->travel(2)->days();
    $this->actingAs(crAdmin());
    crIn(1, fn () => app(SetPlaces::class)->handle([['key' => 'kho', 'title' => 'Kho']], SetSiteChrome::fingerprint([])));

    $this->travel(2)->days();
    $this->actingAs(crAdmin());
    crSave(['header' => crHeader([['id' => 'x', 't' => 'email']])]);

    $version = crIn(1, fn () => app(ChromeVersions::class)->latest()->first());
    expect($version->saved_by)->toBe($author->id)->and($version->by_platform)->toBeTrue()->and($version->saved_at->toIso8601String())->toBe($savedAt);
});

it('names nobody, but keeps the time, for a version that holds only places', function (): void {
    $this->freezeSecond();
    $this->actingAs(crAdmin());
    crIn(1, fn () => app(SetPlaces::class)->handle([['key' => 'kho', 'title' => 'Kho']], SetSiteChrome::fingerprint([])));
    $savedAt = now()->toIso8601String();

    $this->travel(2)->days();
    $this->actingAs(crAdmin());
    crSave(['header' => crHeader()]);

    $version = crIn(1, fn () => app(ChromeVersions::class)->latest()->sole());
    expect($version->saved_by)->toBeNull()->and($version->saved_at->toIso8601String())->toBe($savedAt);
});

it('saves over a mark it cannot use, naming nobody it does not know', function (array $mark, bool $known, ?string $at): void {
    $this->freezeSecond();
    $this->actingAs($admin = crAdmin());
    crPut('footer', ['about' => ['vi' => 'Cũ'], 'saved_as' => ['by' => $known ? $admin->id : 999999999, 'platform' => true, ...$mark]]);
    $at ??= now()->toIso8601String();

    $this->travel(1)->days();
    crSave(['footer' => crFooter([])]);

    $version = crIn(1, fn () => SiteChromeVersion::query()->sole());
    expect($version->saved_by)->toBe($known ? $admin->id : null)->and($version->by_platform)->toBeTrue()->and($version->saved_at->toIso8601String())->toBe($at);
})->with([
    'a time that is none' => [['at' => 'hôm qua'], true, null],
    'a time that is no text' => [['at' => ['x']], true, null],
    'a time of another zone' => [['at' => '2026-12-01T07:00:00+07:00'], true, '2026-12-01T00:00:00+00:00'],
    'an account of another database' => [['at' => '2026-12-01T00:00:00+00:00'], false, '2026-12-01T00:00:00+00:00'],
]);

it('refuses who may not open the screen', function (string $who): void {
    match ($who) {
        'nobody' => auth()->logout(),
        'a member' => $this->actingAs(crMember()),
        default => $this->actingAs(crAdmin('support')),
    };

    expect(fn () => crSave(['footer' => crFooter([])]))->toThrow(AuthorizationException::class)
        ->and(fn () => crIn(1, fn () => app(SetSiteChrome::class)->keepAsVersion(null, crFooter([]))))->toThrow(AuthorizationException::class)
        ->and(crValue('footer'))->toBeNull();
})->with(['staff without the role', 'a member', 'nobody']);

it('keeps the rows that lost to another save as a version, and the website as it is', function (): void {
    crPut('header', ['sticky' => true]);
    crPut('footer', ['about' => ['vi' => 'Của họ'], 'saved_as' => ['by' => 1, 'platform' => false, 'at' => '2026-12-01T00:00:00+00:00']]);
    $this->actingAs($admin = crAdmin());
    $mine = crFooter([['id' => 'm', 't' => 'email']]);

    crIn(1, fn () => app(SetSiteChrome::class)->keepAsVersion(null, $mine, ['copyright' => ['start_year' => 2010]]));

    expect(crValue('footer')['about'])->toBe(['vi' => 'Của họ'])->and(crValue('footer'))->not->toHaveKey('rows');
    $version = crIn(1, fn () => SiteChromeVersion::query()->sole());
    expect($version->saved_by)->toBe($admin->id)->and($version->by_platform)->toBeTrue()->and($version->header)->toBe(['sticky' => true])
        ->and($version->footer['rows'])->toEqual($mine['rows'])->and($version->footer['copyright'])->toBe(['start_year' => 2010])->and($version->footer)->not->toHaveKey('saved_as');
});

it('warns of what a visitor will not see, and saves all the same', function (): void {
    crIn(1, fn () => SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]));
    app(Languages::class)->forget();
    crMenu('footer', ['Sản phẩm', 'Hỗ trợ']);
    crMenu('footer', ['Products'], 'en');
    $this->actingAs(crAdmin());

    $saved = crSave([
        'header' => crHeader([['id' => 'x', 't' => 'email', 'dev' => 'phone'], ['id' => 'p', 't' => 'phone', 'pick' => 'mat-roi']], ['dev' => 'desk']),
        'footer' => crFooter([['id' => 't', 't' => 'title', 'text' => ['vi' => 'Liên kết']], ['id' => 'g', 't' => 'menu', 'pick' => 'g1'], ['id' => 'h', 't' => 'menu', 'pick' => 'g2']]),
        'notice' => ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ']],
    ]);

    expect($saved->warnings)->toBe([
        ['code' => 'item_on_no_screen', 'at' => 'header.rows.0.cells.0.0', 'languages' => []],
        ['code' => 'phone_gone', 'at' => 'header.rows.0.cells.0.1', 'languages' => []],
        ['code' => 'words_missing', 'at' => 'footer.rows.0.cells.0.0.text', 'languages' => ['en']],
        ['code' => 'group_missing', 'at' => 'footer.rows.0.cells.0.2', 'languages' => ['en']],
        ['code' => 'words_missing', 'at' => 'notice.texts', 'languages' => ['en']],
    ])->and(crValue('footer')['rows_version'])->toBe(1);
});

it('judges and warns of a notice by the words it ends up with, and only the languages it is given', function (): void {
    crIn(1, fn () => SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]));
    app(Languages::class)->forget();
    $this->actingAs(crAdmin());
    $stored = ['vi' => 'Nghỉ lễ', 'en' => str_repeat('a', 400), 'EN_us' => 'Closed'];
    crPut('notice', ['on' => true, 'texts' => $stored]);

    expect(crSave(['notice' => ['on' => true, 'texts' => ['vi' => 'Nghỉ Tết']]])->warnings)->toBe([])
        ->and(crSave(['notice' => ['on' => true, 'texts' => []]])->warnings)->toBe([])
        ->and(crValue('notice')['texts'])->toEqual([...$stored, 'vi' => 'Nghỉ Tết'])
        ->and(crRefused(fn () => crSave(['notice' => ['on' => true, 'texts' => ['en' => str_repeat('b', 400)]]])))->toBe(['long_words notice.texts.en'])
        ->and(crRefused(fn () => crSave(['notice' => ['on' => true, 'texts' => ['vi' => '']]])))->toBe(['no_words notice.texts.vi'])
        // the switch is the stored one when it is not given
        ->and(crSave(['notice' => ['texts' => ['en' => '']]])->warnings)->toBe([['code' => 'words_missing', 'at' => 'notice.texts', 'languages' => ['en']]])
        ->and(crSave(['notice' => ['on' => false, 'texts' => []]])->warnings)->toBe([]);
});

it('stores what an item points at as it is looked up, however it was typed', function (): void {
    $things = crThings(1);
    crPut('footer', ['factories' => [['key' => 'kho', 'title' => 'Kho']]]);
    crMenu('footer', ['Sản phẩm']);
    $this->actingAs(crAdmin());

    crSave(['footer' => crFooter(...crCells(array_map(strtolower(...), $things))), 'notice' => ['on' => false, 'texts' => [], 'do' => ['k' => 'page', 'page' => strtolower($things['page'])]]]);

    expect(crValue('footer')['rows'][0]['cells'])->toEqual(crCells($things))->and(crValue('notice')['do']['page'])->toBe($things['page']);
});

it('asks no more questions of the database for many items than for a few', function (): void {
    $this->actingAs(crAdmin());
    $count = function (int $items): int {
        $cells = [[], [], [['id' => 'p', 't' => 'img', 'text' => ['vi' => 'Ảnh'], 'pics' => []]]];
        foreach (range(1, $items) as $n) {
            $things = crThings(1, "khoi-{$items}-{$n}-".uniqid());
            $cells[0][] = ['id' => "l{$n}", 't' => 'link', 'text' => ['vi' => 'Trang'], 'do' => ['k' => 'page', 'page' => $things['page']]];
            $cells[1][] = ['id' => "b{$n}", 't' => 'block', 'pick' => $things['block']];
            $cells[2][0]['pics'][] = $things['media'];
        }
        $seen = crSeen();
        DB::enableQueryLog();
        DB::flushQueryLog();
        crSave(['footer' => crFooter(...$cells)], $seen);
        $asked = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $asked;
    };
    $count(1);

    expect($count(3))->toBe($count(1));
});

it('keeps a last line off a footer that has no rows, and the older screen off one that has', function (): void {
    $this->actingAs(crAdmin());
    expect(crRefused(fn () => crSave(['last' => ['copyright' => ['start_year' => 2010]]])))->toBe(['rows_missing last_line'])
        ->and(crValue('footer'))->toBeNull();

    crSave(['footer' => crFooter([])]);
    crSave(['last' => ['copyright' => ['start_year' => 2010], 'credit' => []]]);
    $old = fn (array $header, array $footer) => crIn(1, fn () => app(SetSiteChrome::class)->handle($header, $footer, null, ''));
    expect(crValue('footer')['copyright'])->toBe(['start_year' => 2010])
        ->and(crRefused(fn () => $old([], ['copyright.start_year' => 2011])))->toBe(['rows_saved footer']);
    $old(['sticky' => false], []);   // the header is not rows yet
    crSave(['header' => crHeader()]);
    expect(crRefused(fn () => $old(['sticky' => true], [])))->toBe(['rows_saved header']);
});

it('leaves the last day, the target and the background of a notice alone when only its words are saved', function (): void {
    $things = crThings(1);
    $this->actingAs(crAdmin());
    $options = ['until' => '2030-02-20', 'do' => ['k' => 'page', 'page' => $things['page']], 'bg' => 'soft'];
    crSave(['notice' => ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ', 'en' => 'Closed'], ...$options]]);
    crIn(1, fn () => app(SetNoticeBar::class)->handle(null, ['vi' => 'Nghỉ Tết']));
    expect(crValue('notice'))->toEqual(['on' => true, 'texts' => ['vi' => 'Nghỉ Tết', 'en' => 'Closed'], ...$options]);

    crSave(['notice' => ['on' => true, 'texts' => ['vi' => 'Nghỉ Tết', 'en' => '']]]);
    expect(crValue('notice'))->toEqual(['on' => true, 'texts' => ['vi' => 'Nghỉ Tết']]);
});

it('saves the rows today\'s header and footer come to, whatever the website had', function (?array $footer, array $menus, array $shown): void {
    crIn(1, function (): void {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Liên hệ', 'slug' => 'lien-he', 'status' => 'published']);
        SiteRoute::query()->updateOrCreate(['locale' => 'vi', 'path' => '/lien-he'], ['entry_id' => $page->id]);
        SiteProfile::query()->create(['phone' => '0901 234 567', 'app_store_url' => 'https://apps.apple.com/vn/app/id1']);
    });
    crPut('header', ['top_bar' => ['items' => [['kind' => 'link', 'text' => 'Liên hệ', 'url' => '/lien-he']]]]);
    if ($footer !== null) {
        crPut('footer', $footer);
    }
    foreach ($menus as $area => $labels) {
        crMenu($area, $labels);
    }
    $this->actingAs(crAdmin());

    DB::enableQueryLog();
    DB::flushQueryLog();
    [$today, $facts] = crIn(1, fn (): array => [app(ChromeSiteFacts::class)->today(), app(ChromeSiteFacts::class)->facts()]);
    $writes = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => preg_match('/\A\s*(insert|update|delete)\b/i', $sql) === 1);
    DB::disableQueryLog();
    $saved = crSave(['header' => $today['header'], 'footer' => $today['footer'], 'last' => ['copyright' => $today['copyright'], 'credit' => $today['credit']]]);

    $stored = crValue('footer');
    $picks = array_values(array_filter(array_map(static fn (array $cell): ?string => $cell[0]['pick'] ?? null, $stored['rows'][0]['cells'])));
    expect($writes)->toBe([])->and($saved->warnings)->toBe([])->and($facts->apps)->toBeTrue()
        ->and($facts->branches)->toBe(array_column($footer['factories'] ?? [], 'key'))
        ->and($facts->menus)->toBe(isset($menus['footer']) ? $shown : [])
        ->and([$facts->contactPage, $facts->forms, $facts->languages])->toBe([null, [], ['vi']])
        ->and(crValue('header')['rows'][0]['cells'][0][0]['do']['k'])->toBe('page')
        ->and(StorefrontChrome::footer($stored, 'vi', 'vi'))->not->toBeNull()
        ->and($picks)->toBe($shown)
        // the first footer of its own keeps the main menu's links, whether there are any yet or not
        ->and($stored['columns_fallback'] ?? null)->toBe(StorefrontChrome::hasFooter($footer) ? $footer['columns_fallback'] ?? null : 'primary')
        ->and(array_intersect_key($stored, $footer ?? []))->toEqual(array_diff_key($footer ?? [], [StorefrontChrome::PLACES_ONLY => true]));
})->with([
    'no footer, no menu' => [null, [], []],
    'no footer, the main menu stands in' => [null, ['primary' => ['Trang chủ', 'Giới thiệu']], ['g1']],
    'only places' => [['factories' => [['key' => 'kho', 'title' => 'Kho']], 'places_only' => true], ['primary' => ['Trang chủ']], ['g1']],
    'a footer without a menu' => [['about' => ['vi' => 'Lời giới thiệu'], 'columns_fallback' => 'primary'], ['primary' => ['Trang chủ']], ['g1']],
    'a footer that never fell back' => [['about' => ['vi' => 'Lời giới thiệu']], ['primary' => ['Trang chủ']], []],
    'a footer with its menu' => [['about' => ['vi' => 'Lời giới thiệu'], 'columns_fallback' => 'primary'], ['primary' => ['Trang chủ'], 'footer' => ['Sản phẩm', 'Hỗ trợ']], ['g1', 'g2']],
]);

it('names nobody for a header saved without a mark, whoever stamped it last', function (): void {
    crPut('header', ['sticky' => true]);
    crIn(1, fn () => SiteSetting::query()->where('key', 'header')->toBase()->update(['updated_by' => crAdmin()->id]));
    $this->actingAs(crAdmin());
    crSave(['header' => crHeader()]);

    expect(crIn(1, fn () => app(ChromeVersions::class)->latest()->sole())->saved_by)->toBeNull();
});

it('keeps the part of the last line a save does not give', function (): void {
    $this->actingAs(crAdmin());
    crSave(['footer' => crFooter([]), 'last' => ['copyright' => ['start_year' => 2010], 'credit' => ['label' => ['vi' => 'Bảo Sơn']]]]);
    crSave(['last' => ['copyright' => ['start_year' => 2012]]]);

    expect(crValue('footer')['copyright'])->toBe(['start_year' => 2012])
        ->and(crValue('footer')['credit'])->toBe(['label' => ['vi' => 'Bảo Sơn']]);
});

it('warns of a picked group that is hidden, and does not refuse it', function (): void {
    $menu = crMenu('footer', ['Sản phẩm', 'Hỗ trợ']);
    crIn(1, fn () => MenuItem::query()->where('menu_id', $menu)->orderByDesc('position')->first()->update(['meta' => ['hidden' => true]]));
    $this->actingAs(crAdmin());

    $saved = crSave(['footer' => crFooter([['id' => 'h', 't' => 'menu', 'pick' => 'g2']])]);

    expect($saved->warnings)->toBe([['code' => 'group_missing', 'at' => 'footer.rows.0.cells.0.0', 'languages' => ['vi']]]);
});

it('passes over a menu deleted while the codes of its area are being settled', function (): void {
    $menu = crMenu('footer', ['Sản phẩm']);
    $deleted = false;
    DB::listen(function ($query) use (&$deleted, $menu): void {
        if (! $deleted && str_contains($query->sql, 'from "menu_assignments"')) {
            $deleted = true;
            Menu::query()->whereKey($menu)->delete();
        }
    });

    $codes = crIn(1, fn () => app(SettleAreaCodes::class)->handle('footer', ['vi'], 'vi'));

    expect($deleted)->toBeTrue()->and($codes)->toBe(['vi' => []]);
});

it('settles no codes outside a transaction', function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    expect(fn () => app(SettleAreaCodes::class)->handle('footer', ['vi'], 'vi'))->toThrow(LogicException::class);
});

it('takes the main menu for a footer menu whose groups are all hidden, in each language by itself', function (bool $defaultHasMenu, bool $mainMenu): void {
    crIn(1, fn () => SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]));
    app(Languages::class)->forget();
    $menus = [crMenu('footer', ['Products', 'Help'], 'en'), ...$defaultHasMenu ? [crMenu('footer', ['Sản phẩm', 'Hỗ trợ'])] : []];
    crIn(1, fn () => MenuItem::query()->whereIn('menu_id', $menus)->get()->each->update(['meta' => ['hidden' => true]]));
    if ($mainMenu) {
        crMenu('primary', ['Trang chủ']);
        crMenu('primary', ['Home'], 'en');
    }
    crPut('footer', ['rows_version' => 1, 'rows' => [], 'columns_fallback' => 'primary']);
    $this->actingAs(crAdmin());
    $save = fn (string $pick) => crSave(['footer' => [...crFooter([['id' => 'h', 't' => 'menu', 'pick' => $pick]]), 'columns_fallback' => 'primary']]);
    $warned = [['code' => 'group_missing', 'at' => 'footer.rows.0.cells.0.0', 'languages' => ['vi', 'en']]];

    expect($save('g1')->warnings)->toBe($mainMenu ? [] : $warned);
    if ($defaultHasMenu) {
        // a hidden group keeps its code: warned of, not refused
        expect($save('g2')->warnings)->toBe($warned);
    }
})->with([
    'the default language has a menu' => [true, true],
    'it has none' => [false, true],
    'there is no main menu to stand in' => [true, false],
]);
