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

function secLimits(string $folder, int $seconds = 200, int $maxBytes = 1_073_741_824, int $free = 0): SiteExportLimits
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

    expect(implode("\n", $one).implode("\n", array_keys($one)))->toContain('AAA-cua-mot')->not->toContain('BBB')->not->toContain('bbb-')
        ->and(implode("\n", $two).implode("\n", array_keys($two)))->toContain('BBB-cua-hai')->not->toContain('AAA')->not->toContain('aaa-')
        ->and(array_keys($one))->toEqualCanonicalizing([
            'dia-chi-anh.csv', 'trang.csv', 'bai-viet.csv', 'san-pham.csv', 'chuyen-muc.csv', 'DOC-TRUOC.txt',
            'noi-dung/bai-viet/vi/aaa-cua-mot.html', 'noi-dung/trang/vi/aaa-cua-mot-trang.html',
            'noi-dung/san-pham/vi/aaa-cua-mot.html', 'noi-dung/khoi-dung-chung/vi/aaa-cua-mot-khoi.html',
        ])
        ->and($one['noi-dung/bai-viet/vi/aaa-cua-mot.html'])->toContain('<meta charset="utf-8">')->toContain('<title>AAA-cua-mot bài</title>')->toContain('<p>AAA-cua-mot chữ</p>')
        ->and($one['san-pham.csv'])->toContain('120000')->toContain('Bản nháp')
        ->and($one['bai-viet.csv'])->toContain('2027-01-01 01:30');   // the website's own time zone
});

it('leaves out the Trash and every internal number, and keeps the text of a layout', function (): void {
    secEntry(1, ['title' => 'Đã xóa', 'slug' => 'da-xoa']);
    app(Tenancy::class)->enter(1, fn () => Entry::query()->get()->each->delete());
    secEntry(1, ['title' => 'Trang ghép', 'slug' => 'ghep', 'body' => ['blocks' => [
        ['id' => 'bk77', 'type' => 'page_header', 'props' => ['title' => 'Đầu <trang>']],
        ['id' => 'bk78', 'type' => 'richtext_html', 'hidden' => true, 'props' => ['html' => '<p>Ẩn với khách</p><img data-media-id="987654" alt="x">']],
    ]]], 'page');

    $files = secExport(1, secLimits($this->folder));
    $html = $files['noi-dung/trang/vi/ghep.html'];

    expect(implode("\n", $files))->not->toContain('Đã xóa')
        ->and($html)->toContain('Đầu &lt;trang&gt;')->toContain('Ẩn với khách')->not->toContain('bk77')->not->toContain('987654')->not->toContain('data-media-id');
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
    $media = fn (string $slug): Media => app(Tenancy::class)->enter(1, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', $slug), 'storage_key' => "a/library/{$slug}.png", 'disk' => 'r2',
        'original_filename' => "{$slug}.png", 'mime' => 'image/png', 'size' => 10, 'width' => 800, 'height' => 600,
    ]));
    [$cover, $inText, $unused] = [$media('sec-anh-bia'), $media('sec-trong-bai'), $media('sec-khong-dung')];
    $entry = secEntry(1, ['slug' => 'co-anh', 'body' => secBody('<p>Chữ</p><img data-media-id="'.$inText->id.'" alt="Ảnh trong bài">')], 'post', ['cover_media_id' => $cover->id]);
    app(Tenancy::class)->enter(1, fn () => DB::table('mediables')->insert([
        'site_id' => 1, 'media_id' => $inText->id, 'mediable_type' => 'entry', 'mediable_id' => $entry->id, 'collection' => 'content', 'created_at' => now(), 'updated_at' => now(),
    ]));

    $files = secExport(1, secLimits($this->folder));
    $address = fn (Media $picture): string => app(MediaUrlResolver::class)->fileUrl($picture->storage_key);
    $html = $files['noi-dung/bai-viet/vi/co-anh.html'];

    expect($files['dia-chi-anh.csv'])->toContain($address($cover))->toContain($address($inText))->not->toContain('sec-khong-dung')
        ->and(substr_count($files['dia-chi-anh.csv'], 'co-anh'))->toBe(2)
        ->and($files['bai-viet.csv'])->toContain($address($cover))
        ->and($html)->toContain('sec-trong-bai')->toMatch('~src="https?://~')->toContain('Ảnh trong bài')->not->toContain('data-media-id');
});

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
