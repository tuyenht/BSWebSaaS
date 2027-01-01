<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Admin\Navigation\MenuPlace;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The sidebar says which link is the page being viewed — to assistive technology (aria-current)
 * and by shape as well as color: resting items are white/.85, too close to the current item's white
 * to tell them apart by color alone (WCAG 1.4.1). A screen below an entry (a post being edited, under
 * its section's list) opens that entry's group and marks it too: aria-current is then "true", since the
 * link is not the page itself.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, site_profile_translations, site_profiles, site_settings,
         platform_settings, site_locales, site_modules, content_sections, domains, sites, tenants,
         tenant_users, users restart identity cascade'
    );
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();

    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Demo', siteName: 'Demo', hostname: 'demo.platform.test',
        ownerEmail: 'owner@demo.test', ownerName: 'Demo Owner',
        ownerPassword: 'a-strong-password', locales: ['vi'], modules: ['cms', 'media'],
    ));
});

function sidebarOf(string $html): string
{
    preg_match('/<aside\b.*?<\/aside>/s', $html, $sidebar);

    return $sidebar[0] ?? '';
}

function sidebarOwner(): User
{
    return User::query()->where('email', 'owner@demo.test')->firstOrFail();
}

it('marks the current page link, and only it, as the current page', function (): void {
    $sidebar = sidebarOf((string) $this->actingAs(sidebarOwner())->get('http://demo.platform.test/admin')->assertOk()->getContent());

    expect(substr_count($sidebar, 'aria-current="page"'))->toBe(1)
        ->and($sidebar)->toMatch('/<a href="http:\/\/demo\.platform\.test\/admin"\s+wire:navigate\s+aria-label="[^"]*"\s+aria-current="page"/');
});

it('marks a page inside a group on its own link, and the group row by shape only', function (): void {
    $sidebar = sidebarOf((string) $this->actingAs(sidebarOwner())->get('http://demo.platform.test/admin/content?section=posts')->assertOk()->getContent());

    expect(substr_count($sidebar, 'aria-current="page"'))->toBe(1)
        ->and($sidebar)->toMatch('/<a href="[^"]*\/admin\/content\?section=posts"\s+wire:navigate\s+aria-current="page"/')
        // The group row is a disclosure button, not a page: it never says "page", and in the vertical menu nothing
        // at all. In the other two layouts it says "true" while the list with the marked link is out of sight
        // (hiddenHere(), tests/js/admin-menu-layouts.test.mjs).
        ->and($sidebar)->not->toMatch('/<button[^>]*\saria-current=/')
        ->and(preg_match_all('/<button[^>]*\s:aria-current="([^"]*)"/', html_entity_decode($sidebar, ENT_QUOTES), $bound))->toBeGreaterThan(0)
        ->and(array_filter($bound[1], fn (string $rule): bool => preg_match("/^(hiddenHere\('[\w-]+'\)|moreHere && drop !== '\+more') \? 'true' : null$/", $rule) !== 1))->toBe([]);
});

it('marks only the child row while its group is open, and the group row once the group closes', function (): void {
    $sidebar = sidebarOf((string) $this->actingAs(sidebarOwner())->get('http://demo.platform.test/admin/content?section=posts')->assertOk()->getContent());
    $mark = 'bg-sidebar-active shadow-[inset_3px_0_0_var(--color-sidebar-fg-active)]';

    preg_match('/<button\b[^>]*\bis-trail\b[^>]*>/s', $sidebar, $group);
    preg_match('/<a href="[^"]*\/admin\/content\?section=posts"[^>]*>/s', $sidebar, $child);

    expect($group)->not->toBeEmpty()
        // First paint = the group open: the group row is bold and bright, without the bar and fill…
        ->and($group[0])->toMatch('/\sclass="[^"]*\bfont-semibold\b[^"]*\btext-sidebar-fg-active\b[^"]*"/')
        ->and($group[0])->not->toMatch('/\sclass="[^"]*bg-sidebar-active[^"]*"/')
        // …which takes them back only when another group is opened (groupLook, tests/js/admin-nav.test.mjs: the
        // menu's place can change while the page stays), and on the collapsed rail (.is-trail).
        ->and($group[0])->toContain(':class="groupLook(\'posts\')"')
        ->and(html_entity_decode($sidebar))->toContain($mark."')\"")
        // The bar and fill sit on the current page's own link.
        ->and($child[0] ?? '')->toContain($mark)
        ->and((string) file_get_contents(resource_path('css/admin-chrome.css')))->toContain('.admin-sidebar .is-trail {');
});

