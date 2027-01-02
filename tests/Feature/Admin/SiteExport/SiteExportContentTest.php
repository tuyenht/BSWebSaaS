<?php

use App\Modules\Admin\Support\SiteExport\SiteExportContent;
use App\Modules\Admin\Support\SiteExport\SiteExportFile;
use App\Modules\Admin\Support\SiteExport\SiteExportLimits;
use App\Modules\Admin\Support\SiteExport\SiteExportStopped;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
 * What is inside a website's export: its own pages, posts, products and categories, every language, drafts
 * marked, nothing of the Trash and nothing of another website; names in the ZIP that any computer
 * can unpack; table cells no spreadsheet runs; and a cost per batch that does not grow with the rows.
 */

beforeEach(function (): void {
    seedTenancy();
    $this->folder = storage_path('framework/testing/site-export-'.Str::random(8));
    File::ensureDirectoryExists($this->folder);
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
});

function secLimits(string $folder, int $seconds = 200, int $maxBytes = 536_870_912, int $free = 0): SiteExportLimits
{
    return new SiteExportLimits($seconds, $maxBytes, $free, $folder);
}

/** @param array<string, mixed> $version @param array<string, mixed> $attrs */
function secEntry(int $site, array $version, string $type = 'post', array $attrs = []): Entry
{
    return app(Tenancy::class)->enter($site, function () use ($version, $type, $attrs): Entry {
        $entry = Entry::query()->create(['type' => $type, 'status' => 'published', 'published_at' => '2026-12-31 18:30:00+00', ...$attrs]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Bài', 'slug' => 'bai-'.Str::lower(Str::random(8)), 'status' => 'published', 'body' => secBody('<p>Nội dung</p>'), ...$version]);

        return $entry;
    });
}

function secMedia(string $slug, string $ulid = ''): Media
{
    return app(Tenancy::class)->enter(1, fn (): Media => Media::query()->create([
        ...$ulid === '' ? [] : ['ulid' => $ulid],
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', $slug), 'storage_key' => "a/library/{$slug}.png", 'disk' => 'r2',
        'original_filename' => "{$slug}.png", 'mime' => 'image/png', 'size' => 10, 'width' => 800, 'height' => 600,
    ]));
}

function secUses(string $owner, int $id, Media $media): void
{
    app(Tenancy::class)->enter(1, fn () => DB::table('mediables')->insert([
        'site_id' => 1, 'media_id' => $media->id, 'mediable_type' => $owner, 'mediable_id' => $id, 'collection' => 'content', 'created_at' => now(), 'updated_at' => now(),
    ]));
}

/** @return array{blocks: list<array<string, mixed>>} */
function secBody(string $html): array
{
    return ['blocks' => [['id' => 'b1', 'type' => 'richtext_html', 'props' => ['html' => $html]]]];
}

/** @return array<string, string> path in the ZIP => its bytes, tables as UTF-8 */
function secExport(int $site, SiteExportLimits $limits, string $format = 'archive', string $locale = 'vi'): array
{
    $file = new SiteExportFile((string) Str::ulid(), $limits);
    try {
        app(SiteExportContent::class)->write($site, $format, $locale, $file);
        $zip = new ZipArchive;
        expect($zip->open($file->pack(), ZipArchive::CHECKCONS))->toBeTrue();
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $bytes = (string) $zip->getFromIndex($i);
            $out[$name] = str_ends_with($name, '.csv') ? mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE') : $bytes;
        }
        $zip->close();

        return $out;
    } finally {
        $file->remove();
    }
}

