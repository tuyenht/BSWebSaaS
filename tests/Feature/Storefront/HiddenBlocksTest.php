<?php

use App\Modules\Admin\Support\Entries\EntrySeoSource;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Queries\PageAnchors;
use App\Modules\Cms\Support\AnchorHost;
use App\Modules\Cms\Support\ReusableBlockExpander;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Support\JobPosting;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Rendering\BlockRenderer;
use App\Modules\Theme\Rendering\PageRenderer;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * A block hidden from visitors («Ẩn / hiện với khách») reaches no visitor by any road: not in a page or
 * a post, a shared block, the blocks around a post, a list or a product, a menu panel, the structured
 * data, the reading for AI tools, the description, a link's place on the page, or the pages a form is
 * shown on. What leads a page is chosen among what is shown.
 */

const HBS_SECRET = 'Chữ đang ẩn với khách';

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

function hbsFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
}

/** The page at $path as a visitor gets it (200). */
function hbsGet(string $path, string $host = 'mau.platform.test'): string
{
    hbsFresh();

    return (string) test()->get("http://{$host}{$path}")->assertOk()->getContent();
}

/** @return array<string, mixed> */
function hbsCta(string $heading, bool $hidden = false, array $props = []): array
{
    return ['type' => 'cta', 'props' => ['heading' => $heading] + $props] + ($hidden ? ['disabled' => true] : []);
}

function hbsShared(string $key, array $blocks): ContentBlock
{
    $block = ContentBlock::query()->create(['key' => $key, 'name' => 'Khối '.$key, 'region' => 'inline', 'status' => 'published']);
    ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => $blocks]]);

    return $block;
}

/** @return array<string, mixed> */
function hbsRef(ContentBlock $block, bool $hidden = false): array
{
    return ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $block->ulid]] + ($hidden ? ['disabled' => true] : []);
}

it('leaves a hidden block out of a page, in the page, its description and its reading for AI tools', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, fn () => StorefrontCards::page('/gioi-thieu', 'Giới thiệu', [
        ['type' => 'richtext', 'props' => ['paragraphs' => [HBS_SECRET]], 'disabled' => true],
        ['type' => 'richtext', 'props' => ['paragraphs' => ['Xưởng cơ khí chính xác từ năm 2010.']]],
        hbsCta(HBS_SECRET, true),
    ]));

    $html = hbsGet('/gioi-thieu');
    expect($html)->toContain('Xưởng cơ khí chính xác từ năm 2010.')->not->toContain(HBS_SECRET)->not->toContain('data-pb-');
    // the stored mark itself is not printed (the cookie notice around the page has a disabled switch of its own)
    expect(preg_match('~<main\b.*</main>~s', $html, $main))->toBe(1)->and($main[0])->not->toContain('disabled');
    preg_match('/<meta name="description" content="([^"]*)"/', $html, $description);
    expect($description[1] ?? '')->toContain('Xưởng cơ khí');

    foreach (['markdown', 'llms'] as $format) {
        expect(hbsGet('/gioi-thieu?format='.$format))->toContain('Giới thiệu')->not->toContain(HBS_SECRET);
    }
});

it('leaves a hidden block out of a post', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $post = StorefrontCards::post(StorefrontCards::news(), 'Bài đang đọc', 'bai-dang-doc');
        $post->translations()->update(['body' => json_encode(['blocks' => [hbsCta('Báo giá nhanh'), hbsCta(HBS_SECRET, true)]])]);
    });

    expect(hbsGet('/tin-tuc/bai-dang-doc'))->toContain('Báo giá nhanh')->not->toContain(HBS_SECRET);
});

it('reads a page whose blocks are all hidden as an empty page, not a fault', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        StorefrontCards::page('/trong', 'Trang trống', []);
        StorefrontCards::page('/an-het', 'Trang trống', [hbsCta(HBS_SECRET, true), hbsCta(HBS_SECRET, true)]);
    });
    $main = static fn (string $html): string => preg_match('~<main\b.*</main>~s', $html, $m) === 1 ? (string) preg_replace('~/_view/[0-9A-Z]{26}~', '/_view/{entry}', $m[0]) : '';

    $empty = $main(hbsGet('/trong'));
    expect($empty)->not->toBe('')
        ->and(str_replace('/an-het', '/trong', $main(hbsGet('/an-het'))))->toBe($empty);
});

