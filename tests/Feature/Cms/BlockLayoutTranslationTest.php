<?php

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\TranslationContext;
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
const BLT_ULID = '/\A[0-9a-hjkmnp-tv-z]{26}\z/'; // BlockIds::fresh, the stored block id format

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

        public function translate(array $texts, string $from, string $to, ?TranslationContext $context = null, ?AiUsageMeter $meter = null): array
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
            ->and($blocks[6]['props']['html'])->toContain('[en]')->toContain('<strong>văn</strong>');

        // fresh ids, each naming its source block; a source block with no id is given one by its place, returned with the source
        $ids = array_column($blocks, 'id');
        expect(array_unique($ids))->toHaveCount(count($blocks));
        foreach ($blocks as $i => $block) {
            expect($block['id'])->toMatch(BLT_ULID)
                ->and($block['src'])->toBe($out['source']['blocks'][$i]['id'])
                ->and($block['src'])->not->toBe($block['id']);
        }
        expect($out['source']['blocks'][0]['id'])->toBe('hero-1')
            ->and($out['source']['blocks'][1]['id'])->toBe('b2')
            // the source is otherwise untouched
            ->and(array_map(fn (array $b): array => array_diff_key($b, ['id' => 1]), $out['source']['blocks']))
            ->toBe(array_map(fn (array $b): array => array_diff_key($b, ['id' => 1]), $source['blocks']));

        expect($out['report'])->toMatchArray(['blocks' => 7, 'translated' => 14, 'left' => 0, 'refs' => 4, 'unresolved' => []]);
    });
});

it('counts and translates of a part of a column only what its kind draws', function (): void {
    bltFakeTranslator();

    app(Tenancy::class)->enter(1, function (): void {
        $out = app(BlockLayoutTranslation::class)->build(['blocks' => [['type' => 'columns', 'props' => ['items' => [
            ['kind' => 'button', 'label' => 'Xem', 'url' => '/'],
            ['kind' => 'heading', 'text' => 'Xưởng', 'label' => 'Cũ', 'url' => '/cu'],
        ]]]]], 'vi', 'en');

        expect($out['report'])->toMatchArray(['translated' => 2, 'left' => 0, 'refs' => 1])
            ->and($out['body']['blocks'][0]['props']['items'][1])->toBe(['kind' => 'heading', 'text' => '[en] Xưởng', 'label' => 'Cũ', 'url' => '/cu']);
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
            ->and($out['report'])->toBe(['blocks' => 0, 'translated' => 0, 'left' => 0, 'cats' => [], 'catMiss' => [], 'refs' => 0, 'unresolved' => [], 'unknown' => []])
            ->and($fake->calls)->toBe([]);
    });
});

/*
 * The same core serves «xuất văn bản → dịch ở công cụ AI bên ngoài → dán lại»: the text as an ordered
 * list of segments, each addressed by `<source block id>.<prop path>`, and the translations applied
 * back by those ids. The one-shot path is segments() → TextTranslator → applyTranslations().
 */

it('lists the text as ordered segments addressed by block id and prop path, never a database id', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $body = ['blocks' => [
            ['id' => 'b7', 'type' => 'hero', 'props' => ['heading' => 'Chào', 'subheading' => '', 'cta_label' => 'Gọi', 'anchor_id' => 'mo-dau', 'image_url' => 42]],
            ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'A?', 'a' => 'Có'], ['q' => 'B?', 'a' => '']]]],
            ['type' => 'richtext', 'props' => ['paragraphs' => ['Một', '  ', 'Ba']]],
            ['id' => 'b2', 'type' => 'richtext_html', 'props' => ['html' => '<p>Văn</p>']],
            ['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'taxonomy_slug' => 'tin-tuc']],
        ]];

        $segments = app(BlockLayoutTranslation::class)->segments($body);

        // a block with no id is addressed by its place (b2 is taken by the fourth block, so the second becomes b2-2)
        expect($segments)->toBe([
            ['id' => 'b7.heading', 'type' => 'text', 'text' => 'Chào'],
            ['id' => 'b7.cta_label', 'type' => 'text', 'text' => 'Gọi'],
            ['id' => 'b2-2.heading', 'type' => 'text', 'text' => 'Hỏi đáp'],
            ['id' => 'b2-2.items.0.q', 'type' => 'text', 'text' => 'A?'],
            ['id' => 'b2-2.items.0.a', 'type' => 'textarea', 'text' => 'Có'],
            ['id' => 'b2-2.items.1.q', 'type' => 'text', 'text' => 'B?'],
            ['id' => 'b3.paragraphs.0', 'type' => 'textarea', 'text' => 'Một'],
            ['id' => 'b3.paragraphs.2', 'type' => 'textarea', 'text' => 'Ba'],
            ['id' => 'b2.html', 'type' => 'html', 'text' => '<p>Văn</p>'],
            ['id' => 'b5.heading', 'type' => 'text', 'text' => 'Tin'],
        ]);
        // the same body gives the same ids every time, and they match the source ids applyTranslations returns
        expect(app(BlockLayoutTranslation::class)->segments($body))->toBe($segments)
            ->and(array_column(app(BlockLayoutTranslation::class)->applyTranslations($body, [], 'vi', 'en')['source']['blocks'], 'id'))
            ->toBe(['b7', 'b2-2', 'b3', 'b2', 'b5']);
    });
});