it('holds the website\'s own content only, never a row of another website', function (): void {
    foreach ([1 => 'AAA-cua-mot', 2 => 'BBB-cua-hai'] as $site => $mark) {
        secEntry($site, ['title' => $mark.' bài', 'slug' => Str::lower($mark), 'body' => secBody("<p>{$mark} chữ</p>")]);
        secEntry($site, ['title' => $mark.' trang', 'slug' => Str::lower($mark).'-trang'], 'page');
        app(Tenancy::class)->enter($site, function () use ($mark): void {
            Product::query()->create(['status' => 'draft', 'price' => 120000])->translations()->create(['locale' => 'vi', 'name' => $mark.' hàng', 'slug' => Str::lower($mark), 'description' => "<p>{$mark} mô tả</p>"]);
            Taxonomy::query()->create(['vocabulary' => 'post_cat'])->translations()->create(['locale' => 'vi', 'name' => $mark.' mục', 'slug' => Str::lower($mark)]);
            ContentBlock::query()->create(['key' => 'k-'.Str::lower($mark), 'name' => $mark.' khối', 'region' => 'inline', 'status' => 'published'])
                ->translations()->create(['locale' => 'vi', 'body' => secBody("<p>{$mark} dùng chung</p>")]);
        });
    }

    $limits = secLimits($this->folder);
    $one = secExport(1, $limits);
    $two = secExport(2, $limits);

    expect(implode("\n", $one).implode("\n", array_keys($one)))->toContain('AAA-cua-mot')->not->toContain('BBB-')->not->toContain('bbb-')
        ->and(implode("\n", $two).implode("\n", array_keys($two)))->toContain('BBB-cua-hai')->not->toContain('AAA-')->not->toContain('aaa-')
        ->and(array_keys($one))->toEqualCanonicalizing([
            'dia-chi-anh.csv', 'trang.csv', 'bai-viet.csv', 'san-pham.csv', 'chuyen-muc.csv', 'DOC-TRUOC.txt',
            'noi-dung/bai-viet/vi/aaa-cua-mot.html', 'noi-dung/trang/vi/aaa-cua-mot-trang.html',
            'noi-dung/san-pham/vi/aaa-cua-mot.html', 'noi-dung/khoi-dung-chung/vi/aaa-cua-mot-khoi.html',
            'data/media.ndjson', 'data/categories.ndjson', 'data/blocks.ndjson', 'data/products.ndjson', 'data/entries.ndjson', 'data/menus.ndjson',
            'data/manifest.json', 'data/signature.txt',
        ])
        ->and($one['noi-dung/bai-viet/vi/aaa-cua-mot.html'])->toContain('<meta charset="utf-8">')->toContain('<title>AAA-cua-mot bài</title>')->toContain('<p>AAA-cua-mot chữ</p>')
        ->and($one['san-pham.csv'])->toContain('120000')->toContain('Bản nháp')
        ->and($one['bai-viet.csv'])->toContain('2027-01-01 01:30');   // the website's own time zone
});