it('chooses the first heading and the picture that loads first among the blocks shown', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $a = StorefrontCards::media('anh-an');
        $b = StorefrontCards::media('anh-hien');
        $band = static fn (string $title, int $photo): array => ['type' => 'page_header', 'props' => ['title' => $title, 'image_url' => $photo]];
        StorefrontCards::page('/dau-trang', 'Đầu trang', [$band(HBS_SECRET, $a->id) + ['disabled' => true], $band('Tiêu đề khách thấy', $b->id)]);
        StorefrontCards::page('/khong-an', 'Đầu trang', [$band('Tiêu đề khách thấy', $b->id)]);
    });
    $body = static fn (string $html): string => preg_match('~<main\b.*</main>~s', $html, $m) === 1 ? (string) preg_replace('~/_view/[0-9A-Z]{26}~', '', $m[0]) : '';

    $html = hbsGet('/dau-trang');
    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toMatch('~<h1[^>]*>\s*Tiêu đề khách thấy~u')->toContain('fetchpriority="high"')
        ->not->toContain('anh-an')
        // the page is exactly the page without the hidden block
        ->and($body($html))->toBe($body(hbsGet('/khong-an')));
});

it('leaves out what a hidden shared block brings, and a hidden block inside a shown one', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $off = hbsShared('tat', [hbsCta(HBS_SECRET)]);
        $mixed = hbsShared('lan', [hbsCta('Phần chung khách thấy'), hbsCta(HBS_SECRET, true)]);
        StorefrontCards::page('/chung', 'Trang chung', [hbsRef($off, true), hbsRef($mixed)]);
    });

    expect(hbsGet('/chung'))->toContain('Phần chung khách thấy')->not->toContain(HBS_SECRET);
});

it('asks the database nothing for a hidden shared block', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $off = hbsShared('tat', [hbsCta('A')]);
        $body = ['blocks' => [hbsCta('Khách thấy'), hbsRef($off, true)]];
        $out = null;
        expect(countQueries(function () use ($body, &$out): void {
            $out = app(ReusableBlockExpander::class)->expand($body, [], 'vi');
        }))->toBe(0)
            ->and($out['body']['blocks'])->toBe([hbsCta('Khách thấy')]);
    });
});

it('leaves hidden blocks out around a post, a list and a product', function (string $slot, string $path): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function () use ($slot): void {
        StorefrontCards::post(StorefrontCards::news(), 'Bài đang đọc', 'bai-dang-doc');
        $catalog = StorefrontCards::category('Sản phẩm', 'san-pham');
        StorefrontCards::catalog($catalog);
        StorefrontCards::product('Đồ gá kiểm', 'do-ga-kiem', $catalog);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'layout_blocks'], ['value' => [
            $slot => ['vi' => ['blocks' => [hbsCta('Khối quanh trang'), hbsCta(HBS_SECRET, true)]]],
        ]]);
    });

    expect(hbsGet($path))->toContain('Khối quanh trang')->not->toContain(HBS_SECRET);
})->with([
    'the side column of a post' => ['post_aside', '/tin-tuc/bai-dang-doc'],
    'below a post' => ['after_post', '/tin-tuc/bai-dang-doc'],
    'above a list' => ['before_list', '/tin-tuc'],
    'below a list' => ['after_list', '/tin-tuc'],
    'below a product' => ['after_product', '/do-ga-kiem'],
    'before a product’s button' => ['product_before_action', '/do-ga-kiem'],
]);

it('leaves a hidden block out of a category’s own band', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $news = StorefrontCards::news();
        StorefrontCards::post($news, 'Bài đang đọc', 'bai-dang-doc');
        Taxonomy::query()->whereKey($news->id)->update(['meta' => json_encode(['layout_blocks' => ['after_list' => ['vi' => ['blocks' => [hbsCta('Dải của danh mục'), hbsCta(HBS_SECRET, true)]]]]])]);
    });

    expect(hbsGet('/tin-tuc'))->toContain('Dải của danh mục')->not->toContain(HBS_SECRET);
});

it('leaves a hidden block out of a menu panel, and a panel of hidden blocks shows nothing', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $mixed = hbsShared('bang', [hbsCta('Trong bảng menu'), hbsCta(HBS_SECRET, true)]);
        $all = hbsShared('bang-an', [hbsCta(HBS_SECRET, true)]);
        $panels = app(ReusableBlockExpander::class)->panels([$mixed->ulid, $all->ulid], 'vi');

        expect($panels)->toHaveKey($mixed->ulid)->not->toHaveKey($all->ulid)
            ->and(json_encode($panels, JSON_UNESCAPED_UNICODE))->toContain('Trong bảng menu')->not->toContain(HBS_SECRET);
    });
});

