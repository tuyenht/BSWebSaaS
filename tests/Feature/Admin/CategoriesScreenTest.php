<?php

use App\Modules\Admin\Livewire\Categories\BandEditor;
use App\Modules\Admin\Livewire\Categories\Index as CategoriesIndex;
use App\Modules\Admin\Support\Categories\CategoryBands;
use App\Modules\Admin\Support\Categories\CategoryDeletePreview;
use App\Modules\Admin\Support\Categories\CategoryMoveTargets;
use App\Modules\Admin\Support\Categories\CategoryScreen;
use App\Modules\Admin\Support\Categories\CategorySections;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\Menus\SaveMenu;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Enums\CategoryChildrenOnDelete;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\InvitationCategoryScope;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Navigation\MenuLoss;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Tenancy\Context\SiteLocale as SiteLocaleContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Models\Workflow;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The Chuyên mục screen's endpoints: every one checks the person may manage categories, validates
 * its arguments, names categories and pictures by key only (another site's are never found), stays
 * inside the section it was opened for, and answers {ok: true, …} or {ok: false, reason, message}.
 * Loading the screen costs the same number of queries for 10 categories as for 200.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test), Vietnamese default
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    $this->editor = cxUser(['taxonomies.manage', 'entries.view']);
    $this->root = cxIn(1, function (): Taxonomy {
        $root = cxCreate('Tin tức');
        ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

        return $root;
    });
});

function cxIn(int $site, Closure $callback): mixed
{
    return app(Tenancy::class)->enter($site, $callback);
}