it('applies pasted translations by id: a missing id keeps the source text, an unknown id is reported and ignored', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $body = ['blocks' => [
            ['id' => 'b7', 'type' => 'cta', 'props' => ['heading' => 'Bắt đầu', 'text' => 'Gọi ngay', 'button_label' => 'Gọi', 'variant' => 'card']],
            ['id' => 'b9', 'type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Giá?', 'a' => 'Liên hệ']]]],
        ]];

        $out = app(BlockLayoutTranslation::class)->applyTranslations($body, [
            'b7.heading' => 'Get started',
            'b7.text' => '   ',              // blank: not a translation
            'b9.items.0.q' => 'Price?',
            'b9.items.0.a' => 'Contact us',
            'b9.items.5.q' => 'Ghost?',         // no such item
            'b8.heading' => 'Nobody',           // no such block
            'b7.variant' => 'rounded',          // not a text segment: never applied
        ], 'vi', 'en');

        expect($out['body']['blocks'][0]['props'])->toMatchArray(['heading' => 'Get started', 'text' => 'Gọi ngay', 'button_label' => 'Gọi', 'variant' => 'card'])
            ->and($out['body']['blocks'][1]['props'])->toMatchArray(['heading' => 'Hỏi đáp', 'items' => [['q' => 'Price?', 'a' => 'Contact us']]])
            ->and($out['body']['blocks'][0]['src'])->toBe('b7')
            ->and($out['report'])->toMatchArray(['blocks' => 2, 'translated' => 3, 'left' => 3])
            ->and($out['report']['unknown'])->toBe(['b9.items.5.q', 'b8.heading', 'b7.variant']);
    });
});

it('sanitizes a pasted formatted-text segment with the editor\'s sanitizer before it lands in the body', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $body = ['blocks' => [['id' => 'p1', 'type' => 'richtext_html', 'props' => ['html' => '<p>Xin chào</p>']]]];

        $out = app(BlockLayoutTranslation::class)->applyTranslations($body, [
            'p1.html' => '<p onclick="steal()">Hello <strong>there</strong><script>alert(1)</script></p><img src="https://evil.test/x.png">',
        ], 'vi', 'en');
        $html = $out['body']['blocks'][0]['props']['html'];

        expect($html)->toContain('Hello')->toContain('<strong>there</strong>')
            ->not->toContain('script')->not->toContain('onclick')->not->toContain('evil.test')
            ->and($out['report'])->toMatchArray(['translated' => 1, 'left' => 0]);

        // pasted markup that sanitizes to nothing is no translation: the source is kept
        $empty = app(BlockLayoutTranslation::class)->applyTranslations($body, ['p1.html' => '<script>alert(1)</script>'], 'vi', 'en');
        expect($empty['body']['blocks'][0]['props']['html'])->toBe('<p>Xin chào</p>')
            ->and($empty['report'])->toMatchArray(['translated' => 0, 'left' => 1]);
    });
});