it('gives search engines no question of a hidden block', function (): void {
    $site = StorefrontCards::site();
    $faq = static fn (string $q): array => ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => $q, 'a' => 'Mười hai tháng.']]]];
    app(Tenancy::class)->enter($site, function () use ($faq): void {
        StorefrontCards::page('/hoi-dap', 'Hỏi đáp', [$faq('Bảo hành bao lâu?'), $faq(HBS_SECRET) + ['disabled' => true]]);
        StorefrontCards::page('/an-hoi-dap', 'Hỏi đáp', [hbsCta('Gọi ngay'), $faq(HBS_SECRET) + ['disabled' => true]]);
    });

    $html = hbsGet('/hoi-dap');
    $page = collect(ldNodes($html))->firstWhere('@type', 'FAQPage');
    expect(array_column($page['mainEntity'] ?? [], 'name'))->toBe(['Bảo hành bao lâu?'])
        ->and($html)->not->toContain(HBS_SECRET)
        ->and(collect(ldNodes(hbsGet('/an-hoi-dap')))->firstWhere('@type', 'FAQPage'))->toBeNull();
});

it('describes a job from the first paragraph shown', function (): void {
    $post = (new Entry)->forceFill(['type' => 'post', 'meta' => []]);
    $of = static fn (array $blocks): ?array => app(JobPosting::class)->forPost(
        $post,
        (new EntryTranslation)->forceFill(['title' => 'Thợ tiện', 'excerpt' => null, 'body' => ['blocks' => $blocks]]),
        'job', 'https://a.test/tho-tien', ['name' => 'Xưởng Mẫu', 'address_line' => '12 Đường Số 1', 'province' => 'Hà Nội'],
    )['ld'] ?? null;
    $text = static fn (string $words, bool $hidden = false): array => ['type' => 'richtext', 'props' => ['paragraphs' => [$words]]] + ($hidden ? ['disabled' => true] : []);

    expect($of([$text(HBS_SECRET, true), $text('Tuyển thợ tiện lành nghề.')])['description'] ?? null)->toBe('Tuyển thợ tiện lành nghề.')
        ->and($of([$text(HBS_SECRET, true)]))->toBeNull();
});

it('leads a link to no place a hidden block holds', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $shared = hbsShared('gia', [hbsCta('Bảng giá', false, ['anchor_id' => 'bang-gia'])]);
        $places = app(PageAnchors::class);
        $shown = [hbsCta('Liên hệ', false, ['anchor_id' => 'lien-he']), hbsRef($shared)];
        $hidden = [hbsCta('Liên hệ', true, ['anchor_id' => 'lien-he']), hbsRef($shared, true)];

        expect($places->missing(['lien-he', 'bang-gia'], $shown, 'vi', AnchorHost::page()))->toBe([])
            ->and($places->missing(['lien-he', 'bang-gia'], $hidden, 'vi', AnchorHost::page()))->toBe(['lien-he', 'bang-gia'])
            ->and($places->sharedNames(['bang-gia'], $shown, 'vi'))->toBe(['bang-gia' => 'Khối gia'])
            ->and($places->sharedNames(['bang-gia'], $hidden, 'vi'))->toBe([]);
    });
});

it('names no page for a form only a hidden block holds, on a save, for a new form and in the nightly check', function (): void {
    $site = StorefrontCards::site();
    $form = static fn (string $key): Form => Form::query()->create(['key' => $key, 'name' => ['vi' => 'Biểu mẫu '.$key], 'status' => 'active']);
    $block = static fn (string $key, bool $hidden): array => ['type' => 'form', 'props' => ['form_key' => $key]] + ($hidden ? ['disabled' => true] : []);
    $rows = static fn (): array => DB::table('form_placements as p')->join('forms as f', 'f.id', '=', 'p.form_id')->where('f.key', '<>', Form::SYSTEM_KEY)->orderBy('f.key')->pluck('f.key')->all(); // the contact page every site is made with shows the system form

    $page = app(Tenancy::class)->enter($site, function () use ($form, $block, $rows): Entry {
        $form('bao-gia');
        $form('tu-van');
        $page = StorefrontCards::page('/bieu-mau', 'Biểu mẫu', [$block('bao-gia', false), $block('tu-van', true), $block('moi-an', true), $block('moi-hien', false)]);
        expect($rows())->toBe(['bao-gia']);

        // forms made after the page names them: only the one shown gets its row
        $form('moi-an');
        $form('moi-hien');

        return $page; // their rows come from a job, once this is stored
    });
    app(Tenancy::class)->enter($site, fn () => expect($rows())->toBe(['bao-gia', 'moi-hien']));
    $this->artisan('forms:placements')->assertSuccessful();
    app(Tenancy::class)->enter($site, function () use ($page, $block, $rows): void {
        expect($rows())->toBe(['bao-gia', 'moi-hien']);

        // shown again, and the other hidden: the rows follow the save
        $page->translations()->firstOrFail()->update(['body' => ['blocks' => [$block('bao-gia', true), $block('tu-van', false)]]]);
        expect($rows())->toBe(['tu-van']);
    });
});

