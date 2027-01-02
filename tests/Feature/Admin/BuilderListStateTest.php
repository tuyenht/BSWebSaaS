<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\ListCount;
use App\Modules\Admin\Support\Builder\LookRows;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\BranchMap;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\ListDisplay;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Livewire\Livewire;
use Tests\Fixtures\StorefrontCards;

/*
 * What the page builder says about a block beside its choices: what a list is now (a slider, a grid, logos
 * that slide on a phone only, a grid a phone swipes) with the settings that work there, the logo sizes,
 * what a grid's source puts in it, and that a block is hidden from visitors.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/**
 * @param  array<string, mixed>  $props
 * @return array<string, array{label: string, options: list<mixed>, note: string}> the rows by prop
 */
function blsRows(string $type, array $props, ?int $count = null): array
{
    $schema = app(ComponentRegistry::class)->schemaFor($type);
    $count ??= ListDisplay::most($type, $props);

    return array_column(LookRows::display($type, $schema, $props, false, static fn (): int => $count), null, 'prop');
}

/** @return list<array<string, string>> */
function blsLogos(int $n): array
{
    return array_map(static fn (int $i): array => ['name' => "Hãng {$i}"], range(1, $n));
}

/**
 * The page builder open on a page with these blocks.
 *
 * @param  list<array<string, mixed>>  $blocks
 */
function blsOpen(array $blocks): string
{
    $user = User::factory()->create();
    grantRole($user, 'bls-editor', ['entries.view', 'entries.create', 'entries.edit.any']);
    $user = $user->fresh() ?? $user;
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $user->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return Livewire::actingAs($user)->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'vi'])
        ->call('openBuilder')->assertSet('builderOpen', true)->html();
}

/** The text of the elements a control is described by. */
function blsDescribed(string $html, string $model): string
{
    expect(preg_match('/<select[^>]*wire:model[^=]*="'.preg_quote($model, '/').'"[^>]*>/', $html, $control))->toBe(1)
        ->and(preg_match('/aria-describedby="([^"]+)"/', $control[0], $ids))->toBe(1);
    $text = '';
    foreach (explode(' ', $ids[1]) as $id) {
        preg_match('/<(\w+)[^>]*id="'.preg_quote($id, '/').'"[^>]*>(.*?)<\/\1>/s', $html, $node);
        $text .= strip_tags($node[2] ?? '');
    }

    return $text;
}

const BLS_SCROLL = ['autoplay', 'arrows', 'advance', 'loop'];

it('says a list on «Tự động» slides, with the real numbers and the four settings', function (): void {
    $rows = blsRows('partners', ['layout' => 'auto', 'logos' => blsLogos(8)]);

    expect($rows['state']['label'])->toBe('Đang trượt ngang')
        ->and($rows['state']['note'])->toContain('khối có 8 mục')->toContain('còn 6 mục trở xuống')
        ->and(array_keys($rows))->toBe(['layout', 'columns', 'mobile', 'state', ...BLS_SCROLL]);
});

it('says logos that are a grid on a computer slide on a phone only', function (string $layout, int $logos): void {
    $rows = blsRows('partners', ['layout' => $layout, 'logos' => blsLogos($logos)]);

    expect($rows['state']['label'])->toBe('Chỉ trên điện thoại')
        ->and(array_keys($rows))->toBe(['layout', 'columns', 'mobile', 'state', ...BLS_SCROLL]);
})->with(['auto', 'grid'])->with([3, 4, 5]); // a phone holds two

it('says a list with one full row slides on small screens only', function (): void {
    $quotes = ['items' => array_fill(0, 4, ['quote' => 'Tốt'])];
    $still = blsRows('testimonial', ['layout' => 'auto', 'columns' => '4'] + $quotes);
    $moves = blsRows('testimonial', ['layout' => 'auto', 'columns' => '3'] + $quotes);

    expect($still['state']['label'])->toBe('Trượt khi màn nhỏ')
        ->and($still['state']['note'])->toContain('khối có 4 mục, vừa một hàng')->toContain('còn 3 mục trở xuống')
        ->and(array_keys($still))->toBe(['layout', 'columns', 'mobile', 'state', 'arrows', 'advance', 'loop'])
        ->and($moves['state']['label'])->toBe('Đang trượt ngang');
});

