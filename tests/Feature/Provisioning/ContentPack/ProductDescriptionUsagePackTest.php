<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Media\Models\Media;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Fixtures\ContentPacks;
use Tests\Fixtures\StorefrontCards;

/*
 * A content pack load that writes a product's description gives the pictures it shows their "in use"
 * rows, once, and keeps the rows it is about to rewrite in its backup.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->folder = ContentPacks::use();
    $this->siteId = ContentPacks::site();
});

afterEach(fn () => ContentPacks::cleanup());

it('writes the rows with the description, once over two loads, and swaps them with the pictures', function (): void {
    $file = fn (string $name): Media => ContentPacks::in($this->siteId, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => $name, 'hash' => hash('sha256', $name), 'storage_key' => siteCode($this->siteId)."/{$name}-ab12.png",
        'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
    ]));
    $a = $file('a');
    $b = $file('b');
    $describe = fn (Media $media): string => '<p><img src="https://files.test/'.$media->storage_key.'" alt="Ảnh" /></p>';
    $set = fn (Media $media) => ContentPacks::item($this->folder, 'products.json', 'product:may-mau-a', fn (array $item): array => ['description' => ['vi' => $describe($media)]] + $item);
    $rows = fn (): array => ContentPacks::in($this->siteId, fn (): array => DB::table('mediables')->where('mediable_type', 'product')->where('collection', 'description')
        ->orderBy('id')->pluck('media_id', 'id')->map(intval(...))->all());

    $set($a);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);
    $first = $rows();
    expect(array_values($first))->toBe([$a->id]);

    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)->and($rows())->toBe($first);

    $set($b);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)->and(array_values($rows()))->toBe([$b->id]);
    $product = ContentPacks::in($this->siteId, fn (): Product => Product::query()->where('id', DB::table('mediables')->where('media_id', $b->id)->value('mediable_id'))->firstOrFail());
    expect(ContentPacks::in($this->siteId, fn (): ?string => $product->translationFor('vi')?->description))->toBe($describe($b));

    // the backup of the last load holds the row it replaced
    $backups = collect(File::allFiles(ContentPacks::backups($this->folder)))->sortBy(fn ($f): string => $f->getFilename())->map(fn ($f): string => (string) gzdecode($f->getContents()))->implode("\n");
    expect($backups)->toMatch('/"collection":"description"[^}]*"media_id":'.$a->id.',[^}]*"mediable_type":"product"/');
});
