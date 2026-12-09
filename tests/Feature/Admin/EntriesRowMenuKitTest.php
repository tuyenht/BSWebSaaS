<?php

use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The posts and pages list sends each row's ⋮ and status menu as a short list of parts and words
 * (App\Modules\Admin\Support\ListMenuKit), the parts' markup once per list. What a row may do is
 * still decided on the server, row by row: built as the browser builds it (listMenusOpen), a row's
 * menus hold an action exactly when the server's own flags for that row allow it, and an action no
 * row may take is not sent at all, not even as a part of the list's kit.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** A member of site 1 with a role of $level holding $permissions. */
function rkMember(string $role, array $permissions, int $level = 40): User
{
    $user = User::factory()->create(['name' => Str::title($role).' '.Str::random(4)]);
    app(Tenancy::class)->enter(1, function () use ($user, $role, $level, $permissions): void {
        $granted = Role::findOrCreate($role, PermissionRegistry::GUARD);
        $granted->forceFill(['level' => $level, 'is_system' => true])->save();
        $granted->syncPermissions($permissions);
        $user->assignRole($granted);
    });
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** An entry of site 1 (enter the site first). */
function rkEntry(User $author, string $type, string $title, string $status = 'draft', ?Entry $parent = null, int $position = 0, ?int $category = null, bool $trashed = false): Entry
{
    $entry = Entry::query()->create([
        'type' => $type, 'status' => $status, 'author_id' => $author->id, 'parent_id' => $parent?->id, 'position' => $position, 'meta' => [],
        'published_at' => match ($status) {
            'published' => now()->subDay(),
            'scheduled' => now()->addDay(),
            default => null,
        },
    ]);
    $entry->translations()->create([
        'locale' => 'vi', 'title' => $title, 'slug' => $title === 'Trang chủ' ? 'home' : Str::slug($title),
        'status' => $status === 'published' ? 'published' : 'draft', 'body' => ['blocks' => []],
    ]);
    if ($category !== null) {
        $entry->assignCategories([$category]);
    }
    if ($trashed) {
        $entry->delete();
    }

    return $entry;
}

/** The markup of one row (from its data-rk to the next row's). */
function rkRow(string $html, string $ulid): string
{
    $start = strpos($html, 'data-rk="'.$ulid.'"');
    expect($start)->not->toBeFalse();
    $next = strpos($html, 'data-rk="', (int) $start + 10);

    return substr($html, (int) $start, $next === false ? null : $next - (int) $start);
}

/** Only what the row's menus hold, built (its ⋮ and its status menu, not its own buttons). */
function rkMenus(string $row): string
{
    preg_match_all("/<template x-if=\"[^\"]*bsListMenu[^\"]*\" wire:key=\"[^\"]*\" data-lm='[^']*'>(.*?)<\\/template>/s", $row, $menus);

    return implode("\n", $menus[1]);
}

/** Four members, a page tree with the Home page, posts in two categories, and a Trash of each. @return array<string, User> */
function rkSite(): array
{
    $members = [
        'owner' => rkMember('owner', PermissionRegistry::TENANT_PERMISSIONS, 90),
        'editor' => rkMember('editor', ['entries.view', 'entries.edit.any']),
        'own' => rkMember('own-publisher', ['entries.view', 'entries.create', 'entries.edit.own', 'entries.delete.own', 'entries.publish']),
        'viewer' => rkMember('viewer', ['entries.view']),
        'limited' => rkMember('limited', PermissionRegistry::tenantRoleTemplates('corporate')['editor']['permissions'], 50),
    ];
    app(Tenancy::class)->enter(1, function () use ($members): void {
        $create = app(CreateTaxonomy::class);
        $root = $create->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin tức']));
        $events = $create->handle('post_cat', $root, new TaxonomyData(names: ['vi' => 'Sự kiện']));
        $jobs = $create->handle('post_cat', $root, new TaxonomyData(names: ['vi' => 'Tuyển dụng']));
        ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        MemberCategoryScope::query()->create(['user_id' => $members['limited']->id, 'taxonomy_id' => $events->id]);
        app(CategoryScopes::class)->forget();

        $o = $members['owner'];
        rkEntry($o, 'page', 'Trang chủ', 'published');
        $about = rkEntry($o, 'page', 'Giới thiệu', 'published', position: 1);
        rkEntry($members['own'], 'page', 'Đội ngũ', 'draft', $about, 0);
        rkEntry($o, 'page', 'Lịch sử', 'scheduled', $about, 1);
        rkEntry($members['own'], 'page', 'Liên hệ', 'draft', position: 2);
        rkEntry($o, 'page', 'Trang cũ', 'draft', position: 3, trashed: true);
        rkEntry($members['own'], 'page', 'Trang cũ của tôi', 'draft', position: 4, trashed: true);

        rkEntry($o, 'post', 'Tin đã đăng', 'published', category: $events->id);
        rkEntry($members['own'], 'post', 'Bản nháp của tôi', 'draft', category: $jobs->id);
        rkEntry($o, 'post', 'Bài hẹn giờ', 'scheduled', category: $events->id);
        rkEntry($o, 'post', 'Bài ngoài phạm vi', 'draft', category: $jobs->id);
        rkEntry($o, 'post', 'Bài đã xoá', 'published', category: $events->id, trashed: true);
        rkEntry($members['own'], 'post', 'Bài đã xoá của tôi', 'draft', category: $jobs->id, trashed: true);
    });

    return $members;
}

it('builds in each row exactly the actions the server allows that row, for every member, list and tab', function (): void {
    $members = rkSite();
    $seen = ['dup' => 0, 'trash' => 0, 'move' => 0, 'preview' => 0, 'status' => 0, 'destroy' => 0, 'restore' => 0, 'edit' => 0];

    foreach ($members as $who => $user) {
        foreach (['page' => [], 'post' => ['section' => 'posts']] as $type => $params) {
            foreach (['all', 'trash'] as $tab) {
                app(TeamContext::class)->forget();
                app(Tenancy::class)->enter(1, function () use ($user, $params, $tab, $who, $type, &$seen): void {
                    $list = Livewire::actingAs($user)->test(Index::class, $params)->call('resetFilterGroup', 'creator');
                    if ($tab === 'trash') {
                        $list->call('setTab', 'trash');
                    }
                    $html = listMenusOpen($list->html());
                    $rowCan = $list->viewData('rowCan');
                    $editable = $list->viewData('rowEditable');
                    $tree = (bool) $list->viewData('treeMode');
                    $rows = $list->viewData('rows')->items();
                    if ($tab === 'all') {
                        expect($rows)->not->toBeEmpty("{$who} {$type} {$tab}");
                    }

                    foreach ($rows as $item) {
                        /** @var Entry $entry */
                        $entry = $item['entry'];
                        $u = $entry->ulid;
                        $may = $rowCan[$u];
                        $row = rkRow($html, $u);
                        $menus = rkMenus($row);
                        $at = "{$who} {$type} {$tab} «".$entry->translations->first()?->title.'»';
                        $trashed = $entry->trashed();
                        $inside = ! $trashed && $may['out'] === null;

                        $want = [
                            'dup' => [$inside && $may['duplicate'], str_contains($menus, "wire:click=\"duplicate('{$u}')\"")],
                            'trash' => [$inside && $may['delete'] && ! $may['home'] && $may['trashWhy'] === null, str_contains($menus, "wire:click=\"trash('{$u}')\"")],
                            'move' => [$inside && $may['move'] && $tree, str_contains($menus, "wire:click=\"movePageStep('{$u}', ")],
                            // «Xem trước» of a row visitors cannot see yet opens the admin's preview; a live one opens on the website
                            'preview' => [$inside && $entry->status !== 'published' && $may['preview'] !== null, str_contains($menus, e(route('admin.entries.preview', ['ulid' => $u])))],
                            'destroy' => [$trashed && $may['delete'], str_contains($menus, "\$wire.forceDelete('{$u}')")],
                            'restore' => [$trashed && $may['delete'], str_contains($row, "wire:click=\"restore('{$u}')\"")],
                            // the title link and «Sửa», on a row this member may edit
                            'edit' => [! $trashed && ($editable[$u] ?? false), str_contains($row, 'href="'.route('admin.entries.edit', ['ulid' => $u]).'"')],
                        ];
                        foreach ($want as $action => [$allowed, $shown]) {
                            expect($shown)->toBe($allowed, "{$action} on {$at}");
                            $seen[$action] += $allowed ? 1 : 0;
                        }

                        // the status menu: a move for who may publish the row, none for who may neither publish nor send it
                        $status = str_contains($menus, "changeStatus('{$u}', '");
                        if ($trashed || (! $may['publish'] && ! $may['send'])) {
                            expect($status)->toBeFalse("status on {$at}");
                        } elseif ($may['publish'] && ! $may['home']) {
                            expect($status)->toBeTrue("status on {$at}");
                            $seen['status']++;
                        }
                    }
                });
            }
        }
    }

    // every action was met at least once, so none of the checks above held only for want of a case
    expect(array_filter($seen, fn (int $n): bool => $n === 0))->toBe([]);
});

it('sends no part of an action no row on the page may take, not even in the list\'s kit', function (): void {
    $members = rkSite();

    app(Tenancy::class)->enter(1, function () use ($members): void {
        // raw, as sent: the kit holds only the parts some row uses
        $viewer = Livewire::actingAs($members['viewer'])->test(Index::class)->html();
        expect($viewer)->toContain('data-lm-kit="entries"')
            ->not->toContain('wire:click="duplicate(')->not->toContain('wire:click="trash(')->not->toContain('wire:click="movePageStep(')
            ->not->toContain('$wire.changeStatus(')->not->toContain('data-path-edit');

        $trash = Livewire::actingAs($members['viewer'])->test(Index::class)->call('setTab', 'trash')->html();
        expect($trash)->not->toContain('$wire.forceDelete(')->not->toContain('wire:click="restore(');

        $owner = Livewire::actingAs($members['owner'])->test(Index::class)->html();
        expect($owner)->toContain('wire:click="duplicate(')->toContain('wire:click="movePageStep(');
    });
});

it('names a row in its menus by ulid and text only, never by its database id', function (): void {
    $members = rkSite();

    app(Tenancy::class)->enter(1, function () use ($members): void {
        $list = Livewire::actingAs($members['owner'])->test(Index::class);
        $ids = collect($list->viewData('rows')->items())->map(fn (array $item): string => (string) $item['entry']->id)->all();
        preg_match_all("/data-lm='([^']*)'/", $list->html(), $found);

        expect($found[1])->not->toBeEmpty();
        foreach ($found[1] as $data) {
            [$name, $panel, $parts, $words] = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
            expect($name)->toBe('entries')
                ->and($panel)->toMatch('/^[0-9a-f]{10}$/')
                ->and($parts)->each->toMatch('/^[0-9a-f]{10}$/')
                ->and(array_intersect(array_map('strval', $words), $ids))->toBe([]);
        }
    });
});