it('gives a grid one line and only the settings that work where a phone swipes it', function (string $type, array $props, bool $swiped, ?int $count = null): void {
    $rows = blsRows($type, $props, $count);

    expect($rows['state']['label'])->toBe('Cài đặt trượt')
        ->and($rows['state']['options'])->toBe([])
        ->and(str_contains($rows['state']['note'], 'vuốt ngang'))->toBe($swiped)
        ->and($rows['state']['note'])->not->toContain('mũi tên')
        ->and(array_values(array_intersect(array_keys($rows), BLS_SCROLL)))->toBe($swiped ? ['arrows', 'loop'] : []);
})->with([
    'two logos' => ['partners', ['layout' => 'auto', 'logos' => blsLogos(2)], false],
    'logos in two columns on a phone' => ['partners', ['layout' => 'auto', 'mobile' => 'two', 'logos' => blsLogos(5)], false],
    'logos swiped on a phone' => ['partners', ['layout' => 'grid', 'mobile' => 'swipe', 'logos' => blsLogos(5)], true],
    'a team swiped on a phone' => ['team', ['layout' => 'auto', 'members' => blsLogos(3)], true],
    'a team of two' => ['team', ['layout' => 'grid', 'members' => blsLogos(2)], false],
    'a swiped team of one' => ['team', ['layout' => 'grid', 'mobile' => 'swipe', 'members' => blsLogos(1)], false],
    'fewer projects than the block may draw' => ['entry_grid', ['variant' => 'project-cards', 'layout' => 'auto', 'limit' => 9], true, 3],
    'no project yet' => ['entry_grid', ['variant' => 'project-cards', 'layout' => 'auto', 'limit' => 9], false, 0],
]);

it('says how many logos each screen shows as the page draws them', function (array $props, string $tablet, string $phone, bool $last): void {
    $note = LookRows::logoSizes($props + ['logos' => blsLogos(8)])['note'] ?? '';

    expect($note)->toContain("Máy tính bảng: {$tablet}. Điện thoại: {$phone}.")
        ->and(str_ends_with($note, 'Hàng cuối thiếu logo thì căn giữa.'))->toBe($last)
        ->and($note)->not->toMatch('/entries\.|:(auto|count|tablet|phone|last)|\s$/');
})->with([
    'a grid' => [['layout' => 'grid'], '4 logo một hàng', '2 logo đủ và một phần logo kế (để khách biết còn vuốt được), trượt ngang khi có từ 3 logo', true],
    'a grid, two columns on a phone' => [['layout' => 'grid', 'mobile' => 'two'], '4 logo một hàng', '2 logo một hàng, không trượt', true],
    'a grid, one column on a phone' => [['layout' => 'grid', 'mobile' => 'one'], '4 logo một hàng', '1 logo một hàng, không trượt', true],
    'a grid, swiped on a phone' => [['layout' => 'grid', 'mobile' => 'swipe'], '4 logo một hàng', '2 logo đủ và một phần logo kế, khách vuốt ngang', true],
    'a slider' => [['layout' => 'auto'], '3 logo trong khung, nhiều hơn thì trượt ngang', '2 logo đủ và một phần logo kế (để khách biết còn vuốt được), trượt ngang khi có từ 3 logo', false],
    'a slider, two on a phone' => [['layout' => 'slider', 'mobile' => 'two'], '3 logo trong khung, nhiều hơn thì trượt ngang', '2 logo trong khung, nhiều hơn thì trượt ngang', false],
    'a slider, one on a phone' => [['layout' => 'slider', 'mobile' => 'one'], '3 logo trong khung, nhiều hơn thì trượt ngang', '1 logo trong khung, nhiều hơn thì trượt ngang', false],
    'a grid on a computer only' => [['layout' => 'slider_small', 'mobile' => 'two'], '3 logo trong khung, nhiều hơn thì trượt ngang', '2 logo một hàng, không trượt', true],
]);