/** A member of site 1 holding exactly $permissions. Call outside any site context. */
function cxUser(array $permissions): User
{
    $user = User::factory()->create();
    cxIn(1, fn () => grantRole($user, 'cs-'.md5(implode(',', $permissions)), $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

function cxCreate(string $name, ?Taxonomy $parent = null, string $vocabulary = 'post_cat', array $extra = []): Taxonomy
{
    return app(CreateTaxonomy::class)->handle($vocabulary, $parent, new TaxonomyData(...['names' => ['vi' => $name], ...$extra]));
}

/** Calls one endpoint of the screen as $user in site 1 and returns what it answered. */
function cxCall(User $user, string $method, mixed ...$arguments): array
{
    $out = null;
    cxIn(1, function () use ($user, $method, $arguments, &$out): void {
        Livewire::actingAs($user->fresh())->test(CategoriesIndex::class)
            ->call($method, ...$arguments)
            ->assertReturned(function (mixed $returned) use (&$out): bool {
                $out = $returned;

                return true;
            });
    });

    return is_array($out) ? $out : [];
}

function cxPicture(string $key): Media
{
    return Media::query()->create([
        'collection' => 'library', 'slug' => 'anh-'.md5($key), 'hash' => hash('sha256', $key), 'storage_key' => $key,
        'disk' => 'r2', 'original_filename' => 'anh.jpg', 'mime' => 'image/jpeg', 'size' => 1024,
    ]);
}

/** @param array<string, mixed> $answer */
function cxRows(array $answer): array
{
    $rows = [];
    foreach ($answer['rows'] ?? [] as $row) {
        $rows[$row['node']['name']] = $row['node'] + ['level' => $row['level']];
    }

    return $rows;
}

it('loads the section\'s tree by key: names, the "Thuộc" path, the item count and which rows are locked', function (): void {
    [$company, $events] = cxIn(1, function (): array {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLocaleContext::class)->forget();
        $company = cxCreate('Tin công ty', $this->root, extra: ['names' => ['vi' => 'Tin công ty', 'en' => 'Company news']]);

        return [$company, cxCreate('Sự kiện', $company)];
    });

    $answer = cxCall($this->editor, 'load', 'tin-tuc');
    $rows = cxRows($answer);

    expect($answer['ok'])->toBeTrue()
        ->and($answer['section'])->toBe(['key' => 'tin-tuc', 'label' => 'Tin tức', 'vocabulary' => 'post_cat'])
        ->and(array_keys($rows))->toBe(['Tin tức', 'Tin công ty', 'Sự kiện'])
        ->and($rows['Tin tức']['locked'])->toBeTrue()
        ->and($rows['Tin tức']['parent'])->toBeNull()
        ->and($rows['Tin công ty']['key'])->toBe($company->ulid)
        ->and($rows['Tin công ty']['names'])->toBe(['en' => 'Company news', 'vi' => 'Tin công ty'])
        ->and($rows['Tin công ty']['of'])->toBe('Tin tức')
        ->and($rows['Sự kiện'])->toMatchArray(['key' => $events->ulid, 'parent' => $company->ulid, 'of' => 'Tin công ty', 'trail' => ['Tin tức', 'Tin công ty'], 'items' => 0, 'locked' => false, 'editable' => true, 'movable' => true, 'level' => 3]);

    // No database id leaves the server: every reference is a ulid.
    $json = json_encode($answer, JSON_THROW_ON_ERROR);
    foreach ([$this->root->id, $company->id, $events->id] as $id) {
        expect($json)->not->toMatch('/"(id|parent_id|taxonomy_id|cover_media_id)":/')
            ->and($json)->not->toContain('"parent":'.$id);
    }
});

it('maps the screen\'s sections onto category trees without any new column', function (): void {
    cxIn(1, function (): void {
        $legacy = cxCreate('Sản phẩm');
        ContentSection::query()->create(['key' => 'products', 'label' => 'Sản phẩm', 'entry_type' => 'post', 'taxonomy_id' => $legacy->id, 'sort_order' => 2]);
    });

    cxIn(1, function (): void {
        $sections = app(CategorySections::class);
        expect($sections->find('tin-tuc'))->toMatchArray(['vocabulary' => 'post_cat', 'root' => $this->root->id, 'prefix' => 'entries'])
            ->and($sections->find('products'))->toBeNull()      // the old products section: products have their own tree
            ->and($sections->find('catalog'))->toBeNull()       // the site has no catalog
            ->and($sections->find('khong-co'))->toBeNull();
    });

    cxIn(1, fn () => SiteModule::create(['module_key' => 'catalog', 'enabled' => true]));
    app()->forgetScopedInstances(); // a new request: the site's modules are read again
    cxIn(1, fn () => expect(app(CategorySections::class)->find('catalog'))->toMatchArray(['vocabulary' => 'product_cat', 'root' => null, 'prefix' => 'catalog']));

    expect(cxCall($this->editor, 'load', 'khong-co'))->toMatchArray(['ok' => false, 'reason' => 'section_invalid'])
        ->and(cxCall($this->editor, 'load', 42))->toMatchArray(['ok' => false, 'reason' => 'section_invalid']);
});

it('creates a category under the section\'s root and saves the whole drawer, Vietnamese edges intact', function (): void {
    cxIn(1, fn () => cxPicture('s/library/anh-dao-tao.jpg'));

    $created = cxCall($this->editor, 'save', 'tin-tuc', null, null, [
        'names' => ['vi' => 'Đào tạo nghề ữ'],
        'descriptions' => ['vi' => 'Ấn phẩm và khoá học ở'],
        'seoTitles' => ['vi' => "Đào tạo\nnghề ạ"],         // the screen's one-line rule folds the break
        'seoDescriptions' => ['vi' => 'Ưu đãi ở'],
        'cover' => 's/library/anh-dao-tao.jpg',
    ]);
    expect($created['ok'])->toBeTrue()->and($created['version'])->toBeString();

    $node = cxRows(cxCall($this->editor, 'load', 'tin-tuc'))['Đào tạo nghề ữ'];
    expect($node)->toMatchArray([
        'key' => $created['key'], 'parent' => $this->root->ulid,
        'descriptions' => ['vi' => 'Ấn phẩm và khoá học ở'], 'seoTitles' => ['vi' => 'Đào tạo nghề ạ'], 'seoDescriptions' => ['vi' => 'Ưu đãi ở'],
    ])->and($node['cover']['key'])->toBe('s/library/anh-dao-tao.jpg');

    $updated = cxCall($this->editor, 'save', 'tin-tuc', $created['key'], null, ['names' => ['vi' => 'Đào tạo ữ'], 'cover' => '']);
    $node = cxRows(cxCall($this->editor, 'load', 'tin-tuc'))['Đào tạo ữ'];
    expect($updated['ok'])->toBeTrue()->and($node['cover'])->toBeNull();
});

it('refuses arguments of the wrong shape as input_invalid', function (): void {
    $key = $this->root->ulid;

    foreach ([
        ['save', 'tin-tuc', null, null, ['names' => ['vi' => 'Tên'], 'extra' => 1]],
        ['save', 'tin-tuc', null, null, ['names' => ['vi' => 7]]],
        ['save', 'tin-tuc', null, null, 'not an array'],
        ['save', 'tin-tuc', 'not-a-key', null, ['names' => ['vi' => 'Tên']]],
        ['move', 'tin-tuc', $key, null, -1],
        ['move', 'tin-tuc', $key, null, '0'],
        ['move', 'tin-tuc', 15, null, 0],
        ['undoMove', 'tin-tuc', ['key' => $key]],
        ['deletePreview', 'tin-tuc', $key, 'everything'],
        ['search', 'tin-tuc', ['tin']],
    ] as $call) {
        $method = array_shift($call);
        expect(cxCall($this->editor, $method, ...$call))->toMatchArray(['ok' => false, 'reason' => 'input_invalid']);
    }
});

it('never finds another site\'s category or picture, nor a category of another section', function (): void {
    $foreign = cxIn(2, function (): Taxonomy {
        cxPicture('s/library/anh-site-b.jpg');

        return cxCreate('Tin của B');
    });
    [$mine, $elsewhere] = cxIn(1, function (): array {
        $other = cxCreate('Dự án');
        ContentSection::query()->create(['key' => 'du-an', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $other->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);

        return [cxCreate('Tin công ty', $this->root), cxCreate('Công trình', $other)];
    });

    expect(cxCall($this->editor, 'save', 'tin-tuc', $foreign->ulid, null, ['names' => ['vi' => 'Chiếm']]))->toMatchArray(['ok' => false, 'reason' => 'taxonomy_invalid'])
        ->and(cxCall($this->editor, 'save', 'tin-tuc', null, $foreign->ulid, ['names' => ['vi' => 'Con']]))->toMatchArray(['ok' => false, 'reason' => 'parent_invalid'])
        ->and(cxCall($this->editor, 'move', 'tin-tuc', $mine->ulid, $foreign->ulid, 0))->toMatchArray(['ok' => false, 'reason' => 'parent_invalid'])
        ->and(cxCall($this->editor, 'merge', 'tin-tuc', $mine->ulid, $foreign->ulid))->toMatchArray(['ok' => false, 'reason' => 'target_invalid'])
        ->and(cxCall($this->editor, 'deletePreview', 'tin-tuc', $foreign->ulid))->toMatchArray(['ok' => false, 'reason' => 'taxonomy_invalid'])
        ->and(cxCall($this->editor, 'delete', 'tin-tuc', $elsewhere->ulid))->toMatchArray(['ok' => false, 'reason' => 'taxonomy_invalid'])
        ->and(cxCall($this->editor, 'save', 'tin-tuc', $mine->ulid, null, ['cover' => 's/library/anh-site-b.jpg']))->toMatchArray(['ok' => false, 'reason' => 'cover_invalid']);

    cxIn(2, fn () => expect(Taxonomy::query()->whereKey($foreign->id)->exists())->toBeTrue());
});

it('moves a category and undoes the move while the tree is unchanged, refusing a stale undo', function (): void {
    [$a, $b, $moved] = cxIn(1, function (): array {
        $a = cxCreate('Ẩm thực', $this->root);
        $b = cxCreate('Bóng đá', $this->root);
        cxCreate('Đầu', $a);

        return [$a, $b, cxCreate('Giữa ở', $a)];
    });

    $move = cxCall($this->editor, 'move', 'tin-tuc', $moved->ulid, $b->ulid, 0);
    expect($move['ok'])->toBeTrue()
        ->and($move['undo'])->toBe(['key' => $moved->ulid, 'parent' => $a->ulid, 'position' => 1, 'version' => $move['version']]);
    cxIn(1, fn () => expect($moved->fresh()?->parent_id)->toBe($b->id));

    expect(cxCall($this->editor, 'undoMove', 'tin-tuc', $move['undo'])['ok'])->toBeTrue();
    cxIn(1, fn () => expect($moved->fresh()?->parent_id)->toBe($a->id));

    $again = cxCall($this->editor, 'move', 'tin-tuc', $moved->ulid, $b->ulid, 0);
    cxCall($this->editor, 'save', 'tin-tuc', null, $b->ulid, ['names' => ['vi' => 'Thêm sau']]);
    expect(cxCall($this->editor, 'undoMove', 'tin-tuc', $again['undo']))->toMatchArray(['ok' => false, 'reason' => 'move_stale']);
    cxIn(1, fn () => expect($moved->fresh()?->parent_id)->toBe($b->id));
});

it('lists move targets with a reason for each one refused: depth, own branch and the section root', function (): void {
    [$deep, $moving] = cxIn(1, function (): array {
        $level2 = cxCreate('Cấp hai', $this->root);
        $deep = cxCreate('Cấp ba', $level2);
        $moving = cxCreate('Có con', $this->root);
        cxCreate('Con của nó', $moving);

        return [$deep, $moving];
    });

    $answer = cxCall($this->editor, 'moveTargets', 'tin-tuc', $moving->ulid);
    $options = [];
    foreach ($answer['groups'] as $group) {
        foreach ($group['options'] as $option) {
            $options[$option['name']] = $option;
        }
    }

    expect($answer['ok'])->toBeTrue()
        ->and($options)->not->toHaveKey('Có con')->and($options)->not->toHaveKey('Con của nó')   // its own branch is never offered
        ->and($options['Cấp ba'])->toMatchArray(['key' => $deep->ulid, 'ok' => false, 'reason' => 'depth_exceeded'])
        ->and($options['Cấp hai'])->toMatchArray(['ok' => false, 'reason' => 'depth_exceeded'])
        ->and($options['Tin tức'])->toMatchArray(['ok' => false, 'current' => true, 'reason' => null])   // where it already is
        ->and($options['Cấp ba']['message'])->toContain((string) 3);

    expect(cxCall($this->editor, 'moveTargets', 'tin-tuc', $this->root->ulid))->toMatchArray(['ok' => false, 'reason' => 'section_bound'])
        ->and(cxCall($this->editor, 'move', 'tin-tuc', $this->root->ulid, $deep->ulid, 0))->toMatchArray(['ok' => false, 'reason' => 'section_bound'])
        ->and(cxCall($this->editor, 'move', 'tin-tuc', $moving->ulid, $deep->ulid, 0))->toMatchArray(['ok' => false, 'reason' => 'depth_exceeded'])
        ->and(cxCall($this->editor, 'move', 'tin-tuc', $moving->ulid, null, 0))->toMatchArray(['ok' => false, 'reason' => 'parent_invalid']);
});

it('previews a delete with its counts, then deletes and merges', function (): void {
    [$source, $target] = cxIn(1, function (): array {
        $source = cxCreate('Tin cũ', $this->root);
        cxCreate('Con một', $source);
        $target = cxCreate('Tin mới', $this->root);
        foreach (range(1, 2) as $n) {
            $post = Entry::query()->create(['type' => 'post', 'status' => 'draft']);
            $post->translations()->create(['locale' => 'vi', 'title' => "Bài {$n}", 'slug' => "bai-{$n}", 'status' => 'draft', 'body' => ['blocks' => []]]);
            $post->assignCategories([$source->id]);
        }

        return [$source, $target];
    });

    $preview = cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid);
    expect($preview)->toMatchArray(['ok' => true, 'children' => 1, 'items' => 2, 'locked' => false, 'allowed' => true]);

    $refused = cxCall($this->editor, 'delete', 'tin-tuc', $source->ulid);   // neither what happens to the sub-categories nor to the posts was chosen
    expect($refused['ok'])->toBeFalse()->and($refused['reason'])->toBeIn(['has_children', 'has_items']);

    $merged = cxCall($this->editor, 'merge', 'tin-tuc', $source->ulid, $target->ulid);
    expect($merged)->toMatchArray(['ok' => true, 'categories' => 1, 'items' => 2]);
    cxIn(1, fn () => expect(Taxonomy::query()->whereKey($source->id)->exists())->toBeFalse()
        ->and($target->fresh()?->items_count)->toBe(2));

    expect(cxCall($this->editor, 'deletePreview', 'tin-tuc', $this->root->ulid))->toMatchArray(['ok' => true, 'locked' => true]);
});

it('asks before posts that are all in the Trash change section, as the action itself does', function (): void {
    [$moved, $merged, $deleted, $projects, $site] = cxIn(1, function (): array {
        $projects = cxCreate('Dự án');
        ContentSection::query()->create(['key' => 'du-an', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $projects->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
        $made = [];
        foreach (['Sự kiện', 'Khai trương', 'Thông cáo'] as $name) {
            $category = cxCreate($name, $this->root);
            $post = Entry::query()->create(['type' => 'post', 'status' => 'draft']);
            $post->translations()->create(['locale' => 'vi', 'title' => $name, 'slug' => 'bai-'.md5($name), 'status' => 'draft', 'body' => ['blocks' => []]]);
            $post->assignCategories([$category->id]);
            $post->delete();
            $made[] = $category;
        }

        return [...$made, $projects, cxCreate('Công trình', $projects)];
    });
    $places = function (Taxonomy $moving): array {
        $answer = cxCall($this->editor, 'moveTargets', 'tin-tuc', $moving->ulid);

        return ['items' => $answer['items'], 'governed' => $answer['governed'], 'options' => collect($answer['groups'])->flatMap(fn (array $group): array => $group['options'])->keyBy('name')->all()];
    };
    $preview = fn (Taxonomy $category, ?Taxonomy $into, bool $merge = false): array => cxCall($this->editor, 'deletePreview', 'tin-tuc', $category->ulid, 'lift', $into?->ulid, $merge, 'reassign');

    // an approval workflow keeps them in their section: no other place is offered, nothing is announced as leaving
    cxIn(1, fn () => Workflow::query()->create(['key' => 'review', 'name' => 'Duyệt bài', 'applies_to_type' => 'tin-tuc', 'is_active' => true]));
    $governed = $places($moved);
    expect($governed)->toMatchArray(['items' => 0, 'governed' => true])
        ->and($governed['options']['Công trình'])->toMatchArray(['ok' => false, 'reason' => 'workflow_governed'])
        ->and($governed['options']['Thông cáo'])->toMatchArray(['ok' => true, 'confirm' => false])
        ->and(cxCall($this->editor, 'move', 'tin-tuc', $moved->ulid, $projects->ulid, 0, true)['reason'])->toBe('workflow_governed')
        ->and($preview($deleted, null))->toMatchArray(['items' => 0, 'held' => true, 'governed' => true, 'sectionChange' => false]);
    cxIn(1, fn () => Workflow::query()->where('key', 'review')->update(['is_active' => false]));

    // without one the person confirms, and the confirmed action goes through
    expect($places($moved)['options']['Công trình'])->toMatchArray(['ok' => true, 'confirm' => true])
        ->and(cxCall($this->editor, 'move', 'tin-tuc', $moved->ulid, $projects->ulid, 0, false)['reason'])->toBe('section_changed')
        ->and(cxCall($this->editor, 'move', 'tin-tuc', $moved->ulid, $projects->ulid, 0, true)['ok'])->toBeTrue()
        ->and($preview($merged, $site, true))->toMatchArray(['sectionChange' => true, 'leavingItems' => 0])
        ->and(cxCall($this->editor, 'merge', 'tin-tuc', $merged->ulid, $site->ulid, false)['reason'])->toBe('section_changed')
        ->and(cxCall($this->editor, 'merge', 'tin-tuc', $merged->ulid, $site->ulid, true)['ok'])->toBeTrue()
        ->and($preview($deleted, $site))->toMatchArray(['sectionChange' => true, 'leavingItems' => 0])
        ->and(cxCall($this->editor, 'delete', 'tin-tuc', $deleted->ulid, null, 'reassign', $site->ulid, true)['ok'])->toBeTrue();
});

it('says a product category still holds products that are in the Trash', function (): void {
    cxIn(1, fn () => SiteModule::create(['module_key' => 'catalog', 'enabled' => true]));
    app()->forgetScopedInstances(); // a new request: the site's modules are read again
    $keeper = cxUser(['taxonomies.manage', 'catalog.view']);
    [$held, $empty] = cxIn(1, function (): array {
        $held = cxCreate('Máy tiện', vocabulary: 'product_cat');
        $product = Product::query()->create(['status' => 'draft']);
        $product->assignCategories([$held->id]);
        $product->delete();

        return [$held, cxCreate('Máy phay', vocabulary: 'product_cat')];
    });

    expect(cxCall($keeper, 'deletePreview', 'catalog', $held->ulid))->toMatchArray(['ok' => true, 'items' => 0, 'held' => true, 'inTrash' => true, 'governed' => false, 'sectionChange' => false])
        ->and(cxCall($keeper, 'deletePreview', 'catalog', $empty->ulid))->toMatchArray(['ok' => true, 'items' => 0, 'held' => false, 'inTrash' => false]);
});

it('finds categories by name whatever the accents', function (): void {
    $company = cxIn(1, fn () => cxCreate('Tin công ty', $this->root));
    cxIn(1, fn () => cxCreate('Tuyển dụng', $this->root));

    expect(cxCall($this->editor, 'search', 'tin-tuc', 'cong TY'))->toBe(['ok' => true, 'keys' => [$company->ulid]])
        ->and(cxCall($this->editor, 'search', 'tin-tuc', '   '))->toBe(['ok' => true, 'keys' => []]);
});

it('keeps a limited member inside their categories', function (): void {
    $member = cxUser(['taxonomies.manage', 'entries.view']);
    [$mine, $other] = cxIn(1, function () use ($member): array {
        $mine = cxCreate('Của tôi', $this->root);
        $other = cxCreate('Của người khác', $this->root);
        MemberCategoryScope::query()->create(['user_id' => $member->id, 'taxonomy_id' => $mine->id]);
        app(CategoryScopes::class)->forget();

        return [$mine, $other];
    });

    $rows = cxRows(cxCall($member, 'load', 'tin-tuc'));
    expect($rows['Của tôi'])->toMatchArray(['editable' => true, 'movable' => false])
        ->and($rows['Của người khác'])->toMatchArray(['editable' => false, 'movable' => false])
        ->and(cxCall($member, 'save', 'tin-tuc', $other->ulid, null, ['names' => ['vi' => 'Đổi']]))->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits'])
        ->and(cxCall($member, 'move', 'tin-tuc', $mine->ulid, $other->ulid, 0))->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits'])
        ->and(cxCall($member, 'delete', 'tin-tuc', $other->ulid))->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits'])
        ->and(cxCall($member, 'save', 'tin-tuc', $mine->ulid, null, ['names' => ['vi' => 'Của tôi ạ']]))->toMatchArray(['ok' => true]);
});

it('refuses the screen and every endpoint to someone who may not manage categories', function (): void {
    $writer = cxUser(['entries.view', 'entries.create']);

    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->assertSee(__('categories.ui_empty_title'));
    $this->actingAs($writer->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertForbidden();

    cxIn(1, function () use ($writer): void {
        Livewire::actingAs($writer->fresh())->test(CategoriesIndex::class)->assertForbidden();
    });
});

it('loads the screen, previews a delete and lists move targets in the same number of queries for 10 categories as for 200', function (bool $limited): void {
    $build = function (Taxonomy $root, string $label, int $count): void {
        $parents = [$root];
        for ($n = 1; $n <= $count; $n++) {
            $parent = $parents[($n - 1) % count($parents)];
            $category = cxCreate("{$label} {$n} ở", $parent, extra: ['cover' => 's/library/anh.jpg', 'names' => ['vi' => "{$label} {$n} ở", 'en' => "{$label} item {$n}"]]);
            if ($parent === $root && count($parents) < 20) {
                $parents[] = $category;   // levels 2 and 3
            }
        }
    };

    cxIn(1, function () use ($build): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLocaleContext::class)->forget();
        cxPicture('s/library/anh.jpg');
        $small = cxCreate('Nhỏ');
        $large = cxCreate('Lớn');
        ContentSection::query()->create(['key' => 'nho', 'label' => 'Nhỏ', 'entry_type' => 'post', 'taxonomy_id' => $small->id, 'permission_prefix' => 'entries', 'sort_order' => 4]);
        ContentSection::query()->create(['key' => 'lon', 'label' => 'Lớn', 'entry_type' => 'post', 'taxonomy_id' => $large->id, 'permission_prefix' => 'entries', 'sort_order' => 5]);
        $build($small, 'Nhỏ', 10);
        $build($large, 'Lớn', 200);
    });

    $viewer = $limited ? cxUser(['taxonomies.manage', 'entries.view']) : $this->editor;
    if ($limited) {
        cxIn(1, function () use ($viewer): void {
            // Limited to the first category under each root: some rows inside the limits, most outside.
            foreach (['nho', 'lon'] as $key) {
                $root = app(CategorySections::class)->find($key)['root'];
                $first = Taxonomy::query()->where('parent_id', $root)->orderBy('position')->firstOrFail();
                MemberCategoryScope::query()->create(['user_id' => $viewer->id, 'taxonomy_id' => $first->id]);
            }
            app(CategoryScopes::class)->forget();
        });
    }

    $counts = cxIn(1, function () use ($viewer, $limited): array {
        $viewer = $viewer->fresh();
        $screen = app(CategoryScreen::class);
        $sections = app(CategorySections::class);
        $small = $sections->find('nho');
        $large = $sections->find('lon');
        $screen->load($small, $viewer); // warm the per-request memos (sections, permissions)
        $rows = count($screen->load($large, $viewer)['rows']);

        $under = fn (int $parent): Taxonomy => Taxonomy::query()->where('parent_id', $parent)->orderBy('position')->firstOrFail();
        // A limited member previews and moves a category inside the limits, below the one they name.
        $first = fn (array $section): Taxonomy => $limited ? $under($under($section['root'])->id) : $under($section['root']);
        [$smallFirst, $largeFirst] = [$first($small), $first($large)];
        $preview = app(CategoryDeletePreview::class);
        $targets = app(CategoryMoveTargets::class);
        $preview->for($small, $smallFirst, $viewer, CategoryChildrenOnDelete::Lift);
        $targets->for($small, $smallFirst, $viewer);

        return [
            'rows' => $rows,
            'load' => [countQueries(fn () => $screen->load($small, $viewer)), countQueries(fn () => $screen->load($large, $viewer))],
            'preview' => [countQueries(fn () => $preview->for($small, $smallFirst, $viewer, CategoryChildrenOnDelete::Lift)), countQueries(fn () => $preview->for($large, $largeFirst, $viewer, CategoryChildrenOnDelete::Lift))],
            'targets' => [countQueries(fn () => $targets->for($small, $smallFirst, $viewer)), countQueries(fn () => $targets->for($large, $largeFirst, $viewer))],
        ];
    });

    expect($counts['rows'])->toBe(201)
        ->and($counts['load'][1])->toBe($counts['load'][0])->toBeLessThanOrEqual(8)
        ->and($counts['preview'][1])->toBe($counts['preview'][0])
        ->and($counts['targets'][1])->toBe($counts['targets'][0]);
})->with(['a member with every category' => [false], 'a member limited to some categories' => [true]]);

it('takes the tree lock before it reads anything a change depends on', function (): void {
    [$a, $b, $moved] = cxIn(1, function (): array {
        $a = cxCreate('Ẩm thực', $this->root);
        $b = cxCreate('Bóng đá', $this->root);

        return [$a, $b, cxCreate('Giữa', $a)];
    });
    $version = cxCall($this->editor, 'load', 'tin-tuc')['version'];
    $log = [];
    DB::listen(function ($query) use (&$log): void {
        $log[] = $query->sql;
    });

    foreach ([
        ['move', 'tin-tuc', $moved->ulid, $b->ulid, 0],
        ['undoMove', 'tin-tuc', ['key' => $moved->ulid, 'parent' => $a->ulid, 'position' => 0, 'version' => $version]],
        ['save', 'tin-tuc', $moved->ulid, null, ['names' => ['vi' => 'Giữa ạ']]],
        ['save', 'tin-tuc', null, $a->ulid, ['names' => ['vi' => 'Mới']]],
        ['merge', 'tin-tuc', $moved->ulid, $a->ulid],
        ['delete', 'tin-tuc', $b->ulid],
    ] as $call) {
        $method = array_shift($call);
        $log = [];
        cxCall($this->editor, $method, ...$call);
        $lock = array_key_first(array_filter($log, static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock')));
        $read = array_key_first(array_filter($log, static fn (string $sql): bool => str_contains($sql, 'from "taxonomies"')));

        expect($lock)->not->toBeNull("{$method} takes the tree lock")
            ->and($read)->not->toBeNull()
            ->and($lock < $read)->toBeTrue("{$method} reads a category before the tree lock");
    }
});

it('reports the place a move came from as it was under the lock', function (): void {
    [$a, $b, $moved] = cxIn(1, function (): array {
        $a = cxCreate('Ẩm thực', $this->root);
        $b = cxCreate('Bóng đá', $this->root);
        cxCreate('Đầu', $b);

        return [$a, $b, cxCreate('Giữa', $b)];
    });

    $move = cxCall($this->editor, 'move', 'tin-tuc', $moved->ulid, $a->ulid, 0);
    expect($move['undo'])->toMatchArray(['parent' => $b->ulid, 'position' => 1])
        ->and($move['version'])->toBe(cxIn(1, fn () => TaxonomyTree::version('post_cat')));
});

it('keeps a section, and every parent or target, closed to someone who may not see its content', function (): void {
    $version = str_repeat('a', 64);
    [$mine, $project, $orphan] = cxIn(1, function (): array {
        $projects = cxCreate('Dự án');
        // A section whose content needs forms.view, which the editor does not hold.
        ContentSection::query()->create(['key' => 'du-an', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $projects->id, 'permission_prefix' => 'forms', 'sort_order' => 3]);

        return [cxCreate('Tin công ty', $this->root), cxCreate('Công trình', $projects), cxCreate('Không thuộc mục nào')];
    });

    foreach ([
        ['load', 'du-an'],
        ['save', 'du-an', null, null, ['names' => ['vi' => 'Mới']]],
        ['save', 'du-an', $project->ulid, null, ['names' => ['vi' => 'Đổi']]],
        ['move', 'du-an', $project->ulid, $project->ulid, 0],
        ['undoMove', 'du-an', ['key' => $project->ulid, 'parent' => null, 'position' => 0, 'version' => $version]],
        ['moveTargets', 'du-an', $project->ulid],
        ['deletePreview', 'du-an', $project->ulid],
        ['delete', 'du-an', $project->ulid],
        ['merge', 'du-an', $project->ulid, $mine->ulid],
        ['search', 'du-an', 'công'],
        // From a section the editor may see, a parent or target in the closed section, or in none:
        ['save', 'tin-tuc', null, $project->ulid, ['names' => ['vi' => 'Con']]],
        ['save', 'tin-tuc', null, $orphan->ulid, ['names' => ['vi' => 'Con']]],
        ['move', 'tin-tuc', $mine->ulid, $project->ulid, 0],
        ['move', 'tin-tuc', $mine->ulid, $orphan->ulid, 0],
        ['undoMove', 'tin-tuc', ['key' => $mine->ulid, 'parent' => $project->ulid, 'position' => 0, 'version' => $version]],
        ['deletePreview', 'tin-tuc', $mine->ulid, 'lift', $project->ulid],
        ['delete', 'tin-tuc', $mine->ulid, null, 'reassign', $project->ulid],
        ['merge', 'tin-tuc', $mine->ulid, $project->ulid],
    ] as $call) {
        $method = array_shift($call);
        expect(cxCall($this->editor, $method, ...$call))->toMatchArray(['ok' => false, 'reason' => 'section_invalid'], $method.' '.json_encode($call));
    }
    cxIn(1, fn () => expect($mine->fresh()?->parent_id)->toBe($this->root->id)->and(Taxonomy::query()->whereKey($project->id)->exists())->toBeTrue());

    // Someone who may see both sections moves between them.
    $both = cxUser(['taxonomies.manage', 'entries.view', 'forms.view']);
    expect(cxCall($both, 'load', 'du-an')['ok'])->toBeTrue()
        ->and(cxCall($both, 'move', 'tin-tuc', $mine->ulid, $project->ulid, 0)['ok'])->toBeTrue();
});

it('keeps a limited member inside their categories on every other endpoint', function (): void {
    $member = cxUser(['taxonomies.manage', 'entries.view']);
    [$mine, $child, $other] = cxIn(1, function () use ($member): array {
        $mine = cxCreate('Của tôi', $this->root);
        $child = cxCreate('Con của tôi', $mine);
        cxCreate('Con thứ hai', $mine);
        $other = cxCreate('Của người khác', $this->root);
        MemberCategoryScope::query()->create(['user_id' => $member->id, 'taxonomy_id' => $mine->id]);
        app(CategoryScopes::class)->forget();

        return [$mine, $child, $other];
    });
    $version = cxCall($member, 'load', 'tin-tuc')['version'];

    expect(cxCall($member, 'save', 'tin-tuc', null, $other->ulid, ['names' => ['vi' => 'Con lạ']]))->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits'])
        ->and(cxCall($member, 'merge', 'tin-tuc', $child->ulid, $other->ulid))->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits'])
        ->and(cxCall($member, 'undoMove', 'tin-tuc', ['key' => $child->ulid, 'parent' => $other->ulid, 'position' => 0, 'version' => $version]))->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits'])
        ->and(cxCall($member, 'moveTargets', 'tin-tuc', $other->ulid))->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits']);
    cxIn(1, fn () => expect($child->fresh()?->parent_id)->toBe($mine->id)->and(Taxonomy::query()->where('parent_id', $other->id)->exists())->toBeFalse());

    $options = [];
    foreach (cxCall($member, 'moveTargets', 'tin-tuc', $child->ulid)['groups'] as $group) {
        foreach ($group['options'] as $option) {
            $options[$option['name']] = $option;
        }
    }
    expect($options['Của người khác'])->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits']);

    $outside = cxCall($member, 'deletePreview', 'tin-tuc', $other->ulid);
    $inside = cxCall($member, 'deletePreview', 'tin-tuc', $child->ulid, 'lift', null, true);
    $targets = [];
    foreach ($inside['targets'] as $group) {
        foreach ($group['options'] as $option) {
            $targets[$option['name']] = $option;
        }
    }
    expect($outside)->toMatchArray(['ok' => true, 'allowed' => false])
        ->and($inside)->toMatchArray(['ok' => true, 'allowed' => true])
        ->and($targets['Của người khác'])->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits'])
        ->and($targets['Con thứ hai'])->toMatchArray(['ok' => true]);
});

it('counts in the delete preview exactly the menu links the delete moves', function (): void {
    [$source, $target] = cxIn(1, function (): array {
        $source = cxCreate('Tin cũ', $this->root);
        $target = cxCreate('Tin mới', $this->root);
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        foreach (range(0, 1) as $position) {
            MenuItem::query()->create(['menu_id' => $menu->id, 'position' => $position, 'link_type' => 'taxonomy', 'routable_type' => 'taxonomy', 'routable_id' => $source->id]);
        }
        MenuItem::query()->where('position', 1)->firstOrFail()->delete();   // one link in the menu trash

        return [$source, $target];
    });

    // the same figures with and without a place; the link in the menu trash shows nothing already
    cxIn(1, fn () => MenuAssignment::query()->create(['menu_id' => MenuItem::query()->firstOrFail()->menu_id, 'region_key' => 'primary', 'locale' => 'vi']));
    $figures = ['menuLinks' => 2, 'menuLost' => 1, 'menuLostBelow' => 0];
    expect(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid))->toMatchArray($figures)
        ->and(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid, 'lift', $target->ulid))->toMatchArray($figures);

    $deleted = cxCall($this->editor, 'delete', 'tin-tuc', $source->ulid, null, 'reassign', $target->ulid);
    expect($deleted)->toMatchArray(['ok' => true, 'menu_links' => 2]);
});

/** A menu shown in $region (none when null), in the website context. */
function cxMenu(?string $region = 'primary', string $locale = 'vi'): int
{
    $menu = app(SaveMenu::class)->handle(null, 'Menu '.($region ?? 'cất đi').' '.$locale);
    if ($region !== null) {
        MenuAssignment::query()->create(['menu_id' => $menu->id, 'region_key' => $region, 'locale' => $locale]);
    }

    return $menu->id;
}

/** A menu item leading to $category, or to a page address when null. */
function cxItem(int $menu, ?Taxonomy $category, ?MenuItem $parent = null, array $meta = []): MenuItem
{
    $target = $category === null
        ? ['link_type' => 'url', 'url' => '/lien-he']
        : ['link_type' => 'taxonomy', 'routable_type' => 'taxonomy', 'routable_id' => $category->id];

    return MenuItem::query()->create(['menu_id' => $menu, 'parent_id' => $parent?->id, 'position' => 0, 'meta' => $meta, ...$target]);
}

it('counts every menu item that stops showing: the ones that lead to what goes and all under them', function (): void {
    [$source, $child] = cxIn(1, function (): array {
        $source = cxCreate('Tin cũ', $this->root);
        $child = cxCreate('Tin cũ hơn', $source);
        $menu = cxMenu();
        $top = cxItem($menu, $source);
        $a = cxItem($menu, null, $top);
        $b = cxItem($menu, null, $a);
        cxItem($menu, $source, $b);   // under a lost one: counted once, as one that leads there
        cxItem($menu, null, $top);
        cxItem($menu, null, $top);
        cxItem($menu, null, $top);
        cxItem($menu, null, $top, ['hidden' => true]);   // a hidden child shows nothing already
        $hidden = cxItem($menu, null, meta: ['hidden' => true]);
        cxItem($menu, $source, $hidden);
        cxItem(cxMenu(null), $source);   // a menu shown nowhere
        cxItem(cxMenu('footer', 'en'), $source);
        cxItem($menu, $child);

        return [$source, $child];
    });

    // children lifted: the sub-category stays, and so does the item leading to it
    expect(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid))->toMatchArray(['menuLinks' => 5, 'menuLost' => 3, 'menuLostBelow' => 5])
        ->and(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid, 'delete'))->toMatchArray(['menuLinks' => 6, 'menuLost' => 4, 'menuLostBelow' => 5]);
});

it('counts nothing of another website\'s menus', function (): void {
    $source = cxIn(1, fn () => cxCreate('Tin cũ', $this->root));
    cxIn(2, function () use ($source): void {
        cxItem(cxMenu(), $source);
    });

    expect(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid))->toMatchArray(['menuLinks' => 0, 'menuLost' => 0, 'menuLostBelow' => 0]);
});