it('leaves out the Trash and every internal number, and keeps the text of a layout', function (): void {
    secEntry(1, ['title' => 'Đã xóa', 'slug' => 'da-xoa']);
    app(Tenancy::class)->enter(1, function (): void {
        Entry::query()->get()->each->delete();
        $product = Product::query()->create(['status' => 'published', 'price' => 1000]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Hàng Đã xóa', 'slug' => 'hang-da-xoa', 'description' => '<p>x</p>']);
        $product->delete();
    });
    secEntry(1, ['title' => 'Trang ghép', 'slug' => 'ghep', 'body' => ['blocks' => [
        ['id' => 'bk77', 'type' => 'page_header', 'props' => ['title' => 'Đầu <trang>']],
        ['id' => 'bk78', 'type' => 'richtext_html', 'hidden' => true, 'props' => ['html' => '<p>Ẩn với khách</p><img data-media-id="987654" alt="x">']],
    ]]], 'page');

    $files = secExport(1, secLimits($this->folder));
    $html = $files['noi-dung/trang/vi/ghep.html'];

    expect(implode("\n", $files).implode("\n", array_keys($files)))->not->toContain('Đã xóa')->not->toContain('hang-da-xoa')
        ->and($files['DOC-TRUOC.txt'])->toContain('thay đổi chưa đăng')
        ->and($html)->toContain('Đầu &lt;trang&gt;')->toContain('Ẩn với khách')->not->toContain('bk77')->not->toContain('987654')->not->toContain('data-media-id');
});

it('writes every address a block holds, a link only where it opens a page, a mail or a call', function (): void {
    $target = secEntry(1, ['title' => 'Bảng giá', 'slug' => 'bang-gia'], 'page');
    $file = secMedia('sec-ho-so');
    secEntry(1, ['slug' => 'lien-he', 'body' => ['blocks' => [
        ['id' => 'c1', 'type' => 'contact', 'props' => ['address' => '1 Phố Huế', 'phone' => '0912 345 678', 'phone_label' => 'Gọi <ngay>', 'email' => 'mailto:hoi@vi-du.vn', 'zalo' => 'https://zalo.me/0912345678', 'map_embed' => 'https://maps.vi-du.vn/?a=1&b=2']],
        ['id' => 'c2', 'type' => 'hero', 'props' => [
            'heading' => 'Chào', 'cta_label' => 'Xem giá', 'cta_url' => '/cu', 'cta_url_do' => ['k' => 'page', 'page' => $target->ulid],
            'cta2_label' => 'Gọi', 'cta2_url_do' => ['k' => 'tel', 'phone' => '0987 654 321'],
        ]],
        ['id' => 'c3', 'type' => 'cta', 'props' => ['heading' => 'Tải', 'button_label' => 'Hồ sơ', 'button_url_do' => ['k' => 'file', 'media' => $file->ulid], 'button2_label' => 'Viết', 'button2_url_do' => ['k' => 'mail', 'email' => 'hoi@vi-du.vn', 'subject' => 'Hỏi giá']]],
        ['id' => 'c4', 'type' => 'video', 'props' => ['url' => 'https://video.vi-du.vn/xem?v=1']],
        ['id' => 'c5', 'type' => 'cta', 'props' => ['button_label' => 'Xấu', 'button_url' => 'javascript:alert(1)', 'button2_label' => 'Xấu nữa', 'button2_url' => ' DATA:text/html,<script>x</script>']],
        ['id' => 'c6', 'type' => 'contact', 'props' => ['phone' => "java\tscript:alert(2)", 'email' => 'https://vi-du.vn/" onclick="x']],
    ]]], 'page');
    $files = secExport(1, secLimits($this->folder));
    $html = $files['noi-dung/trang/vi/lien-he.html'];
    $link = fn (string $address): string => '<a href="'.e($address).'">'.e($address).'</a>';

    expect($html)->toContain('<p>Gọi &lt;ngay&gt;: 0912 345 678</p>')
        ->toContain('<p>'.$link('mailto:hoi@vi-du.vn').'</p>')->toContain('<p>'.$link('https://zalo.me/0912345678').'</p>')->toContain($link('https://maps.vi-du.vn/?a=1&b=2'))
        ->toContain('<p>Xem giá: bang-gia</p>')->not->toContain('/cu<')
        ->toContain('<p>Gọi: '.$link('tel:0987654321').'</p>')
        ->toContain('<p>Hồ sơ: '.$link(app(MediaUrlResolver::class)->fileUrl($file->storage_key)).'</p>')
        ->toContain('<p>Viết: '.$link('mailto:hoi@vi-du.vn?subject=H%E1%BB%8Fi%20gi%C3%A1').'</p>')
        ->toContain($link('https://video.vi-du.vn/xem?v=1'))
        // named, but as words
        ->toContain('<p>Xấu: javascript:alert(1)</p>')->toContain('<p>Xấu nữa: DATA:text/html,&lt;script&gt;x&lt;/script&gt;</p>')
        ->not->toMatch('~href=["\']?\s*(?:javascript|data|java\s)~i')->not->toMatch('~<[^>]*\sonclick~i')
        ->and($files['DOC-TRUOC.txt'])->not->toContain(__('site_export.file.readme_unread', [], 'vi'));
});

it('names the addresses of a list\'s items too, and says when a block could not be read', function (): void {
    secEntry(1, ['slug' => 'ghep', 'body' => ['blocks' => [
        ['id' => 'd1', 'type' => 'features', 'props' => ['items' => [['title' => 'Một', 'url' => 'https://vi-du.vn/mot'], ['title' => 'Hai', 'url_do' => ['k' => 'url', 'url' => 'https://vi-du.vn/hai']]]]],
        ['id' => 'd2', 'type' => 'khong_con_nua', 'props' => ['heading' => 'Chữ bí mật']],
    ]]], 'page');
    $files = secExport(1, secLimits($this->folder));

    expect($files['noi-dung/trang/vi/ghep.html'])->toContain('<p>Một: <a href="https://vi-du.vn/mot">')->toContain('<p>Hai: <a href="https://vi-du.vn/hai">')->not->toContain('Chữ bí mật')
        ->and($files['DOC-TRUOC.txt'])->toContain(__('site_export.file.readme_unread', [], 'vi'));
});

it('writes the numbers a list shows beside their names: the price of a plan, the figure of a stat', function (): void {
    secEntry(1, ['slug' => 'so', 'body' => ['blocks' => [
        ['id' => 'n1', 'type' => 'pricing', 'props' => ['heading' => 'Bảng giá', 'plans' => [['name' => 'Gói <A>', 'price' => 1500000, 'unit' => '/tháng'], ['name' => 'Gói B', 'price' => 0], ['name' => 'Gói C']]]],
        ['id' => 'n2', 'type' => 'stats', 'props' => ['items' => [['kind' => 'number', 'value' => 500, 'suffix' => '+', 'label' => 'Khách hàng'], ['kind' => 'number', 'value' => 98, 'suffix' => '%'], ['kind' => 'number', 'value' => 0, 'suffix' => '%', 'label' => 'Lãi trả góp']]]],
        ['id' => 'n3', 'type' => 'cta', 'props' => ['heading' => 'Gọi ngay', 'side_items' => [['kind' => 'years', 'value' => 2010, 'label' => 'Năm kinh nghiệm']]]],
        ['id' => 'n4', 'type' => 'hero', 'props' => ['heading' => 'Chào', 'overlay' => 47]],
    ]]], 'page');
    $html = secExport(1, secLimits($this->folder))['noi-dung/trang/vi/so.html'];

    expect($html)->toContain('<p>Gói &lt;A&gt;: 1500000</p>')->toContain('<p>/tháng</p>')->not->toContain('Gói B:')->not->toContain('Gói C:')
        ->toContain('<p>Khách hàng: 500+</p>')->toContain('<p>98%</p>')->toContain('<p>Lãi trả góp: 0%</p>')->toContain('<p>Năm kinh nghiệm: '.(app(Tenancy::class)->enter(1, SectionProps::currentYear(...)) - 2010).'+</p>')
        // how dark a cover lies is a look, not a word
        ->not->toContain('47');
});

it('leads nobody away from the opened file, and lists a picture whose address has no quotes', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $product = Product::query()->create(['status' => 'published', 'price' => 1000]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Cũ', 'slug' => 'cu', 'description' => '<p>x</p>']);
        DB::table('product_translations')->where('product_id', $product->id)->update(['description' => '<META http-equiv="refresh" content="0;url=https://noi-khac.vn/"><p>Mô tả</p>'
            .'<img '.str_repeat('a ', 60_000).'><img alt="x src=\'https://anh.vi-du.vn/khong.jpg\'" src=https://anh.vi-du.vn/tran.jpg><img src = "https://anh.vi-du.vn/kep.jpg">'
            .'<img src=https://anh.vi-du.vn/o\'n.jpg><img alt="x"src="https://anh.vi-du.vn/lien.jpg"><img/src="https://anh.vi-du.vn/cheo.jpg"><img alt=it\'s SRC="https://anh.vi-du.vn/hoa.jpg" src="https://anh.vi-du.vn/khong.jpg">'
            .str_repeat('<img ', 40_000)]);
    });
    $files = secExport(1, secLimits($this->folder));

    expect($files['noi-dung/san-pham/vi/cu.html'])->toContain('&lt;meta http-equiv="refresh"')->not->toContain('<META')->toContain('<p>Mô tả</p>')
        ->and($files['dia-chi-anh.csv'])->toContain('https://anh.vi-du.vn/tran.jpg')->toContain('https://anh.vi-du.vn/kep.jpg')->toContain("https://anh.vi-du.vn/o'n.jpg")
        ->toContain('https://anh.vi-du.vn/lien.jpg')->toContain('https://anh.vi-du.vn/cheo.jpg')->toContain('https://anh.vi-du.vn/hoa.jpg')->not->toContain('khong.jpg');
});

