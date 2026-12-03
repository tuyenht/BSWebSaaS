<?php

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Support\UntranslatedTextTranslator;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Tạo bản từ bản nguồn» (owner, 03/12/2026): a language version of a block-built page is made from
 * the source version. The layout is copied one to one (same blocks, same order, same look, same
 * references by fixed key); only the text goes through the translator (one batched call), and what it
 * leaves is kept in the source language and counted. A legacy article grid that names its category by
 * slug gets the category's key, read in the SOURCE language. The report says which categories have a
 * name in the target language and which do not (their grid draws empty there). Fill-only: a target
 * that already holds blocks or prose is refused, never overwritten.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        ['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

const BLT_PAGE = '01JBLT0PAGE0000000000000AA';
const BLT_PROD_A = '01JBLT0PR0DA000000000000AA';
const BLT_PROD_B = '01JBLT0PR0DB000000000000AA';
const BLT_SHARED = '01JBLT0SHARED00000000000AA';
const BLT_ULID = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/';

/** A category of the current site with a VI name and, when given, an EN name. */
function bltCategory(string $vi, string $viSlug, ?string $en = null, string $vocabulary = 'post_cat'): Taxonomy
{
    $cat = Taxonomy::query()->create(['vocabulary' => $vocabulary, 'position' => 1]);
    $cat->translations()->create(['locale' => 'vi', 'name' => $vi, 'slug' => $viSlug]);
    if ($en !== null) {
        $cat->translations()->create(['locale' => 'en', 'name' => $en, 'slug' => Str::slug($en)]);
    }

    return $cat->fresh() ?? $cat;
}

/** A translator that writes «[en] …» for every text but the ones it is told to leave, and records its calls. */
function bltFakeTranslator(array $leave = []): object
{
    $fake = new class($leave) implements TextTranslator
    {
        /** @var list<array{texts: list<string>, from: string, to: string}> */
        public array $calls = [];

        /** @param list<string> $leave */
        public function __construct(private array $leave) {}

        public function translate(array $texts, string $from, string $to): array
        {
            $this->calls[] = ['texts' => $texts, 'from' => $from, 'to' => $to];

            return array_map(fn (string $text): ?string => in_array($text, $this->leave, true) ? null : "[{$to}] {$text}", $texts);
        }
    };
    app()->instance(TextTranslator::class, $fake);

    return $fake;
}

/** A VI page body of every kind the brief names: hero, article grid, product grid, call to action, a list block, a shared block, prose. */
function bltBody(string $catKey, string $prodCatKey): array
{
    return ['blocks' => [
        ['type' => 'hero', 'props' => [
            'heading' => 'Chào mừng', 'subheading' => 'Giải pháp cho bạn', 'image_url' => 42,
            'cta_label' => 'Liên hệ', 'cta_url' => '', 'cta_url_do' => ['k' => 'page', 'page' => BLT_PAGE],
            'scheme' => 'dark', 'anchor_id' => 'gioi-thieu', 'spacing_top' => 'lg',
        ]],
        ['type' => 'entry_grid', 'props' => [
            'heading' => 'Tin tức mới', 'taxonomy_key' => $catKey, 'limit' => 3, 'variant' => 'news-cards', 'tabs' => 'off',
            'view_all_label' => 'Xem tất cả', 'view_all_url' => '/tin-tuc',
        ]],
        ['type' => 'product_grid', 'props' => [
            'heading' => 'Sản phẩm', 'taxonomy_key' => $prodCatKey, 'product_keys' => [BLT_PROD_A, BLT_PROD_B],
            'limit' => 4, 'variant' => 'overlay', 'source' => 'latest',
        ]],
        ['type' => 'cta', 'props' => [
            'heading' => 'Bắt đầu ngay', 'text' => 'Gọi cho chúng tôi', 'button_label' => 'Gọi',
            'button_url_do' => ['k' => 'url', 'url' => 'https://example.test/a', 'blank' => true], 'variant' => 'card',
        ]],
        ['type' => 'features', 'props' => [
            'heading' => 'Dịch vụ', 'variant' => 'icon-cards',
            'items' => [
                ['title' => 'Thiết kế', 'text' => 'Đẹp và nhanh', 'icon' => 'pen'],
                ['title' => 'Vận hành', 'text' => '', 'icon' => 'gear', 'url_do' => ['k' => 'anchor', 'anchor' => 'gioi-thieu']],
            ],
        ]],
        ['type' => 'reusable_ref', 'props' => ['block' => BLT_SHARED]],
        ['type' => 'richtext_html', 'props' => ['html' => '<p>Đoạn <strong>văn</strong></p>']],
    ]];
}

it('copies the layout one to one: same blocks, order, look and references; fresh ids that name their source', function (): void {
    bltFakeTranslator();

    app(Tenancy::class)->enter(1, function (): void {
        $cat = bltCategory('Tin tức', 'tin-tuc', 'News');
        $prodCat = bltCategory('Đồ gỗ', 'do-go', 'Furniture', 'product_cat');
        $source = bltBody((string) $cat->ulid, (string) $prodCat->ulid);
        $source['blocks'][0]['id'] = 'hero-1';

        $out = app(BlockLayoutTranslation::class)->build($source, 'vi', 'en');
        $blocks = $out['body']['blocks'];

        expect(array_column($blocks, 'type'))->toBe(array_column($source['blocks'], 'type'));

        // every prop that is not text is the source's, as it was
        $hero = $blocks[0]['props'];
        expect($hero)->toMatchArray([
            'image_url' => 42, 'cta_url' => '', 'cta_url_do' => ['k' => 'page', 'page' => BLT_PAGE],
            'scheme' => 'dark', 'anchor_id' => 'gioi-thieu', 'spacing_top' => 'lg',
            'heading' => '[en] Chào mừng', 'subheading' => '[en] Giải pháp cho bạn', 'cta_label' => '[en] Liên hệ',
        ]);
        expect($blocks[1]['props'])->toMatchArray([
            'taxonomy_key' => $cat->ulid, 'limit' => 3, 'variant' => 'news-cards', 'tabs' => 'off', 'view_all_url' => '/tin-tuc',
            'heading' => '[en] Tin tức mới', 'view_all_label' => '[en] Xem tất cả',
        ]);
        expect($blocks[2]['props'])->toMatchArray([
            'taxonomy_key' => $prodCat->ulid, 'product_keys' => [BLT_PROD_A, BLT_PROD_B], 'limit' => 4, 'variant' => 'overlay', 'source' => 'latest',
        ]);
        expect($blocks[3]['props']['button_url_do'])->toBe(['k' => 'url', 'url' => 'https://example.test/a', 'blank' => true])
            ->and($blocks[3]['props']['variant'])->toBe('card');
        // list items: text translated, the icon key and the button kept; an empty text stays empty
        expect($blocks[4]['props']['items'])->toBe([
            ['title' => '[en] Thiết kế', 'text' => '[en] Đẹp và nhanh', 'icon' => 'pen'],
            ['title' => '[en] Vận hành', 'text' => '', 'icon' => 'gear', 'url_do' => ['k' => 'anchor', 'anchor' => 'gioi-thieu']],
        ]);
        expect($blocks[5]['props'])->toBe(['block' => BLT_SHARED])
            ->and($blocks[6]['props']['html'])->toBe('[en] <p>Đoạn <strong>văn</strong></p>');

        // fresh ids, each naming its source block; a source block with no id is given one, returned with the source
        $ids = array_column($blocks, 'id');
        expect(array_unique($ids))->toHaveCount(count($blocks));
        foreach ($blocks as $i => $block) {
            expect($block['id'])->toMatch(BLT_ULID)
                ->and($block['src'])->toBe($out['source']['blocks'][$i]['id'])
                ->and($block['src'])->not->toBe($block['id']);
        }
        expect($out['source']['blocks'][0]['id'])->toBe('hero-1')
            ->and($out['source']['blocks'][1]['id'])->toMatch(BLT_ULID)
            // the source is otherwise untouched
            ->and(array_map(fn (array $b): array => array_diff_key($b, ['id' => 1]), $out['source']['blocks']))
            ->toBe(array_map(fn (array $b): array => array_diff_key($b, ['id' => 1]), $source['blocks']));

        expect($out['report'])->toMatchArray(['blocks' => 7, 'translated' => 14, 'left' => 0, 'refs' => 4, 'unresolved' => []]);
    });
});

it('sends all text in one batched call, each text once, from the source to the target language', function (): void {
    $fake = bltFakeTranslator();

    app(Tenancy::class)->enter(1, function () use ($fake): void {
        $body = ['blocks' => [
            ['type' => 'cta', 'props' => ['heading' => 'Liên hệ', 'button_label' => 'Liên hệ', 'text' => '  ']],
            ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Giá?', 'a' => 'Liên hệ']]]],
        ]];

        $out = app(BlockLayoutTranslation::class)->build($body, 'vi', 'en');

        expect($fake->calls)->toHaveCount(1)
            ->and($fake->calls[0])->toBe(['texts' => ['Liên hệ', 'Hỏi đáp', 'Giá?'], 'from' => 'vi', 'to' => 'en'])
            ->and($out['body']['blocks'][0]['props'])->toMatchArray(['heading' => '[en] Liên hệ', 'button_label' => '[en] Liên hệ', 'text' => '  '])
            ->and($out['body']['blocks'][1]['props']['items'][0])->toBe(['q' => '[en] Giá?', 'a' => '[en] Liên hệ'])
            ->and($out['report'])->toMatchArray(['translated' => 5, 'left' => 0]);
    });
});

it('keeps the source text and counts it as left where the translator gives nothing', function (): void {
    bltFakeTranslator(leave: ['Gọi cho chúng tôi']);

    app(Tenancy::class)->enter(1, function (): void {
        $body = ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Bắt đầu', 'text' => 'Gọi cho chúng tôi']]]];

        $out = app(BlockLayoutTranslation::class)->build($body, 'vi', 'en');

        expect($out['body']['blocks'][0]['props'])->toMatchArray(['heading' => '[en] Bắt đầu', 'text' => 'Gọi cho chúng tôi'])
            ->and($out['report'])->toMatchArray(['translated' => 1, 'left' => 1]);
    });
});

it('binds a default translator that translates nothing: every text kept in the source language and counted as left', function (): void {
    expect(app(TextTranslator::class))->toBeInstanceOf(UntranslatedTextTranslator::class)
        ->and(app(TextTranslator::class)->translate(['a', 'b'], 'vi', 'en'))->toBe([null, null]);

    app(Tenancy::class)->enter(1, function (): void {
        $cat = bltCategory('Tin tức', 'tin-tuc', 'News');
        $prodCat = bltCategory('Đồ gỗ', 'do-go', null, 'product_cat');
        $source = bltBody((string) $cat->ulid, (string) $prodCat->ulid);

        $out = app(BlockLayoutTranslation::class)->build($source, 'vi', 'en');

        foreach ($out['body']['blocks'] as $i => $block) {
            expect($block['props'])->toBe($source['blocks'][$i]['props']);
        }
        expect($out['report'])->toMatchArray(['blocks' => 7, 'translated' => 0, 'left' => 14]);
    });
});

it('reports which categories have a name in the target language and which will draw empty there', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = bltCategory('Tin tức', 'tin-tuc', 'News');
        $projects = bltCategory('Dự án', 'du-an');
        $body = ['blocks' => [
            ['type' => 'entry_grid', 'props' => ['heading' => 'A', 'taxonomy_key' => $news->ulid]],
            ['type' => 'entry_grid', 'props' => ['heading' => 'B', 'taxonomy_key' => strtolower((string) $projects->ulid)]],
            // the same category twice is reported once
            ['type' => 'entry_grid', 'props' => ['heading' => 'C', 'taxonomy_key' => $news->ulid]],
        ]];

        $report = app(BlockLayoutTranslation::class)->build($body, 'vi', 'en')['report'];

        expect($report['cats'])->toBe([['Tin tức', 'News']])
            ->and($report['catMiss'])->toBe(['Dự án']);
    });
});