it('reads the menus with as many queries for forty items as for one', function (): void {
    cxIn(1, function (): void {
        $source = cxCreate('Tin cũ', $this->root);
        $menu = cxMenu();
        $top = cxItem($menu, $source);
        $queries = function () use ($source): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(MenuLoss::class)->of([$source->id]);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        expect($queries())->toBeLessThanOrEqual(2);
        $one = $queries();
        foreach (range(1, 40) as $ignored) {
            cxItem($menu, null, $top);
        }
        expect($queries())->toBe($one)->and(app(MenuLoss::class)->of([$source->id]))->toBe(['items' => 1, 'below' => 40]);
    });
});

/**
 * An empty category «Tin cũ» under «Tin công ty», with one menu link to it and the limit of a member and
 * of an open invitation on it.
 *
 * @return array{0: Taxonomy, 1: Taxonomy, 2: User, 3: Invitation, 4: MenuItem}
 */
function cxEmptyLimited(Taxonomy $root): array
{
    $writer = cxUser(['entries.view', 'entries.create']);

    return cxIn(1, function () use ($root, $writer): array {
        $parent = cxCreate('Tin công ty', $root);
        $source = cxCreate('Tin cũ', $parent);
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $link = MenuItem::query()->create(['menu_id' => $menu->id, 'position' => 0, 'link_type' => 'taxonomy', 'routable_type' => 'taxonomy', 'routable_id' => $source->id]);
        MemberCategoryScope::query()->create(['user_id' => $writer->id, 'taxonomy_id' => $source->id]);
        $invitation = Invitation::query()->create(['email' => 'moi@a.test', 'token_hash' => hash('sha256', 'cx'), 'expires_at' => now()->addDay(), 'sent_at' => now()]);
        InvitationCategoryScope::query()->create(['invitation_id' => $invitation->id, 'taxonomy_id' => $source->id]);
        app(CategoryScopes::class)->forget();

        return [$parent, $source, $writer, $invitation, $link];
    });
}