it('runs no script of a text stored before texts were cleaned', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $product = Product::query()->create(['status' => 'published', 'price' => 1000]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Cũ', 'slug' => 'cu', 'description' => '<p>x</p>']);
        DB::table('product_translations')->where('product_id', $product->id)->update(['description' => '<p>Mô tả cũ</p><script>alert(1)</script><img src="https://anh.vi-du.vn/cu.jpg?a=1&amp;b=2" onerror="alert(2)">']);
    });
    $files = secExport(1, secLimits($this->folder));
    $html = $files['noi-dung/san-pham/vi/cu.html'];
    preg_match('~<meta http-equiv="Content-Security-Policy" content="([^"]+)">~', $html, $policy);

    // the text stays as it is stored; the page's own policy, ahead of it all, lets no script and no frame run
    expect($html)->toContain('<script>alert(1)</script>')->toContain('<img src="https://anh.vi-du.vn/cu.jpg?a=1&amp;b=2" onerror="alert(2)">')
        ->and($policy[1] ?? '')->toContain("default-src 'none'")->toContain('img-src http: https:')->toContain('media-src http: https:')->toContain("style-src 'unsafe-inline'")
        ->not->toContain('script-src')->not->toContain('frame-src')
        ->and(strpos($html, '<meta http-equiv'))->toBeLessThan(strpos($html, '<title>'))
        ->and($files['dia-chi-anh.csv'])->toContain('https://anh.vi-du.vn/cu.jpg?a=1&b=2');
});