it('gives a legacy slug grid its category key, read in the source language; an unknown slug is left and reported', function (): void {
    bltFakeTranslator();

    app(Tenancy::class)->enter(1, function (): void {
        $news = bltCategory('Tin tức', 'tin-tuc', 'News');
        $body = ['blocks' => [
            ['type' => 'entry_grid', 'props' => ['heading' => 'A', 'taxonomy_slug' => 'tin-tuc']],
            ['type' => 'entry_grid', 'props' => ['heading' => 'B', 'taxonomy_slug' => 'khong-co']],
            // the target language's slug is not the source's: not resolved
            ['type' => 'entry_grid', 'props' => ['heading' => 'C', 'taxonomy_slug' => 'news']],
        ]];

        $out = app(BlockLayoutTranslation::class)->build($body, 'vi', 'en');
        $blocks = $out['body']['blocks'];

        expect($blocks[0]['props'])->toBe(['heading' => '[en] A', 'taxonomy_key' => $news->ulid])
            // the slug is an address, never sent to the translator
            ->and($blocks[1]['props'])->toBe(['heading' => '[en] B', 'taxonomy_slug' => 'khong-co'])
            ->and($blocks[2]['props'])->toBe(['heading' => '[en] C', 'taxonomy_slug' => 'news'])
            ->and($out['report']['unresolved'])->toBe(['khong-co', 'news'])
            ->and($out['report']['cats'])->toBe([['Tin tức', 'News']])
            ->and($out['report']['translated'])->toBe(3);
    });
});