/** A post category of site 1 with a content section built on it. */
function scpSection(string $key, int $order): Taxonomy
{
    return app(Tenancy::class)->enter(1, function () use ($key, $order): Taxonomy {
        $root = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => $order]);
        $root->translations()->create(['locale' => 'vi', 'name' => Str::headline($key), 'slug' => $key]);
        app(TaxonomyPaths::class)->refreshBranch($root->id);
        ContentSection::query()->create(['key' => $key, 'label' => Str::headline($key), 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => $order]);

        return $root;
    });
}

/** The key of a new page (no section), or of a new post filed under the section with $key. */
function scpEntry(?string $key): string
{
    return app(Tenancy::class)->enter(1, function () use ($key): string {
        $entry = Entry::query()->create(['type' => $key === null ? 'page' : 'post', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Máy tiện '.$key, 'slug' => 'may-tien-'.($key ?? 'trang'), 'status' => 'draft', 'body' => ['blocks' => []]]);
        if ($key !== null) {
            $entry->assignCategories([(int) ContentSection::query()->where('key', $key)->value('taxonomy_id')]);
        }

        return $entry->ulid;
    });
}

/**
 * What the side menu shows: the group unfolded on the first paint, the marked entries with their
 * aria-current (address => value), and the trail drawn above the page by the shell.
 *
 * @return array{group: string, unfolded: list<string>, marked: array<string, string>, trail: list<string>}
 */
function scpMenu(string $html, string $sidebar = 'admin-sidebar'): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $marked = [];
    foreach ($dom->querySelectorAll('#'.$sidebar.' nav [aria-current]') as $link) {
        $href = (string) $link->getAttribute('href');
        $marked[(string) preg_replace('~^https?://[^/]+~', '', $href)] = (string) $link->getAttribute('aria-current');
        // the look and the word go together, and the page's own entry is not fetched ahead
        expect(explode(' ', (string) $link->getAttribute('class')))->toContain('bg-sidebar-active')
            ->and($link->hasAttribute('data-nav-warm'))->toBeFalse();
    }
    $unfolded = array_filter(iterator_to_array($dom->querySelectorAll('#'.$sidebar.' nav button[aria-expanded="true"]')), fn (Element $b): bool => $b->nextElementSibling?->hasAttribute('x-cloak') === false);

    return [
        'group' => (string) $dom->querySelector('#'.$sidebar.' nav')?->getAttribute('data-active-group'),
        'unfolded' => array_values(array_map(fn (Element $b): string => trim((string) $b->textContent), $unfolded)),
        'marked' => $marked,
        'trail' => array_values(array_map(fn (Element $e): string => trim((string) $e->textContent), iterator_to_array($dom->querySelectorAll('main > nav[aria-label="'.__('admin.breadcrumb').'"] :is(a.underline, [aria-current])')))),
    ];
}

// [the screen's address, the group it unfolds ('' = none), the entry it marks => its aria-current]
dataset('screens of the website admin', [
    'pages' => [[
        ['/admin/content', 'pages', ['/admin/content?section=pages' => 'page']],
        ['/admin/content?section=pages', 'pages', ['/admin/content?section=pages' => 'page']],
        ['/admin/content?section[]=posts', 'pages', ['/admin/content?section=pages' => 'page']],
        ['/admin/content/create', 'pages', ['/admin/content/create?section=pages' => 'page']],
        ['/admin/content/create?section[]=posts', 'pages', ['/admin/content/create?section=pages' => 'page']], // no name: a page
        ['/admin/content/create?section=pages', 'pages', ['/admin/content/create?section=pages' => 'page']],
        ['/admin/content/{page}/edit', 'pages', ['/admin/content?section=pages' => 'true']],
        ['/admin/content/{page}/edit?locale=vi', 'pages', ['/admin/content?section=pages' => 'true']],
    ]],
    'posts of each section' => [[
        ['/admin/content?section=posts', 'posts', ['/admin/content?section=posts' => 'page']],
        ['/admin/content/create?section=posts', 'posts', ['/admin/content/create?section=posts' => 'page']],
        ['/admin/content/{post}/edit', 'posts', ['/admin/content?section=posts' => 'true']],
        ['/admin/content/create?section=dich-vu', 'dich-vu', ['/admin/content/create?section=dich-vu' => 'page']],
        ['/admin/content/{service}/edit', 'dich-vu', ['/admin/content?section=dich-vu' => 'true']],
        // the post decides, not a section left in its address
        ['/admin/content/{service}/edit?section=posts', 'dich-vu', ['/admin/content?section=dich-vu' => 'true']],
    ]],
    'categories' => [[
        ['/admin/taxonomies?section=posts', 'posts', ['/admin/taxonomies?section=posts' => 'page']],
        ['/admin/taxonomies/{category}/bands/after_list', 'dich-vu', ['/admin/taxonomies?section=dich-vu' => 'true']],
        ['/admin/taxonomies?section=catalog', 'catalog', ['/admin/taxonomies?section=catalog' => 'page']],
        // no section asked for: no section's categories are shown
        ['/admin/taxonomies', '', []],
    ]],
    'products' => [[
        ['/admin/catalog', 'catalog', ['/admin/catalog' => 'page']],
        ['/admin/catalog/create', 'catalog', ['/admin/catalog/create' => 'page']],
        ['/admin/catalog/{product}/edit', 'catalog', ['/admin/catalog' => 'true']],
    ]],
    'a section the menu does not show' => [[
        ['/admin/content/{hidden}/edit', '', []],
        ['/admin/content?section='.LegalDocumentSection::KEY, '', []],
        ['/admin/content?section=khong-co', '', []],
        ['/admin/content/create?section=khong-co', '', []],
    ]],
    'tools and system' => [[
        ['/admin', '', ['/admin' => 'page']],
        ['/admin/media', '', ['/admin/media' => 'page']],
        ['/admin/forms', '', ['/admin/forms' => 'page']],
        ['/admin/forms/{lead}', '', ['/admin/forms' => 'true']],
        ['/admin/form-builder', '', ['/admin/form-builder' => 'page']],
        ['/admin/form-builder/create/quote', '', ['/admin/form-builder' => 'true']],
        ['/admin/form-builder/{form}/edit', '', ['/admin/form-builder' => 'true']],
        ['/admin/menus', '', ['/admin/menus' => 'page']],
        ['/admin/blocks', '', ['/admin/blocks' => 'page']],
        ['/admin/blocks/{block}/edit', '', ['/admin/blocks' => 'true']],
        ['/admin/users', '', ['/admin/users' => 'page']],
        ['/admin/roles', '', ['/admin/roles' => 'page']],
        ['/admin/activity', '', ['/admin/activity' => 'page']],
    ]],
    'settings' => [[
        ['/admin/settings/general', '', ['/admin/settings/general#settings-menu' => 'page']],
        ['/admin/settings/seo', '', ['/admin/settings/general#settings-menu' => 'true']],
        ['/admin/settings/plan-usage', '', ['/admin/settings/general#settings-menu' => 'true']],
        ['/admin/settings/plan-usage/log', '', ['/admin/settings/general#settings-menu' => 'true']],
        ['/admin/settings/permalinks', '', ['/admin/settings/general#settings-menu' => 'true']],
        ['/admin/settings/redirects', '', ['/admin/settings/general#settings-menu' => 'true']],
        ['/admin/settings/backup', '', ['/admin/settings/general#settings-menu' => 'true']],
        ['/admin/settings/domains', '', ['/admin/settings/general#settings-menu' => 'true']],
    ]],
    'the member\'s own screens, in no menu' => [[
        ['/admin/account', '', []],
        ['/admin/notifications', '', []],
        ['/admin/search?q=may', '', []],
    ]],
]);

it('unfolds the group of the open screen and marks its one entry', function (array $screens): void {
    $service = scpSection('dich-vu', 5);
    scpSection(LegalDocumentSection::KEY, 6);
    $keys = [
        '{page}' => scpEntry(null), '{post}' => scpEntry('posts'), '{service}' => scpEntry('dich-vu'), '{hidden}' => scpEntry(LegalDocumentSection::KEY),
        '{category}' => $service->ulid,
        ...app(Tenancy::class)->enter(1, function (): array {
            $product = Product::query()->create(['status' => 'draft']);
            $product->translations()->create(['locale' => 'vi', 'name' => 'Máy phay', 'slug' => 'may-phay']);
            $form = Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active']);

            return [
                '{product}' => $product->ulid,
                '{form}' => $form->ulid,
                '{lead}' => FormSubmission::query()->create(['form_id' => $form->id, 'data' => ['message' => 'x'], 'name' => 'Khách', 'status' => 'new'])->ulid,
                '{block}' => ContentBlock::query()->create(['key' => 'khoi', 'name' => 'Khối', 'region' => 'inline', 'status' => 'draft'])->ulid,
            ];
        }),
    ];

    foreach ($screens as [$path, $group, $marked]) {
        app('livewire')->flushState();
        $menu = scpMenu((string) $this->actingAs(sidebarOwner())->get('http://demo.platform.test'.strtr($path, $keys))->assertOk()->getContent());

        expect($menu['marked'])->toBe($marked, $path)
            ->and($menu['group'])->toBe($group, $path)
            ->and($menu['unfolded'])->toHaveCount($group === '' ? 0 : 1, $path);
    }
})->with('screens of the website admin');

it('keeps the place of one page out of the next one', function (): void {
    $post = scpEntry('posts');
    $menu = fn (string $path): array => scpMenu((string) $this->actingAs(sidebarOwner())->get('http://demo.platform.test'.$path)->assertOk()->getContent());

    expect($menu('/admin/content/'.$post.'/edit')['group'])->toBe('posts')
        ->and($menu('/admin/media'))->toMatchArray(['group' => '', 'marked' => ['/admin/media' => 'page']])
        // a refused or missing page says no place of its own, and takes none from the page before
        ->and($menu('/admin/content/'.$post.'/edit')['marked'])->toBe(['/admin/content?section=posts' => 'true']);
    $missing = (string) $this->actingAs(sidebarOwner())->get('http://demo.platform.test/admin/content/01ARZ3NDEKTSV4RRFFQ69G5FAV/edit')->assertNotFound()->getContent();
    expect(scpMenu($missing)['marked'])->toBe([]);

    // one place per request: the container drops it between two requests
    $place = app(MenuPlace::class);
    app()->forgetScopedInstances();
    expect(app(MenuPlace::class))->not->toBe($place);
});

it('names a category\'s band editor by its title above the page, now that its menu entry is marked', function (): void {
    $category = scpSection('dich-vu', 5);
    $menu = scpMenu((string) $this->actingAs(sidebarOwner())->withSession(['locale' => 'vi'])->get('http://demo.platform.test/admin/taxonomies/'.$category->ulid.'/bands/after_list')->assertOk()->getContent());

    expect($menu['marked'])->toBe(['/admin/taxonomies?section=dich-vu' => 'true'])
        ->and($menu['trail'])->toHaveCount(1)
        ->and($menu['trail'][0])->toContain('Dich Vu')
        ->and($menu['trail'][0])->not->toBe(__('admin.categories'));
});

it('reads nothing more for a screen that says its place', function (): void {
    $owner = sidebarOwner();
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        (new AdminNav)->items($owner); // warms what a signed-in member has
        $unsaid = countQueries(fn (): array => (new AdminNav)->items($owner));
        expect(countQueries(fn () => app(MenuPlace::class)->put('posts', MenuPlace::LISTING)))->toBe(0)
            ->and(countQueries(fn (): array => (new AdminNav)->items($owner)))->toBe($unsaid);
    });
});