it('gives every text a name any computer can unpack', function (): void {
    $file = new SiteExportFile('NAMES', secLimits($this->folder));
    $names = array_map(fn (string $slug): string => $file->name('noi-dung/trang/vi', $slug, 'html'), [
        '../../etc/passwd', '..', '', '/', 'C:\\x', 'con', 'bai', 'bai', 'BAI', 'bai-2', 'a"b\'c', str_repeat('đ', 400), "x\0y",
    ]);
    $file->remove();

    expect(array_unique(array_map(mb_strtolower(...), $names)))->toHaveCount(count($names));
    foreach ($names as $name) {
        expect($name)->toMatch('~\Anoi-dung/trang/vi/[\p{L}\p{N}_][\p{L}\p{N}._-]*\.html\z~u')->not->toContain('..')
            ->and(strlen($name))->toBeLessThanOrEqual(200)
            ->and(mb_check_encoding($name, 'UTF-8'))->toBeTrue();
    }
});

it('writes a title no spreadsheet runs as a formula, and no page runs as code', function (): void {
    secEntry(1, ['title' => '=HYPERLINK("x")', 'slug' => 'cong-thuc']);
    secEntry(1, ['title' => '<script>alert(1)</script>', 'slug' => 'ma']);
    $files = secExport(1, secLimits($this->folder));

    expect($files['bai-viet.csv'])->toContain('"\'=HYPERLINK(""x"")"')
        ->and($files['noi-dung/bai-viet/vi/ma.html'])->not->toContain('<script>');
});

it('puts the tables only in a CSV export, in the language asked for', function (): void {
    secEntry(1, ['title' => 'Bài', 'slug' => 'bai']);

    expect(array_keys(secExport(1, secLimits($this->folder), 'csv', 'en')))
        ->toEqualCanonicalizing(['picture-addresses.csv', 'pages.csv', 'posts.csv', 'products.csv', 'categories.csv', 'README.txt']);
});