/** @return array{link: int|null, member: list<int>, invitation: list<int>} what points where */
function cxPointers(User $writer, Invitation $invitation, MenuItem $link): array
{
    return cxIn(1, fn (): array => [
        'link' => $link->fresh()?->routable_id,
        'member' => MemberCategoryScope::query()->where('user_id', $writer->id)->pluck('taxonomy_id')->all(),
        'invitation' => InvitationCategoryScope::query()->where('invitation_id', $invitation->id)->pluck('taxonomy_id')->all(),
    ]);
}

it('takes the menu link and the limits of an empty category to its parent, as the dialog says', function (): void {
    [$parent, $source, $writer, $invitation, $link] = cxEmptyLimited($this->root);
    $manager = cxUser(['taxonomies.manage', 'entries.view', 'users.manage']);
    cxIn(1, fn () => Role::query()->where('name', 'cs-'.md5('taxonomies.manage,entries.view,users.manage'))->update(['level' => 60]));

    expect(cxCall($manager, 'deletePreview', 'tin-tuc', $source->ulid, 'lift', $parent->ulid, false, 'reassign'))
        ->toMatchArray(['ok' => true, 'items' => 0, 'held' => false, 'menuLinks' => 1, 'limitedMembers' => 2, 'limitsWiden' => true, 'mayMoveLimits' => true]);

    // a page that does not say what it showed moves no limit
    expect(cxCall($manager, 'delete', 'tin-tuc', $source->ulid, null, 'reassign', $parent->ulid, false))->toMatchArray(['ok' => false, 'reason' => 'limits_changed']);

    // the call the dialog makes for it (tests/js/admin-categories.test.mjs holds the script to it)
    expect(cxCall($manager, 'delete', 'tin-tuc', $source->ulid, null, 'reassign', $parent->ulid, false, 2))->toMatchArray(['ok' => true, 'items' => 0, 'menu_links' => 1])
        ->and(cxPointers($writer, $invitation, $link))->toBe(['link' => $parent->id, 'member' => [$parent->id], 'invitation' => [$parent->id]]);
});