it('sends the AI that writes the search title and description no hidden words', function (): void {
    $source = app(EntrySeoSource::class)->read('page', 'Giới thiệu', '', [hbsCta('Xưởng cơ khí'), hbsCta(HBS_SECRET, true)]);

    expect(json_encode($source, JSON_UNESCAPED_UNICODE))->toContain('Xưởng cơ khí')->not->toContain(HBS_SECRET);
});

it('shows no hidden block in the plain «Xem trước» of an editor', function (): void {
    $this->artisan('rbac:sync')->assertSuccessful();
    $site = StorefrontCards::site();
    $user = User::factory()->create();
    $ulid = app(Tenancy::class)->enter($site, function () use ($user): string {
        grantRole($user, 'hbs-editor', ['entries.view', 'entries.edit.any']);

        return StorefrontCards::page('/xem-truoc', 'Xem trước', [hbsCta('Khách thấy'), hbsCta(HBS_SECRET, true)])->ulid;
    });
    app(TeamContext::class)->forget();
    hbsFresh();

    $html = (string) $this->actingAs($user->fresh())->get("http://mau.platform.test/admin/content/{$ulid}/preview")->assertOk()->getContent();
    expect($html)->toContain('Khách thấy')->not->toContain(HBS_SECRET)->not->toContain('data-pb-');
});

it('drops a hidden block even when a page is drawn without the step that puts shared blocks in', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $faq = ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Câu hỏi?', 'a' => 'Trả lời.']]]];
        $body = static fn (array ...$blocks): array => ['blocks' => [hbsCta('Khách thấy'), ...$blocks]];
        $hidden = $body(hbsCta(HBS_SECRET, true), $faq + ['disabled' => true]);

        expect(app(BlockRenderer::class)->render($hidden))->toBe(app(BlockRenderer::class)->render($body()))->not->toContain(HBS_SECRET)
            ->and(app(PageRenderer::class)->scriptFlags($hidden))->toBe(app(PageRenderer::class)->scriptFlags($body()));
    });
});

it('hides a block on its own website alone', function (): void {
    $a = StorefrontCards::site();
    $b = StorefrontCards::site('Xưởng Khác', 'khac.platform.test');
    foreach ([$a => true, $b => false] as $site => $hidden) {
        app(Tenancy::class)->enter($site, fn () => StorefrontCards::page('/gia', 'Bảng giá', [hbsCta('Bảng giá'), hbsCta('Giá sỉ riêng', $hidden)]));
    }

    expect(hbsGet('/gia'))->not->toContain('Giá sỉ riêng')
        ->and(hbsGet('/gia', 'khac.platform.test'))->toContain('Giá sỉ riêng')
        ->and(hbsGet('/gia'))->not->toContain('Giá sỉ riêng');
});

it('changes the page’s own tag when a block is hidden, so no kept copy is served', function (): void {
    $site = StorefrontCards::site();
    $page = app(Tenancy::class)->enter($site, fn (): Entry => StorefrontCards::page('/ban-luu', 'Bản lưu', [hbsCta('Một'), hbsCta('Hai')]));
    hbsFresh();
    $tag = $this->get('http://mau.platform.test/ban-luu')->assertOk()->headers->get('ETag');
    app(Tenancy::class)->enter($site, fn () => $page->translations()->firstOrFail()->update(['body' => ['blocks' => [hbsCta('Một'), hbsCta('Hai', true)]]]));
    hbsFresh();

    $next = $this->withHeaders(['If-None-Match' => (string) $tag])->get('http://mau.platform.test/ban-luu')->assertOk();
    expect($tag)->not->toBeNull()->and($next->headers->get('ETag'))->not->toBe($tag)->and((string) $next->getContent())->not->toContain('Hai</h');
});