it('asks the database as often for forty posts as for two', function (): void {
    foreach (range(1, 2) as $n) {
        secEntry(1, ['slug' => 'it-'.$n]);
    }
    secExport(1, secLimits($this->folder));   // warm
    $few = countQueries(fn () => secExport(1, secLimits($this->folder)));
    foreach (range(1, 38) as $n) {
        secEntry(1, ['slug' => 'nhieu-'.$n]);
    }

    expect(countQueries(fn () => secExport(1, secLimits($this->folder))))->toBe($few);
});

it('names every picture by its address, in the list and in the text', function (): void {
    [$cover, $inText, $unused] = [secMedia('sec-anh-bia'), secMedia('sec-trong-bai'), secMedia('sec-khong-dung')];
    $entry = secEntry(1, ['slug' => 'co-anh', 'body' => secBody('<p>Chữ</p><img data-media-id="'.$inText->id.'" alt="Ảnh trong bài">')], 'post', ['cover_media_id' => $cover->id]);
    secUses('entry', $entry->id, $inText);

    $files = secExport(1, secLimits($this->folder));
    $address = fn (Media $picture): string => app(MediaUrlResolver::class)->fileUrl($picture->storage_key);
    $html = $files['noi-dung/bai-viet/vi/co-anh.html'];

    expect($files['dia-chi-anh.csv'])->toContain($address($cover))->toContain($address($inText))->not->toContain('sec-khong-dung')
        ->and(substr_count($files['dia-chi-anh.csv'], 'co-anh'))->toBe(2)
        ->and($files['bai-viet.csv'])->toContain($address($cover))
        ->and($html)->toContain('sec-trong-bai')->toMatch('~src="https?://~')->toContain('Ảnh trong bài')->not->toContain('data-media-id');
});

it('lists the pictures of shared blocks and categories, those in the Trash, and a cover named the older way', function (string $format): void {
    [$block, $category, $trashed] = [secMedia('sec-cua-khoi'), secMedia('sec-cua-muc'), secMedia('sec-trong-thung-rac')];
    [$blockId, $categoryId] = app(Tenancy::class)->enter(1, function (): array {
        $shared = ContentBlock::query()->create(['key' => 'sec-k', 'name' => 'Khối ảnh', 'region' => 'inline', 'status' => 'published']);
        $shared->translations()->create(['locale' => 'vi', 'body' => secBody('<p>chữ</p>')]);
        $term = Taxonomy::query()->create(['vocabulary' => 'post_cat']);
        $term->translations()->create(['locale' => 'vi', 'name' => 'Mục', 'slug' => 'muc-anh']);

        return [$shared->id, $term->id];
    });
    secUses('content_block', $blockId, $block);
    secUses('taxonomy', $categoryId, $category);
    $entry = secEntry(1, ['slug' => 'anh-cu', 'body' => secBody('<img data-media-id="'.$trashed->id.'" alt="cũ">')], 'post', ['meta' => ['image_url' => 'https://anh.vi-du.vn/bia.jpg']]);
    secUses('entry', $entry->id, $trashed);
    secEntry(1, ['slug' => 'bieu-tuong'], 'post', ['meta' => ['image_url' => 'ri-star']]);
    app(Tenancy::class)->enter(1, fn () => $trashed->delete());

    $files = secExport(1, secLimits($this->folder), $format);
    $list = array_values(array_filter(explode("\r\n", str_replace(['"', "\t", ','], ['', '|', '|'], $files['dia-chi-anh.csv']))));
    $address = fn (Media $picture): string => app(MediaUrlResolver::class)->fileUrl($picture->storage_key);

    expect($list)->toHaveCount(5)
        ->toContain('khoi-dung-chung|khoi-anh|'.$address($block))->toContain('chuyen-muc|muc-anh|'.$address($category))
        ->toContain('bai-viet|anh-cu|'.$address($trashed))->toContain('bai-viet|anh-cu|https://anh.vi-du.vn/bia.jpg')
        ->and($files['bai-viet.csv'])->toContain('https://anh.vi-du.vn/bia.jpg')->not->toContain('ri-star');
})->with(['archive', 'csv']);