it('says how many logos «Tự động» sets side by side on a computer, and on a tablet, by how many there are', function (array $props, int $logos, string $auto, string $tablet): void {
    expect(LookRows::logoSizes($props + ['logos' => blsLogos($logos)])['note'] ?? '')->toContain("(Tự động = {$auto}). Máy tính bảng: {$tablet}");
})->with([
    'five in a grid' => [['layout' => 'grid'], 5, '5', '3 logo một hàng'],
    'eight in a grid of three columns' => [['layout' => 'grid', 'columns' => '3'], 8, '4', '3 logo một hàng'],
    'eight that slide' => [['layout' => 'auto'], 8, '6', '3 logo trong khung'],
]);

it('says no logo sizes for a list saved before the settings', function (): void {
    expect(LookRows::logoSizes(['logos' => blsLogos(8)]))->toBeNull();
});

it('has the words of every state of a list in every language, and names the panel’s tab as it is written', function (string $lang): void {
    app()->setLocale($lang);
    $notes = [];
    foreach (['auto', 'grid', 'slider', 'slider_small'] as $layout) {
        foreach (['auto', 'swipe', 'two', 'one'] as $mobile) {
            foreach ([1, 2, 5, 8] as $n) {
                $props = ['layout' => $layout, 'mobile' => $mobile, 'columns' => '4'];
                $notes[] = LookRows::logoSizes($props + ['logos' => blsLogos($n)])['note'] ?? '';
                foreach (['partners' => 'logos', 'team' => 'members'] as $type => $list) {
                    $state = blsRows($type, $props + [$list => blsLogos($n)])['state'] ?? ['label' => '', 'note' => ''];
                    array_push($notes, $state['label'], $state['note']);
                }
            }
        }
    }
    $quotes = blsRows('testimonial', ['layout' => 'auto', 'columns' => '4', 'items' => array_fill(0, 4, ['quote' => 'Tốt'])])['state'];

    expect(implode(' ', [...$notes, $quotes['label'], $quotes['note']]))->not->toMatch('/entries\.|:(auto|count|fit|tablet|phone|last)/')
        ->and(__('entries.pb.ie_off'))->toContain((string) __('entries.pb.tab_content'));
})->with(['vi', 'en', 'ja', 'zh']);

it('says nothing about a chosen slider or a block saved before the settings', function (array $props): void {
    expect(blsRows('partners', $props + ['logos' => blsLogos(8)]))->not->toHaveKey('state');
})->with([[['layout' => 'slider']], [['layout' => 'slider_small']], [[]]]);

it('counts the posts and products the page draws, up to the limit', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = StorefrontCards::category('Tin', 'tin');
        foreach (range(1, 3) as $i) {
            StorefrontCards::post($category, "Bài {$i}", "bai-{$i}");
        }
        $draft = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $draft->translations()->create(['locale' => 'vi', 'title' => 'Bài nháp', 'slug' => 'bai-nhap', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $draft->assignCategories([$category->id]);
        foreach (['published', 'published', 'draft'] as $i => $status) {
            $product = Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now()->subMinute() : null]);
            $product->translations()->create(['locale' => 'vi', 'name' => "Hàng {$i}", 'slug' => "hang-{$i}"]);
            SiteRoute::query()->create(['locale' => 'vi', 'path' => "/hang-{$i}", 'product_id' => $product->id]);
        }

        $count = app(ListCount::class);
        $posts = ['taxonomy_slug' => 'tin', 'variant' => 'project-cards', 'layout' => 'auto'];
        expect($count->of('entry_grid', $posts + ['limit' => 10], 'vi'))->toBe(3)
            ->and($count->of('entry_grid', $posts + ['limit' => 2], 'vi'))->toBe(2)
            ->and($count->of('entry_grid', ['taxonomy_key' => $category->ulid, 'limit' => 10], 'vi'))->toBe(3)
            ->and($count->of('entry_grid', ['layout' => 'auto'], 'vi'))->toBe(0)
            ->and($count->of('product_grid', ['source' => 'latest', 'limit' => 10], 'vi'))->toBe(2)
            ->and($count->of('product_grid', ['source' => 'latest', 'limit' => 1], 'vi'))->toBe(1)
            ->and($count->of('partners', ['logos' => [...blsLogos(2), ['name' => '']]], 'vi'))->toBe(2);
    });
});