it('refuses to move a limit the dialog did not show, for a delete and a merge', function (): void {
    [$parent, $source, $writer, $invitation, $link] = cxEmptyLimited($this->root);
    $manager = cxUser(['taxonomies.manage', 'entries.view', 'users.manage']);
    cxIn(1, fn () => Role::query()->where('name', 'cs-'.md5('taxonomies.manage,entries.view,users.manage'))->update(['level' => 60]));
    $before = cxPointers($writer, $invitation, $link);

    expect(cxCall($manager, 'delete', 'tin-tuc', $source->ulid, null, 'reassign', $parent->ulid, false, 1))->toMatchArray(['ok' => false, 'reason' => 'limits_changed', 'message' => __('categories.reason_limits_changed')])
        ->and(cxCall($manager, 'merge', 'tin-tuc', $source->ulid, $parent->ulid, false, 1))->toMatchArray(['ok' => false, 'reason' => 'limits_changed'])
        ->and(cxCall($manager, 'delete', 'tin-tuc', $source->ulid, null, 'reassign', $parent->ulid, false, 'x'))->toMatchArray(['ok' => false])
        ->and(cxPointers($writer, $invitation, $link))->toBe($before)
        ->and(cxCall($manager, 'merge', 'tin-tuc', $source->ulid, $parent->ulid, false, 2))->toMatchArray(['ok' => true]);
});

it('says a limit gets wider only where the place lies above what goes, at any height', function (): void {
    [$parent, $source] = cxEmptyLimited($this->root);
    $beside = cxIn(1, fn (): Taxonomy => cxCreate('Tin khác', $this->root));
    $widens = fn (Taxonomy $to): mixed => cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid, 'lift', $to->ulid)['limitsWiden'] ?? null;

    expect([$widens($parent), $widens($this->root), $widens($beside)])->toBe([true, true, false]);
});

it('refuses when a limited member rises above the person while the delete runs', function (): void {
    [$parent, $source, $writer, $invitation, $link] = cxEmptyLimited($this->root);
    $manager = cxUser(['taxonomies.manage', 'entries.view', 'users.manage']);
    cxIn(1, fn () => Role::query()->where('name', 'cs-'.md5('taxonomies.manage,entries.view,users.manage'))->update(['level' => 60]));
    $before = cxPointers($writer, $invitation, $link);
    $raised = false;
    DB::listen(function (QueryExecuted $query) use (&$raised): void {
        if (! $raised && str_starts_with((string) ($query->bindings[0] ?? ''), 'category_scopes:')) {
            $raised = true;
            Role::query()->where('name', 'cs-'.md5('entries.view,entries.create'))->update(['level' => 65]);   // above the person's 60, below the levels whose limits do not count
        }
    });

    expect(cxCall($manager, 'delete', 'tin-tuc', $source->ulid, null, 'reassign', $parent->ulid, false, 2))->toMatchArray(['ok' => false, 'reason' => 'has_scoped_members'])
        ->and($raised)->toBeTrue()
        ->and(cxPointers($writer, $invitation, $link))->toBe($before);
});

it('says in the preview when the person may not move the limits on what goes, as the delete refuses it', function (): void {
    [$parent, $source, $writer, $invitation, $link] = cxEmptyLimited($this->root);
    $before = cxPointers($writer, $invitation, $link);

    expect(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid))->toMatchArray(['ok' => true, 'mayMoveLimits' => false])
        ->and(cxCall($this->editor, 'delete', 'tin-tuc', $source->ulid, null, 'reassign', $parent->ulid, false))->toMatchArray(['ok' => false, 'reason' => 'has_scoped_members'])
        ->and(cxPointers($writer, $invitation, $link))->toBe($before);

    // of the parent: only when its sub-categories go too
    expect(cxCall($this->editor, 'deletePreview', 'tin-tuc', $parent->ulid, 'lift'))->toMatchArray(['limitedMembers' => 0, 'mayMoveLimits' => true])
        ->and(cxCall($this->editor, 'deletePreview', 'tin-tuc', $parent->ulid, 'delete'))->toMatchArray(['limitedMembers' => 2, 'mayMoveLimits' => false]);
});

it('draws the dialog\'s list, its legend and its notes from the rules of the screen\'s script', function (): void {
    cxIn(1, fn () => cxCreate('Tin công ty', $this->root));

    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()
        ->assertSeeHtml('<template x-if="delAsksPlace">')
        ->assertSeeHtml('x-text="delLegend"')
        ->assertSeeHtml('x-text="delScopeLine"')
        ->assertSeeHtml('x-show="delGovNote"')
        ->assertSeeHtml('id="cm-del-fx" tabindex="-1"')
        ->assertSeeHtml('<template x-if="delMenuChecking">')
        ->assertSee(__('categories.ui_fx_menu_changed'));
});

it('keeps the templates a save leaves out, as it keeps the other fields', function (): void {
    $category = cxIn(1, fn () => cxCreate('Tin', $this->root, extra: ['listTemplate' => 'category', 'detailTemplate' => 'post']));

    expect(cxCall($this->editor, 'save', 'tin-tuc', $category->ulid, null, ['names' => ['vi' => 'Tin ạ']])['ok'])->toBeTrue();
    cxIn(1, fn () => expect($category->fresh())->list_template->toBe('category')->detail_template->toBe('post'));

    expect(cxCall($this->editor, 'save', 'tin-tuc', $category->ulid, null, ['listTemplate' => null])['ok'])->toBeTrue();
    cxIn(1, fn () => expect($category->fresh())->list_template->toBeNull()->detail_template->toBe('post'));
});

it('saves a category whose own template the theme no longer has, and still checks a new one', function (): void {
    $category = cxIn(1, function (): Taxonomy {
        $category = cxCreate('Tin', $this->root, extra: ['listTemplate' => 'category']);
        $category->forceFill(['list_template' => 'gone-layout', 'detail_template' => 'gone-post'])->save();   // the theme dropped both layouts since

        return $category;
    });

    expect(cxCall($this->editor, 'save', 'tin-tuc', $category->ulid, null, ['names' => ['vi' => 'ấn phẩm mới ạ']])['ok'])->toBeTrue()
        ->and(cxCall($this->editor, 'save', 'tin-tuc', $category->ulid, null, ['listTemplate' => 'gone-layout'])['ok'])->toBeTrue()
        ->and(cxCall($this->editor, 'save', 'tin-tuc', $category->ulid, null, ['listTemplate' => 'other-missing']))->toMatchArray(['ok' => false, 'reason' => 'template_invalid']);
    cxIn(1, fn () => expect($category->fresh())->list_template->toBe('gone-layout')->detail_template->toBe('gone-post'));
});

it('previews "Bỏ gắn" as the delete does it: no target, so no menu link follows', function (): void {
    [$source, $target] = cxIn(1, function (): array {
        $source = cxCreate('Tin cũ', $this->root);
        $target = cxCreate('Tin mới', $this->root);
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        MenuItem::query()->create(['menu_id' => $menu->id, 'position' => 0, 'link_type' => 'taxonomy', 'routable_type' => 'taxonomy', 'routable_id' => $source->id]);

        return [$source, $target];
    });

    expect(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid, 'lift', $target->ulid, false, 'reassign')['menuLinks'])->toBe(1)
        ->and(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid, 'lift', $target->ulid, false, 'detach'))->toMatchArray(['menuLinks' => 1])
        ->and(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid, 'lift', null, false, 'nowhere'))->toMatchArray(['ok' => false, 'reason' => 'input_invalid'])
        ->and(cxCall($this->editor, 'deletePreview', 'tin-tuc', $source->ulid, 'lift', $target->ulid, true, 'detach'))->toMatchArray(['ok' => false, 'reason' => 'input_invalid']);

    expect(cxCall($this->editor, 'delete', 'tin-tuc', $source->ulid, null, 'detach', $target->ulid))->toMatchArray(['ok' => true, 'menu_links' => 0]);
});

it('draws the screen: the header, the theme\'s templates and each row carrying its category by key, names as text only', function (): void {
    [$book, $app] = cxIn(1, fn (): array => [cxCreate('Ấn <b>phẩm</b> mới', $this->root), cxCreate('Ứng dụng số', $this->root)]);

    $html = $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()
        ->assertSee(__('categories.title', ['section' => 'Tin tức', 'lower' => 'tin tức']))
        ->assertSee(__('categories.ui_add'))
        // below 768 the add button shows «+ Thêm», its name still «Thêm chuyên mục»
        ->assertSee('<span class="max-md:sr-only">'.e(__('categories.ui_add')).'</span><span class="md:hidden" aria-hidden="true">'.e(__('admin.list.add_short')).'</span>', false)
        ->assertSee('data-bs-lazy="bsCategories"', false)
        ->assertSee('Ấn <b>phẩm</b> mới')                // escaped, never markup
        ->assertDontSee('Ấn <b>phẩm</b> mới', false)
        ->assertSee('Ứng dụng số')
        ->assertSee(__('categories.ui_layout_category'))
        ->assertDontSee(__('categories.ui_empty_title'))
        ->getContent();

    // A stored follow-the-parent value is kept in the drawer under the tree column's label, never as a missing layout.
    expect($html)->toContain('<option value="@parent"')->toContain(__('categories.ui_layout_@parent'));

    expect($html)->toContain($book->ulid)->toContain($app->ulid)
        ->not->toMatch('/&quot;(id|parent_id|taxonomy_id|cover_media_id)&quot;:\d/');
});

it('draws a tree row\'s «Sửa» and «Mục con» as board 10 does: the bordered neutral button, never a tinted fill or the secondary hue', function (): void {
    cxIn(1, fn (): Taxonomy => cxCreate('Tin công ty', $this->root));

    $html = (string) $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->getContent();

    foreach ([e(__('categories.ui_edit_of', ['name' => 'Tin công ty'])), e(__('categories.ui_add_child_of', ['name' => 'Tin công ty']))] as $name) {
        expect(preg_match('/<button\b[^>]*aria-label="'.preg_quote($name, '/').'"[^>]*>/', $html, $tag))->toBe(1);
        expect($tag[0])->toContain('border border-border-input bg-surface text-text hover:bg-surface-hover')
            ->toContain('gap-1.5')
            ->not->toContain('bg-admin-primary/10')
            ->not->toContain('admin-secondary-text');
    }
});