it('never resolves another site\'s category, by key or by slug (RLS)', function (): void {
    $keyOfB = app(Tenancy::class)->enter(2, fn (): ?string => bltCategory('Bí mật B', 'bi-mat-b', 'Secret B')->ulid);
    expect($keyOfB)->toBeString();

    app(Tenancy::class)->enter(1, function () use ($keyOfB): void {
        $body = ['blocks' => [
            ['type' => 'entry_grid', 'props' => ['heading' => 'A', 'taxonomy_key' => $keyOfB]],
            ['type' => 'entry_grid', 'props' => ['heading' => 'B', 'taxonomy_slug' => 'bi-mat-b']],
        ]];

        $out = app(BlockLayoutTranslation::class)->build($body, 'vi', 'en');

        expect($out['report']['cats'])->toBe([])
            ->and($out['report']['catMiss'])->toBe([$keyOfB])
            ->and($out['report']['unresolved'])->toBe(['bi-mat-b'])
            ->and($out['body']['blocks'][1]['props'])->not->toHaveKey('taxonomy_key')
            ->and(json_encode($out))->not->toContain('Bí mật')->not->toContain('Secret');
    });
});

it('reads the same number of queries for 3 blocks as for 30', function (): void {
    $fake = bltFakeTranslator();

    app(Tenancy::class)->enter(1, function () use ($fake): void {
        $cats = [];
        foreach (range(1, 10) as $i) {
            $cats[] = bltCategory("Mục {$i}", "muc-{$i}", $i % 2 === 0 ? "Section {$i}" : null);
        }
        $body = function (int $n) use ($cats): array {
            $blocks = [];
            foreach (range(0, $n - 1) as $i) {
                $cat = $cats[$i % 10];
                $blocks[] = match ($i % 3) {
                    0 => ['type' => 'entry_grid', 'props' => ['heading' => "Lưới {$i}", 'taxonomy_key' => $cat->ulid]],
                    1 => ['type' => 'entry_grid', 'props' => ['heading' => "Cũ {$i}", 'taxonomy_slug' => 'muc-'.(($i % 10) + 1)]],
                    default => ['type' => 'features', 'props' => ['heading' => "Khối {$i}", 'items' => [['title' => "Mục {$i}", 'text' => 'x']]]],
                };
            }

            return ['blocks' => $blocks];
        };
        $service = app(BlockLayoutTranslation::class);
        $service->build($body(3), 'vi', 'en'); // warm up

        $few = countQueries(fn () => $service->build($body(3), 'vi', 'en'));
        $many = countQueries(fn () => $service->build($body(30), 'vi', 'en'));

        expect($many)->toBe($few)
            ->and($few)->toBeLessThanOrEqual(2)
            ->and($fake->calls)->toHaveCount(3);
    });
});