it('holds every language of an item, and two texts whose names clash', function (): void {
    $entry = secEntry(1, ['title' => 'Xin chào', 'slug' => 'chao']);
    app(Tenancy::class)->enter(1, function () use ($entry): void {
        $entry->translations()->create(['locale' => 'en', 'title' => 'Hello', 'slug' => 'chao', 'status' => 'draft', 'body' => secBody('<p>English text</p>')]);
        foreach (['một', 'hai'] as $n => $text) {
            ContentBlock::query()->create(['key' => 'sec-clash-'.$n, 'name' => 'Chân trang', 'region' => 'inline', 'status' => 'published'])
                ->translations()->create(['locale' => 'vi', 'body' => secBody("<p>khối {$text}</p>")]);
        }
    });

    $files = secExport(1, secLimits($this->folder));
    expect($files['noi-dung/bai-viet/en/chao.html'])->toContain('<html lang="en">')->toContain('English text')
        ->and($files['noi-dung/bai-viet/vi/chao.html'])->toContain('<title>Xin chào</title>')->not->toContain('English text')
        ->and($files['bai-viet.csv'])->toContain('noi-dung/bai-viet/en/chao.html')->toContain('noi-dung/bai-viet/vi/chao.html')
        ->and($files['noi-dung/khoi-dung-chung/vi/chan-trang.html'])->toContain('khối một')
        ->and($files['noi-dung/khoi-dung-chung/vi/chan-trang-2.html'])->toContain('khối hai');
});

it('marks a language not published yet as such under a published item, without a date', function (string $type, string $table): void {
    $entry = secEntry(1, ['title' => 'Xin chào', 'slug' => 'chao'], $type);
    $draft = secEntry(1, ['title' => 'Còn viết', 'slug' => 'con-viet', 'status' => 'published'], $type, ['status' => 'draft', 'published_at' => null]);
    app(Tenancy::class)->enter(1, function () use ($entry): void {
        $entry->translations()->create(['locale' => 'en', 'title' => 'Hello', 'slug' => 'hello', 'status' => 'draft', 'body' => secBody('<p>English</p>')]);
        $entry->translations()->create(['locale' => 'ja', 'title' => 'Konnichiwa', 'slug' => 'konnichiwa', 'status' => 'pending', 'body' => secBody('<p>Nihongo</p>')]);
    });

    $rows = [];
    foreach (explode("\r\n", trim(secExport(1, secLimits($this->folder), 'csv')[$table])) as $line) {
        $cells = str_getcsv($line, "\t", '"', '');
        $rows[$cells[1]] = [$cells[2], $cells[3], str_contains($line, '2027-01-01 01:30')];
    }
    expect($rows)->toMatchArray([
        'chao' => ['vi', 'Đã đăng', true],
        'hello' => ['en', 'Bản nháp', false],
        'konnichiwa' => ['ja', 'Chờ duyệt', false],
        'con-viet' => ['vi', 'Bản nháp', false],
    ])->and($draft->status)->toBe('draft');
})->with([['post', 'bai-viet.csv'], ['page', 'trang.csv']]);

it('asks once more for each further two megabytes of text, however many posts share them', function (): void {
    secExport(1, secLimits($this->folder));   // warm
    foreach (range(1, 2) as $n) {
        secEntry(1, ['slug' => 'nho-'.$n]);
    }
    $small = countQueries(fn () => secExport(1, secLimits($this->folder)));
    foreach (range(1, 2) as $n) {
        secEntry(1, ['slug' => 'rat-dai-'.$n, 'body' => secBody('<p>'.str_repeat('chu dai ', 190_000).'</p>')]);   // 1.5 MB each
    }
    $long = countQueries(fn () => secExport(1, secLimits($this->folder)));
    foreach (range(1, 30) as $n) {
        secEntry(1, ['slug' => 'them-'.$n]);
    }

    expect($long)->toBeGreaterThan($small)
        ->and(countQueries(fn () => secExport(1, secLimits($this->folder))))->toBe($long);
});