it('draws the drawer\'s languages as the board does: pills, «+N» with the panel of every version, and the languages settings only for who may change them', function (): void {
    $url = 'http://a.test/admin/taxonomies?section=tin-tuc';
    $html = $this->actingAs($this->editor->fresh())->get($url)->assertOk()->getContent();
    expect($html)->not->toContain(e(__('categories.ui_lang_panel')), 'one language: no languages row at all');
    expect($html)->not->toContain('data-lang-chip', 'one language: no language chip beside the fields');

    cxIn(1, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        SiteLocale::query()->create(['locale' => 'ja', 'is_default' => false, 'enabled' => true, 'is_public' => false]);
        app(SiteLocaleContext::class)->forget();
    });
    $html = $this->actingAs($this->editor->fresh())->get($url)->assertOk()->getContent();
    expect($html)->toContain('aria-label="'.e(__('categories.ui_lang_panel')).'"')
        ->toContain('data-cm-lang-more')
        ->toContain('x-on:focusout="langLeave($event)"')
        ->toContain(e(__('categories.ui_lang_ja')))
        ->not->toContain('data-cm-lang-manage', 'a member who may not change the languages is not sent there')
        ->not->toContain(e(__('categories.ui_lang_search_ph')), 'the search starts at six languages');
    // the shared language chip (board 10 .lc) beside the six fields written per language — name, address,
    // the bands' heading, description and the two Google fields — each following the drawer's language
    expect(substr_count($html, 'data-lang-chip'))->toBe(6)
        ->and(substr_count($html, '[String(cur)] ?? String(cur).toUpperCase()"'))->toBe(6);

    // before Alpine starts, each chip already reads the drawer's first language (the main one)
    expect(preg_match_all('/\?\? String\(cur\)\.toUpperCase\(\)"\s*>Việt<\/span>/u', $html))->toBe(6)
        ->and($html)->not->toContain(e(__('admin.lb.no_result')), 'no search below six languages, so no «no result» line');

    $owner = cxUser(['taxonomies.manage', 'entries.view', 'settings.manage']);
    $this->actingAs($owner)->get($url)->assertOk()
        ->assertSee('/admin/settings/languages" data-cm-lang-manage', false)
        ->assertSee(__('admin.lb.manage'));

    // from six languages the panel has its search, and says so when it finds no language
    cxIn(1, function (): void {
        foreach (['zh', 'ko', 'fr', 'de'] as $locale) {
            SiteLocale::query()->create(['locale' => $locale, 'is_default' => false, 'enabled' => true, 'is_public' => false]);
        }
        app(SiteLocaleContext::class)->forget();
    });
    expect($this->actingAs($this->editor->fresh())->get($url)->assertOk()->getContent())
        ->toContain(e(__('categories.ui_lang_search_ph')))
        ->toMatch('/<p class="lb-none" role="status" x-show="! langAnyHit\(\)" x-cloak>'.preg_quote(e(__('admin.lb.no_result')), '/').'<\/p>/');
});