it('builds the one-shot version through the same segments and the same apply step', function (): void {
    bltFakeTranslator(leave: ['Có']);

    app(Tenancy::class)->enter(1, function (): void {
        $body = ['blocks' => [
            ['id' => 'b9', 'type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'A?', 'a' => 'Có']]]],
            ['type' => 'richtext_html', 'props' => ['html' => '<p>Văn</p>']],
        ]];
        $service = app(BlockLayoutTranslation::class);

        $byId = [];
        foreach ($service->segments($body) as $segment) {
            if ($segment['text'] !== 'Có') {
                $byId[$segment['id']] = "[en] {$segment['text']}";
            }
        }
        $oneShot = $service->build($body, 'vi', 'en');
        $pasted = $service->applyTranslations($body, $byId, 'vi', 'en');

        $props = fn (array $out): array => array_column($out['body']['blocks'], 'props');
        expect($props($oneShot))->toBe($props($pasted))
            ->and($oneShot['report'])->toBe($pasted['report'])
            ->and($oneShot['report'])->toMatchArray(['translated' => 3, 'left' => 1, 'unknown' => []]);
    });
});

it('addresses segments by the stored block id over its place, and gives fresh ids in the stored format', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $body = ['blocks' => [
            ['type' => 'cta', 'props' => ['heading' => 'Một']],
            ['id' => 'kept-block-2', 'type' => 'cta', 'props' => ['heading' => 'Hai']],
        ]];
        $translation = app(BlockLayoutTranslation::class);

        expect(array_column($translation->segments($body), 'id'))->toBe(['b1.heading', 'kept-block-2.heading']);
        $out = $translation->applyTranslations($body, ['kept-block-2.heading' => 'Two'], 'vi', 'en');
        expect($out['body']['blocks'][1]['src'])->toBe('kept-block-2')
            ->and($out['body']['blocks'][1]['props']['heading'])->toBe('Two')
            ->and($out['body']['blocks'][0]['id'])->toMatch(BlockIds::PATTERN)
            ->and($out['body']['blocks'][1]['id'])->toMatch(BlockIds::PATTERN);
    });
});

it('replaces text in blocks that exist, by their own id or by their source id, leaving the rest', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $translation = app(BlockLayoutTranslation::class);
        $blocks = [
            ['id' => 'en-block-1', 'src' => 'vi-block-1', 'type' => 'faq', 'props' => ['heading' => 'Q&A', 'items' => [['q' => 'Price?', 'a' => 'Ask']], 'columns' => '1']],
            ['id' => 'en-block-2', 'type' => 'cta', 'props' => ['heading' => 'Mine']],
            ['id' => 'en-block-3', 'src' => 'vi-gone-01', 'type' => 'cta', 'props' => ['heading' => 'Other']],
        ];
        $byId = ['vi-block-1.heading' => 'Hỏi đáp', 'vi-block-1.items.0.q' => 'Giá?', 'vi-block-1.items.0.a' => '<b>x</b>'];

        $out = $translation->replaceText($blocks, $byId, true, ['vi-block-1', 'vi-block-9']);
        expect($out['matched'])->toBe(1)->and($out['translated'])->toBe(3)->and($out['left'])->toBe(0)
            ->and($out['blocks'][0])->toBe(['id' => 'en-block-1', 'src' => 'vi-block-1', 'type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Giá?', 'a' => '<b>x</b>']], 'columns' => '1']])
            ->and($out['blocks'][1])->toBe($blocks[1])
            ->and($out['blocks'][2])->toBe($blocks[2]);

        $same = $translation->replaceText($blocks, ['en-block-2.heading' => 'Of mine'], false, ['en-block-1', 'en-block-2', 'en-block-3']);
        expect($same['matched'])->toBe(3)->and($same['translated'])->toBe(1)
            ->and($same['blocks'][1]['props']['heading'])->toBe('Of mine')
            ->and($same['blocks'][0]['props']['heading'])->toBe('Q&A');
    });
});

it('copies a list stored with other keys as a list, its items in their order', function (): void {
    bltFakeTranslator();

    app(Tenancy::class)->enter(1, function (): void {
        $body = ['blocks' => [['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [
            'b' => ['q' => 'Giá bao nhiêu?', 'a' => 'Liên hệ'],
            'a' => ['q' => 'Bao lâu?', 'a' => 'Hai tuần'],
        ]]]]];
        $copy = app(BlockLayoutTranslation::class);

        expect(array_column($copy->segments($body), 'id'))
            ->toBe(['b1.heading', 'b1.items.0.q', 'b1.items.0.a', 'b1.items.1.q', 'b1.items.1.a']);

        $out = $copy->build($body, 'vi', 'en');
        expect($out['body']['blocks'][0]['props']['items'])->toBe([
            ['q' => '[en] Giá bao nhiêu?', 'a' => '[en] Liên hệ'],
            ['q' => '[en] Bao lâu?', 'a' => '[en] Hai tuần'],
        ])->and($out['source']['blocks'][0]['props']['items'])->toBe(array_values($body['blocks'][0]['props']['items']));
    });
});