it('reads the posts and the products of the same source once, however many grids the page has', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = StorefrontCards::category('Dự án', 'du-an');
        StorefrontCards::post($category, 'Cầu', 'cau');
        StorefrontCards::product('Bu lông', 'bu-long');
        $posts = ['variant' => 'project-cards', 'layout' => 'auto', 'limit' => 6, 'taxonomy_key' => $category->ulid];
        $products = ['source' => 'latest', 'layout' => 'auto', 'limit' => 6];
        $blocks = [];
        foreach (range(1, 4) as $n) {
            $blocks[] = ['type' => 'entry_grid', 'props' => ['heading' => "Dự án {$n}"] + $posts];
            $blocks[] = ['type' => 'product_grid', 'props' => ['heading' => "Sản phẩm {$n}"] + $products];
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $html = blsOpen($blocks);
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $ids = fn (string $table): int => count(array_filter($log, static fn (string $sql): bool => str_starts_with($sql, "select \"{$table}\".\"id\" from \"{$table}\"") && str_ends_with($sql, 'limit 6')));

        expect(substr_count($html, 'Cài đặt trượt'))->toBeGreaterThanOrEqual(8)
            ->and([$ids('entries'), $ids('products')])->toBe([1, 1]);
    });
});

it('counts the branches without looking up their pictures', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $picture = StorefrontCards::media('nha-may');
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'footer', 'value' => ['factories' => [
            ['title' => ['vi' => 'Nhà máy 1'], 'image_media_id' => $picture->id], ['title' => ['vi' => 'Nhà máy 2']],
        ]]]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $count = app(ListCount::class)->of('branches', ['layout' => 'auto'], 'vi');
        $log = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        expect($count)->toBe(2)->and($log)->not->toContain('"media"')
            ->and(app(BranchMap::class)->cards('vi'))->toHaveCount(2);
    });
});

it('reads the count only when a row needs it', function (): void {
    $schema = app(ComponentRegistry::class)->schemaFor('team');
    $never = static function (): int {
        throw new LogicException('counted');
    };

    expect(LookRows::display('team', $schema, ['layout' => 'slider', 'members' => []], false, $never))->not->toBe([])
        ->and(LookRows::display('team', $schema, ['members' => []], false, $never))->not->toBe([]);
});

it('draws partner logos in the block’s columns, three on a tablet, two and a part of the next on a phone, the last row centred', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-rail.css'));

    expect($css)->not->toContain('grid-template-columns: repeat(5')
        ->not->toContain('grid-template-columns: repeat(4')
        ->toContain('.partners .sf-rail__list { --sf-c: 3; }')
        ->toMatch('/\.partners \.sf-rail__list--m-slider,\s*\.partners \.sf-rail__list--m-swipe \{ --sf-c: 2\.3; \}/')
        ->and(preg_match('/\.partners \.sf-rail__list--(grid|slider_small) \{[^}]*display: grid/', $css))->toBe(0);
});

it('keeps the two messages about typing on the page until they are closed', function (): void {
    $html = Blade::render('<x-bs-admin::toast state="toast" dismiss="toastOff" />');

    expect($html)->toContain("s.tone !== 'error' && ! s.sticky");
});

it('gives a warning its own icon, and a warning about errors the error’s, one icon each', function (): void {
    $kept = Blade::render('<x-bs-admin::toast state="toast" dismiss="toastOff" />');
    $plain = Blade::render('<x-bs-admin::toast message="Còn 2 mục" tone="warn" dismiss="toastOff" />');
    $path = fn (string $icon): string => (string) preg_replace('/.*? d="([^"]+)".*/s', '$1', Blade::render('<x-bs-admin::icon name="'.$icon.'" />'));

    expect($kept)->toMatch('/x-show="s\\.tone === \'warn\' && ! s\\.fault">\\s*<svg[^>]*>.*?'.preg_quote($path('ri-alert'), '/').'/s')
        ->toMatch('/x-show="s\\.tone === \'error\' \\|\\| \\(s\\.tone === \'warn\' && s\\.fault\\)">\\s*<svg[^>]*>.*?'.preg_quote($path('ri-error-warning'), '/').'/s')
        ->toContain("! ['error', 'info', 'warn'].includes(s.tone)")
        ->and($plain)->toContain($path('ri-alert'))->not->toContain($path('ri-check'));
});