it('refuses to fill a target that already holds blocks or prose, and allows an empty one', function (mixed $target, ?string $reason): void {
    expect(BlockLayoutTranslation::refusal($target))->toBe($reason);
})->with([
    'no body' => [null, null],
    'no blocks' => [['blocks' => []], null],
    'blank prose' => [['blocks' => [['type' => 'richtext_html', 'props' => ['html' => "<p>&nbsp; </p>\n"]]]], null],
    'prose' => [['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Xin chào</p>']]]], 'prose'],
    'prose with only a picture' => [['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '<p><img data-media-id="3"></p>']]]], 'prose'],
    'blocks' => [['blocks' => [['type' => 'hero', 'props' => ['heading' => '']]]], 'blocks'],
    'prose and blocks' => [['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '']], ['type' => 'cta', 'props' => []]]], 'blocks'],
]);

it('builds nothing from an empty source', function (): void {
    $fake = bltFakeTranslator();

    app(Tenancy::class)->enter(1, function () use ($fake): void {
        $out = app(BlockLayoutTranslation::class)->build(['blocks' => []], 'vi', 'en');

        expect($out['body'])->toBe(['blocks' => []])
            ->and($out['report'])->toBe(['blocks' => 0, 'translated' => 0, 'left' => 0, 'cats' => [], 'catMiss' => [], 'refs' => 0, 'unresolved' => []])
            ->and($fake->calls)->toBe([]);
    });
});