it('stops a packing that passes its time, and leaves no archive', function (): void {
    $file = new SiteExportFile('PACK', secLimits($this->folder, seconds: 1));
    $noise = random_bytes(10 * 1024 * 1024);   // nothing to compress: 200 MB of it take seconds to pack
    foreach (range(1, 20) as $n) {
        $file->text("noi-dung/{$n}.html", $noise);
    }
    $reason = null;
    try {
        $file->pack();
    } catch (SiteExportStopped $e) {
        $reason = $e->reason;
    }

    expect($reason)->toBe(SiteExportStopped::TIME)->and(is_file($this->folder.'/site-exports/PACK/export.zip'))->toBeFalse();
    $file->remove();
    expect(File::allFiles($this->folder))->toBe([]);
});

it('stops when time, size or disk runs out, and leaves nothing on the disk', function (string $reason, array $limits): void {
    secEntry(1, ['slug' => 'bai']);
    $stopped = null;
    try {
        secExport(1, secLimits($this->folder, ...$limits));
    } catch (SiteExportStopped $e) {
        $stopped = $e->reason;
    }

    expect($stopped)->toBe($reason)->and(File::allFiles($this->folder))->toBe([]);
})->with([
    'time' => [SiteExportStopped::TIME, ['seconds' => -1]],
    'size' => [SiteExportStopped::SIZE, ['maxBytes' => 10]],
    'disk' => [SiteExportStopped::DISK, ['free' => PHP_INT_MAX]],
]);

it('stops when a line of a table cannot be written, instead of leaving content out', function (): void {
    $file = new SiteExportFile('FULL', secLimits($this->folder));
    symlink('/dev/full', $this->folder.'/site-exports/FULL/0');   // a disk without room: it opens, and takes nothing
    $reason = null;
    try {
        $file->row('bai-viet.csv', ['Tiêu đề', 'Nội dung']);
    } catch (SiteExportStopped $e) {
        $reason = $e->reason;
    }
    $file->remove();

    expect($reason)->toBe(SiteExportStopped::STORAGE)->and(is_dir($this->folder.'/site-exports/FULL'))->toBeFalse();
});

it('takes no more memory for a big website than for a small one', function (): void {
    $posts = 1500;
    app(Tenancy::class)->enter(1, function () use ($posts): void {
        DB::statement("insert into entries (ulid, site_id, type, status, created_at, updated_at) select upper(substr(md5(n::text), 1, 26)), 1, 'post', 'published', now(), now() from generate_series(1, ?) n", [$posts]);
        DB::statement(<<<'SQL'
            insert into entry_translations (site_id, entry_id, locale, title, slug, status, body, created_at, updated_at)
            select 1, e.id, 'vi', 'Bài ' || e.id, 'bai-lon-' || e.id, 'published',
                jsonb_build_object('blocks', jsonb_build_array(jsonb_build_object('id', 'b1', 'type', 'richtext_html', 'props', jsonb_build_object('html', '<p>' || t.long || '</p>')))), now(), now()
            from entries e cross join lateral (select string_agg(md5(e.id::text || i), ' ') as long from generate_series(1, 620) i) t
            where e.site_id = 1
            SQL);
    });
    $file = new SiteExportFile('MEMORY', secLimits($this->folder));
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $counts = app(SiteExportContent::class)->write(1, 'archive', 'vi', $file);
    $path = $file->pack();
    $used = memory_get_peak_usage() - $before;
    $bytes = filesize($path);
    $file->remove();

    // 30 MB of text: held whole, it would not fit
    expect($counts['posts'])->toBe($posts)
        ->and($bytes)->toBeGreaterThan(10_000_000)
        ->and($used)->toBeLessThan(24 * 1024 * 1024);
});