it('tells the menu when a new post or product becomes a saved one, and when an open form follows its post into another section', function (): void {
    $service = scpSection('dich-vu', 5);
    $this->actingAs(sidebarOwner());

    app(Tenancy::class)->enter(1, function () use ($service): void {
        $new = Livewire::test(Editor::class, ['section' => 'posts'])->assertNotDispatched(MenuPlace::MOVED)
            ->set('title', 'Tin mới')->call('save')->assertHasNoErrors()
            ->assertDispatched(MenuPlace::MOVED, section: 'posts', child: 'list');
        // saved again where it is: nothing to move
        $new->set('title', 'Tin mới hơn')->call('save')->assertHasNoErrors()->assertNotDispatched(MenuPlace::MOVED);
        // moved into another section from elsewhere: the form that reads the newer version in goes to that list
        $ulid = (string) $new->get('ulid');
        Livewire::test(Editor::class, ['ulid' => $ulid])->call('moveToSection', 'dich-vu', $service->ulid)->assertHasNoErrors();
        $new->set('title', 'Tin mới nhất')->call('save')->call('takeNewer')
            ->assertSet('sectionKey', 'dich-vu')
            ->assertDispatched(MenuPlace::MOVED, section: 'dich-vu', child: 'list');

        // a page goes to the pages list, also one added from a section that is no longer there
        foreach ([[], ['section' => 'khong-co']] as $from) {
            Livewire::test(Editor::class, $from)->set('title', 'Trang mới')->call('save')->assertHasNoErrors()
                ->assertDispatched(MenuPlace::MOVED, section: 'pages', child: 'list');
        }

        Livewire::test(ProductEditor::class)->set('name', 'Máy mới')->call('save')->assertHasNoErrors()
            ->assertDispatched(MenuPlace::MOVED, section: 'catalog', child: 'list');
    });
});