it('says on a hidden block’s row that visitors do not get it', function (): void {
    $rows = fn (bool $disabled): string => view('admin::livewire.entries.partials.block-rows', [
        'blocks' => [['type' => 'cta', 'props' => []] + ($disabled ? ['disabled' => true] : [])],
        'kinds' => [], 'schemas' => [], 'looks' => [], 'blockImageUrls' => [], 'openBlock' => null, 'rowButton' => '', 'askDelete' => fn (): string => 'ask()',
        'error' => '', 'errors' => new ViewErrorBag, 'localeLabel' => 'Tiếng Việt', 'unit' => 'Trang', 'opensBuilder' => true,
    ])->render();

    expect($rows(true))->toContain('data-block-hidden')->toContain('border-dashed')->toContain('Đã ẩn — khách không thấy khối này')
        ->and($rows(false))->not->toContain('data-block-hidden')->not->toContain('Đã ẩn');
});

it('tells the source control of a grid what that source puts in it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $html = blsOpen([
            ['type' => 'product_grid', 'props' => ['source' => 'latest', 'layout' => 'auto']],
            ['type' => 'entry_grid', 'props' => ['variant' => 'project-cards', 'layout' => 'auto']],
            ['type' => 'product_grid', 'props' => ['source' => 'latest', 'sort' => 'oldest', 'layout' => 'auto']],
            ['type' => 'product_grid', 'props' => ['source' => 'category', 'sort' => 'oldest', 'layout' => 'auto']],
            ['type' => 'product_grid', 'props' => ['source' => 'category', 'sort' => 'newest', 'layout' => 'auto']],
        ]);

        expect(blsDescribed($html, 'blocks.0.props.source'))->toContain(__('entries.pb.src_hint_latest'))
            // an article grid says what it shows once, under the two sources
            ->and(substr_count($html, e(__('entries.pb.src_hint_posts_category'))))->toBe(1)
            // the site's products sorted oldest first are not its newest ones
            ->and(blsDescribed($html, 'blocks.2.props.source'))->toContain('cũ nhất trước')->not->toContain('mới thêm gần nhất')
            ->and(blsDescribed($html, 'blocks.3.props.source'))->toContain('trong danh mục chọn bên dưới, cũ nhất trước')->not->toContain('sẽ tự hiện')
            ->and(blsDescribed($html, 'blocks.4.props.source'))->toContain(__('entries.pb.src_hint_category'))
            // the order is sent at once: the sentence above it follows
            ->and($html)->toContain('wire:model.live="blocks.0.props.sort"');
    });
});

it('gives the open builder the logo sizes and the short hidden mark', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $html = blsOpen([['type' => 'partners', 'props' => ['layout' => 'auto', 'logos' => blsLogos(8)]]]);

        expect($html)->toContain(LookRows::logoSizes(['layout' => 'auto', 'logos' => blsLogos(8)])['note'])
            ->toContain('Đang trượt ngang')
            ->toContain('data-pb-say-short="'.__('entries.pb.hidden_short').'"');
    });
});

it('says a hidden shared block still shows on the other pages', function (): void {
    $ulid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    $html = view('admin::livewire.entries.partials.block-rows', [
        'blocks' => [['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $ulid], 'disabled' => true]],
        'refs' => [$ulid => ['name' => 'Chân trang chung', 'draft' => false, 'href' => null, 'loc' => null]],
        'kinds' => [], 'schemas' => [], 'looks' => [], 'blockImageUrls' => [], 'openBlock' => null, 'rowButton' => '', 'askDelete' => fn (): string => 'ask()',
        'error' => '', 'errors' => new ViewErrorBag, 'localeLabel' => 'Tiếng Việt', 'unit' => 'Trang', 'opensBuilder' => true,
    ])->render();

    expect($html)->toContain('data-block-hidden')->toContain('Khối dùng chung vẫn hiện ở các trang khác.');
});