it('tells a member which categories they work in, and stands in a notice for a section they cannot open', function (): void {
    $member = cxUser(['taxonomies.manage', 'entries.view']);
    cxIn(1, function () use ($member): void {
        $wood = cxCreate('Đồ gỗ', $this->root);
        cxCreate('Ống thép', $this->root);
        MemberCategoryScope::query()->create(['user_id' => $member->id, 'taxonomy_id' => $wood->id]);
        $projects = cxCreate('Dự án');
        ContentSection::query()->create(['key' => 'du-an', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $projects->id, 'permission_prefix' => 'forms', 'sort_order' => 3]);
    });

    $this->actingAs($member->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()
        ->assertSee(__('categories.ui_role_text_limited', ['list' => 'Đồ gỗ']));
    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=du-an')->assertOk()
        ->assertSee(__('categories.ui_noperm_title'))
        ->assertDontSee('data-bs-lazy="bsCategories"', false);
    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=catalog')->assertOk()
        ->assertSee(__('categories.ui_locked_text'));
});

it('names the member\'s role in plain words on the no-permission notice', function (): void {
    $member = User::factory()->create();
    $custom = User::factory()->create();
    cxIn(1, function () use ($member, $custom): void {
        grantRole($member, 'contributor', ['taxonomies.manage', 'entries.view']);
        Role::query()->where('name', 'contributor')->update(['is_system' => true]);
        grantRole($custom, 'Kế toán bếp', ['taxonomies.manage', 'entries.view']);
        $projects = cxCreate('Dự án');
        ContentSection::query()->create(['key' => 'du-an', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $projects->id, 'permission_prefix' => 'forms', 'sort_order' => 3]);
    });
    app(TeamContext::class)->forget();

    $this->actingAs($member->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/taxonomies?section=du-an')->assertOk()
        ->assertSee(__('categories.ui_noperm_text', ['role' => 'Cộng tác viên'], 'vi'))
        ->assertDontSee('Contributor');
    $this->actingAs($custom->fresh())->get('http://a.test/admin/taxonomies?section=du-an')->assertOk()
        ->assertSee(__('categories.ui_noperm_text', ['role' => 'Kế toán bếp']));
});

it('hands the one picture picked for the cover to the drawer by its key, and ignores a file that is not a picture', function (): void {
    $editor = cxUser(['taxonomies.manage', 'entries.view', 'media.view']);
    cxIn(1, function () use ($editor): void {
        $picture = cxPicture('s/library/anh-bia-dep.jpg');
        $paper = Media::query()->create([
            'collection' => 'library', 'slug' => 'tai-lieu', 'hash' => hash('sha256', 'tài liệu'), 'storage_key' => 's/library/tai-lieu.pdf',
            'disk' => 'r2', 'original_filename' => 'tai-lieu.pdf', 'mime' => 'application/pdf', 'size' => 1024,
        ]);

        Livewire::actingAs($editor->fresh())->withQueryParams(['section' => 'tin-tuc'])->test(CategoriesIndex::class)
            ->call('openImagePicker', 'single')
            ->assertSet('imagePickerMode', 'single')
            ->assertSee(__('media.picker_insert_one'))
            ->call('togglePickerItem', $picture->id)
            ->call('insertPicked')
            ->assertSet('showImagePicker', false)
            ->assertDispatched('category-cover-picked', fn (string $name, array $params): bool => $params['key'] === $picture->storage_key && is_string($params['url']) && $params['url'] !== '');

        Livewire::actingAs($editor->fresh())->withQueryParams(['section' => 'tin-tuc'])->test(CategoriesIndex::class)
            ->call('openImagePicker', 'single')
            ->call('pickImage', $paper->id)
            ->assertNotDispatched('category-cover-picked');
    });
});

it('offers examples to start from that suit the section, and none for a section of the website\'s own', function (): void {
    cxIn(1, function (): void {
        $services = cxCreate('Dịch vụ');
        ContentSection::query()->create(['key' => 'services', 'label' => 'Dịch vụ', 'entry_type' => 'post', 'taxonomy_id' => $services->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
    });

    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=services')->assertOk()
        ->assertSee(__('categories.ui_examples'))
        ->assertSee([__('categories.ui_ex_s1'), __('categories.ui_ex_s2'), __('categories.ui_ex_s3')])
        ->assertDontSee(__('categories.ui_ex_n3'));
    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()
        ->assertSee(__('categories.ui_empty_title'))
        ->assertDontSee(__('categories.ui_examples'));
});

it('opens the section\'s own list from the count and the breadcrumb, and indents a narrow tree by the board\'s step', function (): void {
    cxIn(1, fn (): bool => cxCreate('Tin công ty', $this->root)->forceFill(['items_count' => 3])->save());

    $html = $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->getContent();

    expect($html)->toContain('href="'.route('admin.entries.index', ['section' => 'tin-tuc']).'"')
        ->toContain('--tree-step-narrow: 1.25rem');
});

it('points "Liên hệ hỗ trợ" on a locked section at the support mailbox', function (): void {
    config(['support.mailbox' => 'ho-tro@platform.test']);

    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=catalog')->assertOk()
        ->assertSee(__('categories.ui_locked_text'))
        ->assertSee(__('categories.ui_support'))
        ->assertSee('href="mailto:ho-tro@platform.test"', false);
});

it('offers only the layouts that can render a post as the detail layout of a post section', function (): void {
    $html = $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->getContent();

    $html = str_replace(['\\u0022', '&quot;'], '"', $html);
    preg_match('/"detailLayouts":(\[[^\]]*\])/', $html, $found);
    $detail = json_decode($found[1] ?? '[]', true);

    expect($detail)->toBe(['capability', 'job', 'post', 'project'])
        ->and($html)->toContain('"layouts":["grid-news"')
        ->and($html)->not->toContain('value="list-price"');
});

it('names the price list in a post section where a category holds it already', function (): void {
    cxIn(1, fn () => Taxonomy::query()->whereKey($this->root->id)->update(['list_template' => 'list-price']));

    $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->assertSee('value="list-price"', false);
});

it('offers a product section every layout as the detail layout', function (): void {
    cxIn(1, fn () => SiteModule::create(['module_key' => 'catalog', 'enabled' => true]));
    app()->forgetScopedInstances();

    $shopper = cxUser(['catalog.view', 'taxonomies.manage']);
    $html = $this->actingAs($shopper)->get('http://a.test/admin/taxonomies?section=catalog')->assertOk()->getContent();

    $html = str_replace(['\\u0022', '&quot;'], '"', $html);
    preg_match('/"detailLayouts":(\[[^\]]*\])/', $html, $found);
    $detail = json_decode($found[1] ?? '[]', true);

    expect($detail)->toContain('product')->toContain('category')->toContain('post');
});

it('only lets support staff look: every change is refused during a support session, and the screen says so', function (): void {
    [$jobs, $events] = cxIn(1, fn (): array => [cxCreate('Tuyển dụng', $this->root), cxCreate('Sự kiện', $this->root)]);
    $editor = $this->editor->fresh();
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($editor);
    app(SupportSession::class)->start($editor, $editor, 1, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware, so nothing starts the session on them;
    // hand each one this session, as StartSession does on a real request.
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    $version = TaxonomyTree::version('post_cat');
    $refused = ['ok' => false, 'reason' => 'support_session', 'message' => __('categories.reason_support_session')];

    expect(cxCall($editor, 'save', 'tin-tuc', null, null, ['names' => ['vi' => 'Mục mới']]))->toBe($refused)
        ->and(cxCall($editor, 'save', 'tin-tuc', $jobs->ulid, null, ['names' => ['vi' => 'Đổi tên']]))->toBe($refused)
        ->and(cxCall($editor, 'move', 'tin-tuc', $jobs->ulid, $events->ulid, 0))->toBe($refused)
        ->and(cxCall($editor, 'undoMove', 'tin-tuc', ['key' => $jobs->ulid, 'parent' => $this->root->ulid, 'position' => 0, 'version' => $version]))->toBe($refused)
        ->and(cxCall($editor, 'delete', 'tin-tuc', $jobs->ulid))->toBe($refused)
        ->and(cxCall($editor, 'merge', 'tin-tuc', $jobs->ulid, $events->ulid))->toBe($refused)
        // looking still works
        ->and(cxCall($editor, 'load', 'tin-tuc')['ok'])->toBeTrue()
        ->and(cxCall($editor, 'search', 'tin-tuc', 'tuyen')['ok'])->toBeTrue()
        ->and(cxCall($editor, 'deletePreview', 'tin-tuc', $jobs->ulid)['ok'])->toBeTrue();

    expect(TaxonomyTree::version('post_cat'))->toBe($version)
        ->and(cxIn(1, fn (): int => Taxonomy::query()->where('vocabulary', 'post_cat')->count()))->toBe(3);

    cxIn(1, fn () => Livewire::withQueryParams(['section' => 'tin-tuc'])->actingAs($editor)->test(CategoriesIndex::class)
        ->assertSee(__('categories.ui_support_banner'))
        ->assertSee(__('categories.ui_role_text_support'))
        ->assertSee(__('categories.ui_support_pan'))
        ->assertDontSee(__('categories.ui_role_text')));
});

it('changes categories as before when no support session is open', function (): void {
    expect(cxCall($this->editor, 'save', 'tin-tuc', null, null, ['names' => ['vi' => 'Mục mới']])['ok'])->toBeTrue();
    cxIn(1, fn () => Livewire::withQueryParams(['section' => 'tin-tuc'])->actingAs($this->editor->fresh())->test(CategoriesIndex::class)
        ->assertDontSee(__('categories.ui_support_banner'))
        ->assertDontSee(__('categories.ui_support_pan')));
});

it('draws the chosen-picture state of the drawer like the post editor\'s cover card: picture in a 120px box, «Bỏ ảnh» in its corner, «Chọn ảnh» below', function (): void {
    $html = $this->actingAs($this->editor->fresh())->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->getContent();

    expect($html)->toContain('data-cover-filled', 'x-on:click="dropCover()"', 'h-30 w-full overflow-hidden', 'size-full object-cover', 'id="cm-cover-pick"',
        'aria-label="'.e(__('categories.ui_drop_cover_title')).'"', 'title="'.e(__('categories.ui_pick_other_title')).'"')
        ->not->toContain('size-16');
});

/**
 * The settings the screen hands its script (`bsCategories(@js($config))`, a JSON.parse of a JS string).
 *
 * @return array<string, mixed>
 */
function cxConfig(string $html): array
{
    preg_match('/bsCategories\(JSON\.parse\(\'(.*?)\'\)\)/s', html_entity_decode($html), $m);
    $json = json_decode('"'.($m[1] ?? '').'"');

    return is_string($json) ? (json_decode($json, true) ?? []) : [];
}

/** A category's stored bands, read past RLS. */
function cxBands(Taxonomy $category): array
{
    $meta = DB::connection('pgsql_admin')->table('taxonomies')->where('id', $category->id)->value('meta');
    $meta = is_string($meta) ? json_decode($meta, true) : [];

    return is_array($meta['layout_blocks'] ?? null) ? $meta['layout_blocks'] : [];
}

/** One band as the drawer sends it: the mode picked and the mode it read when it opened. */
function cxBand(string $mode, string $read = 'default'): array
{
    return ['mode' => $mode, 'read' => $read];
}

it('carries each category\'s bands around its list: the mode and, per language, the names of its own blocks', function (): void {
    [$jobs, $news] = cxIn(1, function (): array {
        $jobs = cxCreate('Tuyển dụng', $this->root);
        Taxonomy::query()->whereKey($jobs->id)->update(['meta' => ['keep' => 1, 'layout_blocks' => [
            'before_list' => ['vi' => ['blocks' => [['type' => 'features', 'props' => ['heading' => 'Vì sao chọn An Vinh?', 'items' => [['title' => 'Thu nhập'], ['title' => 'Đào tạo'], ['title' => 'Đời sống'], ['title' => 'Gần nhà']]]], ['type' => 'cta', 'props' => []]]]],
            'after_list' => 'none',
            'post_aside' => 'none',
        ]]]);

        return [$jobs, cxCreate('Tin công ty', $this->root)];
    });

    $rows = cxRows(cxCall($this->editor, 'load', 'tin-tuc'));
    expect($rows['Tuyển dụng']['bands'])->toBe([
        'before_list' => ['mode' => 'own', 'own' => ['vi' => [
            ['name' => 'Vì sao chọn An Vinh?', 'kind' => __('entries.block.features'), 'items' => 4],
            ['name' => __('entries.block.cta'), 'kind' => __('entries.block.cta'), 'items' => 0],
        ]]],
        'after_list' => ['mode' => 'none', 'own' => []],
    ])->and($rows['Tin công ty']['bands'])->toBe([
        'before_list' => ['mode' => 'default', 'own' => []],
        'after_list' => ['mode' => 'default', 'own' => []],
    ]);
});

it('saves the bands with the drawer: hidden, own (empty until blocks are added, then kept as they are) and back to the website\'s default', function (): void {
    $jobs = cxIn(1, fn (): Taxonomy => cxCreate('Tuyển dụng', $this->root));
    $names = ['names' => ['vi' => 'Tuyển dụng']];

    expect(cxCall($this->editor, 'save', 'tin-tuc', $jobs->ulid, null, $names + ['bands' => ['before_list' => cxBand('none'), 'after_list' => cxBand('own')]]))->toMatchArray(['ok' => true])
        ->and(cxBands($jobs))->toBe(['after_list' => ['vi' => ['blocks' => []]], 'before_list' => 'none']);

    // blocks added in «Trình dựng trang» stay when a drawer moves the band to the mode it has now
    cxIn(1, fn () => Taxonomy::query()->whereKey($jobs->id)->update(['meta->layout_blocks->after_list' => ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Gửi CV ở']]]]]]));
    expect(cxCall($this->editor, 'save', 'tin-tuc', $jobs->ulid, null, $names + ['bands' => ['after_list' => cxBand('own')]]))->toMatchArray(['ok' => true])
        ->and(cxBands($jobs)['after_list']['vi']['blocks'][0]['props']['heading'])->toBe('Gửi CV ở');

    // a save that names no bands, or the website's default for both, leaves nothing of the category's own
    expect(cxCall($this->editor, 'save', 'tin-tuc', $jobs->ulid, null, $names))->toMatchArray(['ok' => true])
        ->and(cxBands($jobs))->toHaveKeys(['before_list', 'after_list'])
        ->and(cxCall($this->editor, 'save', 'tin-tuc', $jobs->ulid, null, $names + ['bands' => ['before_list' => cxBand('default', 'none'), 'after_list' => cxBand('default', 'own')]]))->toMatchArray(['ok' => true])
        ->and(cxBands($jobs))->toBe([]);

    // a new category takes its bands in the same save
    $made = cxCall($this->editor, 'save', 'tin-tuc', null, null, ['names' => ['vi' => 'Dự án mới'], 'bands' => ['after_list' => cxBand('none')]]);
    $new = cxIn(1, fn (): Taxonomy => Taxonomy::query()->where('ulid', $made['key'])->firstOrFail());
    expect(cxBands($new))->toBe(['after_list' => 'none']);
});

it('refuses a drawer that read a band before it was changed elsewhere, and keeps the whole category as it is now', function (): void {
    $jobs = cxIn(1, fn (): Taxonomy => cxCreate('Tuyển dụng', $this->root));
    $refused = ['ok' => false, 'reason' => 'version_stale', 'message' => __('categories.reason_version_stale')];

    // the drawer read «Mặc định»; meanwhile «Trình dựng trang» gave the band blocks of its own
    $own = ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Gửi CV ở']]]]];
    cxIn(1, fn () => Taxonomy::query()->whereKey($jobs->id)->update(['meta' => ['layout_blocks' => ['after_list' => $own]]]));
    expect(cxCall($this->editor, 'save', 'tin-tuc', $jobs->ulid, null, ['names' => ['vi' => 'Đổi tên'], 'bands' => ['before_list' => cxBand('none'), 'after_list' => cxBand('none')]]))->toBe($refused)
        ->and(cxBands($jobs))->toBe(['after_list' => $own])
        ->and(cxRows(cxCall($this->editor, 'load', 'tin-tuc')))->toHaveKey('Tuyển dụng')->not->toHaveKey('Đổi tên');

    // the drawer read the band's own blocks; meanwhile another member put it back on the default
    cxIn(1, fn () => Taxonomy::query()->whereKey($jobs->id)->update(['meta' => ['keep' => 1]]));
    expect(cxCall($this->editor, 'save', 'tin-tuc', $jobs->ulid, null, ['names' => ['vi' => 'Tuyển dụng'], 'bands' => ['after_list' => cxBand('none', 'own')]]))->toBe($refused)
        ->and(cxBands($jobs))->toBe([]);

    // a drawer that read the band as it is still saves it
    expect(cxCall($this->editor, 'save', 'tin-tuc', $jobs->ulid, null, ['names' => ['vi' => 'Tuyển dụng'], 'bands' => ['after_list' => cxBand('none')]]))->toMatchArray(['ok' => true])
        ->and(cxBands($jobs))->toBe(['after_list' => 'none']);
});

it('refuses bands of the wrong shape as input_invalid and keeps the category as it was', function (): void {
    $jobs = cxIn(1, fn (): Taxonomy => cxCreate('Tuyển dụng', $this->root));

    foreach ([['post_aside' => cxBand('none')], ['before_list' => cxBand('mine')], ['before_list' => cxBand('none', 'mine')], ['before_list' => 'none'], ['before_list' => ['vi' => []]], 'none'] as $bands) {
        expect(cxCall($this->editor, 'save', 'tin-tuc', $jobs->ulid, null, ['names' => ['vi' => 'Đổi tên'], 'bands' => $bands]))->toMatchArray(['ok' => false, 'reason' => 'input_invalid']);
    }
    expect(cxBands($jobs))->toBe([])
        ->and(cxRows(cxCall($this->editor, 'load', 'tin-tuc')))->toHaveKey('Tuyển dụng');
});

it('keeps a limited member\'s bands inside their categories, the name and the band refused together', function (): void {
    $member = cxUser(['taxonomies.manage', 'entries.view']);
    [$mine, $other] = cxIn(1, function () use ($member): array {
        $mine = cxCreate('Của tôi', $this->root);
        $other = cxCreate('Của người khác', $this->root);
        MemberCategoryScope::query()->create(['user_id' => $member->id, 'taxonomy_id' => $mine->id]);
        app(CategoryScopes::class)->forget();

        return [$mine, $other];
    });

    expect(cxCall($member, 'save', 'tin-tuc', $other->ulid, null, ['names' => ['vi' => 'Của người khác'], 'bands' => ['before_list' => cxBand('none')]]))->toMatchArray(['ok' => false, 'reason' => 'outside_category_limits'])
        ->and(cxBands($other))->toBe([])
        ->and(cxCall($member, 'save', 'tin-tuc', $mine->ulid, null, ['names' => ['vi' => 'Của tôi'], 'bands' => ['before_list' => cxBand('none')]]))->toMatchArray(['ok' => true])
        ->and(cxBands($mine))->toBe(['before_list' => 'none']);
});

it('draws the drawer\'s bands as the board does and hands the screen the website\'s default blocks, the builder\'s address and the category to reopen', function (): void {
    $jobs = cxIn(1, function (): Taxonomy {
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => [
            'after_list' => ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Chưa thấy vị trí phù hợp?']]]]],
        ]]);

        $jobs = cxCreate('Tuyển dụng', $this->root);
        Taxonomy::query()->whereKey($jobs->id)->update(['meta' => ['layout_blocks' => ['before_list' => ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Vì sao chọn An Vinh?']]]]]]]]);

        return $jobs;
    });

    $html = $this->actingAs($this->editor->fresh())->withSession([BandEditor::FLASH => 'Đã lưu ở'])
        ->get('http://a.test/admin/taxonomies?section=tin-tuc&open='.$jobs->ulid)->assertOk()
        ->assertSee(__('categories.ui_bands_title'))->assertSee(__('categories.ui_bands_lead'))
        ->assertSee(__('categories.ui_band_list'))->assertSee(__('categories.ui_band_auto'))
        ->assertSee(__('categories.ui_band_edit'))->assertSee(__('categories.ui_band_from'))
        ->assertSee(__('categories.ui_band_opt_def'))->assertSee(__('categories.ui_band_opt_own'))->assertSee(__('categories.ui_band_opt_none_s'))
        ->getContent();

    // the band editor's message is said once: the screen opened again is quiet
    expect(cxConfig((string) $this->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->getContent())['flash'])->toBe('');

    expect($html)->toContain('id="cm-bands"', 'data-cm-band="before_list"', 'data-cm-band="after_list"', 'x-model="pan.d.bands[\'after_list\']"')
        ->and(cxConfig($html))->toMatchArray([
            'open' => $jobs->ulid, 'flash' => 'Đã lưu ở',
            'bandSite' => ['before_list' => [], 'after_list' => ['vi' => [['name' => 'Chưa thấy vị trí phù hợp?', 'kind' => __('entries.block.cta'), 'items' => 0]]]],
            'bandUrl' => 'http://a.test/admin/taxonomies/__key__/bands/__slot__',
        ]);

    // the row the drawer opens from carries the category's bands
    preg_match('/data-node="([^"]*'.$jobs->ulid.'[^"]*)"/', $html, $row);
    expect(json_decode(html_entity_decode($row[1] ?? ''), true)['bands']['before_list'] ?? null)
        ->toBe(['mode' => 'own', 'own' => ['vi' => [['name' => 'Vì sao chọn An Vinh?', 'kind' => __('entries.block.cta'), 'items' => 0]]]]);

    // a key that is not one is never handed on
    expect(cxConfig($this->get('http://a.test/admin/taxonomies?section=tin-tuc&open=../x')->assertOk()->getContent())['open'])->toBe('');
});

it('names each band block with how many items it holds, 0 for a block without a list', function (): void {
    $blocks = [
        ['type' => 'features', 'props' => ['heading' => 'Vì sao chọn An Vinh?', 'items' => [['title' => 'a'], ['title' => 'b'], ['title' => 'c'], ['title' => 'd']]]],
        ['type' => 'cta', 'props' => ['heading' => 'Chưa thấy vị trí phù hợp?']],
        ['type' => 'features', 'props' => ['heading' => 'Lạ', 'items' => 'not a list']],
        'not a block',
    ];

    expect(array_column(CategoryBands::names($blocks), 'items'))->toBe([4, 0, 0]);
});

it('counts the items of the list each block kind\'s schema names, whatever that list is called', function (): void {
    $logo = ['image_url' => '', 'name' => 'Đối tác'];
    $blocks = [
        // a gallery's pictures and a partners strip's logos sit under their own keys, not `items`
        ['type' => 'gallery', 'props' => ['images' => [['image_url' => 'a'], ['image_url' => 'b'], ['image_url' => 'c']]]],
        ['type' => 'partners', 'props' => ['heading' => 'Đối tác', 'logos' => [$logo, $logo]]],
        ['type' => 'team', 'props' => ['members' => [['name' => 'An']]]],
        // a text block's paragraphs are its text, not items; an «about» block counts its shortcut links, not its paragraphs
        ['type' => 'richtext', 'props' => ['paragraphs' => ['Một', 'Hai']]],
        ['type' => 'about', 'props' => ['paragraphs' => ['Một', 'Hai', 'Ba'], 'links' => [['label' => 'Liên hệ']]]],
        // a key → value map is no list, and entries that are not records are not counted
        ['type' => 'partners', 'props' => ['logos' => ['a' => $logo, 'b' => $logo]]],
        ['type' => 'gallery', 'props' => ['images' => [['image_url' => 'a'], 'x', 3, null]]],
        // a prop named `items` on a kind whose schema has no such list says nothing
        ['type' => 'cta', 'props' => ['items' => [['title' => 'a']]]],
        // a kind the registry does not know
        ['type' => 'unknown_kind', 'props' => ['items' => [['title' => 'a']]]],
    ];

    expect(array_column(CategoryBands::names($blocks), 'items'))->toBe([3, 2, 1, 0, 1, 0, 1, 0, 0]);
});

/** The class tokens of the first element $xpath finds in $html. */
function cxClassesAt(string $html, string $xpath): array
{
    $node = cxNodeAt($html, $xpath);

    return preg_split('/\s+/', trim($node->getAttribute('class'))) ?: [];
}

function cxNodeAt(string $html, string $xpath): DOMElement
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
    $node = (new DOMXPath($dom))->query($xpath)?->item(0);
    expect($node)->toBeInstanceOf(DOMElement::class, 'nothing matches '.$xpath);

    /** @var DOMElement $node */
    return $node;
}

it('heads the screen with board 10\'s words: «Chuyên mục tin tức» and its line', function (): void {
    cxIn(1, fn (): Taxonomy => cxCreate('Tin công ty', $this->root));

    $html = $this->actingAs($this->editor->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->getContent();

    expect(cxNodeAt($html, '//h1')->textContent)->toContain('Chuyên mục tin tức')->not->toContain('·')
        ->and($html)->toContain('Nhóm tin tức theo chủ đề để khách tìm dễ hơn và đường dẫn gọn hơn.')
        ->not->toContain('Chuyên mục giúp khách tìm');
});

it('ends the role note with the roles that only pick categories when writing, open from 900px', function (): void {
    cxIn(1, function (): void {
        foreach ([['author', 30, ['entries.view', 'entries.create']], ['contributor', 20, ['entries.view', 'entries.create']],
            ['editor', 50, ['entries.view', 'entries.create', 'taxonomies.manage']], ['viewer', 10, ['entries.view']], ['Thực tập', 5, ['entries.create']]] as [$name, $level, $permissions]) {
            grantRole(User::factory()->create(), $name, $permissions);
            Role::query()->where('site_id', 1)->where('name', $name)->update(['is_system' => $name !== 'Thực tập', 'level' => $level]);
        }
        cxCreate('Tin công ty', $this->root);
    });
    cxIn(2, fn () => grantRole(User::factory()->create(), 'Cây bút B', ['entries.create']));
    app(TeamContext::class)->forget();

    $html = $this->actingAs($this->editor->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->getContent();

    // highest level first, the site's own roles only; the editor and the viewer are not named
    $sum = cxNodeAt($html, '//*[@data-cm-role-sum]');
    expect(trim($sum->textContent))->toBe('Người viết, Cộng tác viên, Thực tập: chỉ chọn chuyên mục khi viết bài')
        ->and($html)->not->toContain('Cây bút B');
    // the words and the roles sit after the role's chip in the one note; below 900px «Chi tiết quyền» opens them
    $note = $sum->parentNode;
    expect($note)->toBeInstanceOf(DOMElement::class)
        ->and($note->getAttribute('role'))->toBe('note');
    foreach (['//*[@data-cm-role-text]', '//*[@data-cm-role-sum]'] as $part) {
        $el = cxNodeAt($html, $part);
        expect($el->hasAttribute('x-show'))->toBeFalse()
            ->and($el->getAttribute('x-bind:class'))->toBe("{ '@max-[56.24rem]:hidden': ! roleOpen }")
            ->and(cxClassesAt($html, $part))->not->toContain('hidden');
    }
    expect(cxClassesAt($html, '//*[@data-cm-role-text]'))->toContain('@min-[56.25rem]:grow')
        ->and(cxClassesAt($html, '//*[@role="note"]/button[contains(@*[name()="x-on:click"], "roleOpen")]'))->toContain('@min-[56.25rem]:hidden');
});

it('keeps the search, «Lọc» and an edged «Thu gọn» on one tools row below 900px, as board 10 draws it', function (): void {
    cxIn(1, fn (): Taxonomy => cxCreate('Sự kiện', cxCreate('Tin công ty', $this->root)));

    $html = $this->actingAs($this->editor->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/taxonomies?section=tin-tuc')->assertOk()->getContent();

    $box = cxNodeAt($html, '//div[@data-cm-qbox]');
    $filter = cxNodeAt($html, '//button[@data-guide="chips"]');
    $fold = cxNodeAt($html, '//button[@data-cm-fold]');
    // the three share one row: the same parent
    expect($filter->parentNode?->getNodePath())->toBe($box->parentNode?->getNodePath())->and($fold->parentNode?->getNodePath())->toBe($box->parentNode?->getNodePath());
    // the field may narrow to 6rem below 900px (16rem and up stays as it was), its hint shortening to what fits
    expect(cxClassesAt($html, '//div[@data-cm-qbox]'))->toContain('@max-[56.24rem]:basis-24')->toContain('@max-[56.24rem]:min-w-24')->toContain('min-w-48')
        ->and($box->getAttribute('x-data'))->toContain('Tìm chuyên mục')->toContain('\u0022Tìm\u0022]')
        // the short hint is bound, not written, so a re-render of the screen keeps it
        ->and($box->getAttribute('x-init'))->toContain('ph = hints.find(')->not->toContain('.placeholder =')
        ->and(cxNodeAt($html, '//div[@data-cm-qbox]//input[@data-cm-q]')->getAttribute('x-bind:placeholder'))->toBe('ph');
    // «Thu gọn» wears the field edge on the card fill below 900px, and stays the plain ghost button wider
    $foldClasses = cxClassesAt($html, '//button[@data-cm-fold]');
    expect($foldClasses)->toContain('@max-[56.24rem]:border')->toContain('@max-[56.24rem]:border-border-input')->toContain('@max-[56.24rem]:bg-surface')
        ->toContain('text-accent')->not->toContain('border')->not->toContain('border-border-input');
    // a ghost button without framed-narrow is unchanged
    expect(cxClassesAt($html, '//*[@role="note"]/button[contains(@*[name()="x-on:click"], "roleOpen")]'))->not->toContain('@max-[56.24rem]:border');
});