it('leads back to the quotas from the usage log in the settings column', function (): void {
    $html = (string) $this->actingAs(sidebarOwner())->get('http://demo.platform.test/admin/settings/plan-usage/log')->assertOk()->getContent();
    $marked = iterator_to_array(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('nav[data-set-nav] a[aria-current]'));

    expect($marked)->toHaveCount(1)
        ->and($marked[0]->getAttribute('href'))->toBe(route('admin.settings.plan-usage'))
        ->and($marked[0]->getAttribute('aria-current'))->toBe('true')
        ->and($marked[0]->hasAttribute('wire:navigate'))->toBeTrue();
});

it('marks a console entry as the page on its own screen, and as the place of the screens below it', function (): void {
    app(TeamContext::class)->forget();
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $row = fn (string $table): string => trim((string) DB::connection('pgsql_admin')->table($table)->orderBy('id')->value('ulid'));

    foreach ([
        ['/', '/', 'page'],
        ['/sites', '/sites', 'page'],
        ['/sites/new', '/sites', 'true'],
        ['/sites/'.$row('sites'), '/sites', 'true'],
        ['/tenants', '/tenants', 'page'],
        ['/tenants/'.$row('tenants'), '/tenants', 'true'],
        ['/plans', '/plans', 'page'],
        ['/plans/new', '/plans', 'true'],
        ['/settings/general', '/settings/general', 'page'],
        ['/settings/security', '/settings/general', 'true'],
        ['/account', null, null],
    ] as [$path, $entry, $current]) {
        app('livewire')->flushState();
        $html = (string) $this->actingAs($operator->fresh())->get('http://'.config('tenancy.platform_host').$path)->assertOk()->getContent();
        $marked = [];
        foreach (scpMenu($html, 'platform-sidebar')['marked'] as $href => $value) {
            $marked[$href === '' ? '/' : $href] = $value;
        }
        expect($marked)->toBe($entry === null ? [] : [$entry => $current], $path);
    }
});
