<?php

use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Categories\BandEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\LayoutForStorage;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Theme\Rendering\RichHtml;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Fixtures\StorefrontCards;

/*
 * A picture named by a formatted text is one of this website's library, whatever the markup it was
 * sent in and whichever road stores it: the ids judged are those of the HTML that is stored
 * (EntryProseBody::forStorage), on the written body, a layout, a shared block and a category's band;
 * the builder's preview frame refuses what a save refuses.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    StorefrontCards::pinMediaConfig();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $this->foreign = (int) poIn(2, fn (): Media => StorefrontCards::media('anh-site-khac'))->id;
    $this->own = poIn(1, fn (): Media => StorefrontCards::media('anh-cua-minh'));
    $this->member = User::factory()->create();
    poIn(1, fn () => grantRole($this->member, 'po-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'media.view', 'taxonomies.manage']));
    app(TeamContext::class)->forget();
    $this->member = $this->member->fresh();
});

function poIn(int $site, Closure $callback): mixed
{
    return app(Tenancy::class)->enter($site, $callback);
}

/** @return list<array{type: string, props: array{html: string}}> */
function poText(string $html): array
{
    return [['type' => 'richtext_html', 'props' => ['html' => $html]]];
}

function poEntry(User $by): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => poText('<p>Cũ</p>')]]);

    return $entry;
}

/** The one formatted text stored by a road: the last html of $table.$column's JSON, read past the models. */
function poStored(string $table, string $column, array $where): ?string
{
    $raw = DB::connection('pgsql_admin')->table($table)->where($where)->value($column);
    $html = null;
    $decoded = is_string($raw) ? (array) json_decode($raw, true) : [];
    array_walk_recursive($decoded, function (mixed $value, int|string $key) use (&$html): void {
        if ($key === 'html') {
            $html = $value;
        }
    });

    return $html;
}

/**
 * Send $html through $road as the browser does: whether the save was refused, and what is stored after it.
 *
 * @return array{refused: bool, stored: string|null}
 */
function poSave(string $road, string $html, User $member): array
{
    $other = ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']];
    $editor = $road === 'shared block' ? blockLibraryUser(1, 'editor') : $member;

    [$refused, $table, $column, $where] = poIn(1, function () use ($road, $html, $member, $editor, $other): array {
        if ($road === 'written body' || $road === 'layout') {
            $entry = poEntry($member);
            $page = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid]);
            $road === 'written body'
                ? $page->set('bodyHtml', $html)
                : $page->call('addBlock', 'cta')->set('blocks', [$other, ...poText($html)]);
            $page->call('save');

            return [$page->errors()->isNotEmpty(), 'entry_translations', 'body', ['entry_id' => $entry->id]];
        }
        if ($road === 'shared block') {
            $block = ContentBlock::query()->create(['key' => 'po-khoi', 'name' => 'Khối', 'region' => 'inline', 'status' => 'draft']);
            $page = Livewire::actingAs($editor)->test(BlockEditor::class, ['ulid' => $block->ulid])->set('blocks', [$other, ...poText($html)])->call('save');

            return [$page->errors()->isNotEmpty(), 'content_block_translations', 'body', ['content_block_id' => $block->id]];
        }

        $root = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin tức']));
        ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        /** @var Taxonomy $category */
        $category = app(CreateTaxonomy::class)->handle('post_cat', $root, new TaxonomyData(names: ['vi' => 'Tuyển dụng']));
        $page = Livewire::actingAs($member)->test(BandEditor::class, ['ulid' => $category->ulid, 'slot' => 'after_list'])->set('blocks', [$other, ...poText($html)])->call('save');

        return [$page->errors()->isNotEmpty(), 'taxonomies', 'meta', ['id' => $category->id]];
    });

    // read past the models once the request's transaction has ended
    return ['refused' => $refused, 'stored' => poStored($table, $column, $where)];
}

/** $markup with the ids it names put in. */
function poMarkup(string $markup, int|string $own, int|string $foreign): string
{
    return strtr($markup, ['@own' => (string) $own, '@foreign' => (string) $foreign]);
}

dataset('save roads', ['written body', 'layout', 'shared block', 'category band']);

dataset('markup naming another website\'s picture', [
    'well formed' => ['<p>Ảnh</p><img data-media-id="@foreign" alt="">'],
    'a stray quote after an own picture' => ['<p>Ảnh</p><img data-media-id="@own" alt=""><img data-media-id="@foreign" \'>'],
    'an unquoted value' => ['<p>Ảnh</p><img data-media-id="@foreign" alt=it\'s>'],
    'a tag never closed' => ['<p>Ảnh</p><img data-media-id="@foreign"'],
    'a character the sanitizer removes' => ["<p>Ảnh</p><\u{FFFE}img data-media-id=\"@foreign\">"],
    'inside a caption' => ['<figure><img data-media-id="@own" alt=""><figcaption>Chú <img data-media-id="@foreign" alt=x\'y></figcaption></figure>'],
    'inside a video frame' => ['<p>Ảnh</p><iframe src="https://www.youtube.com/embed/abc"><img data-media-id="@foreign" alt=x\'y></iframe>'],
]);

it('never stores another website\'s picture, whatever markup names it', function (string $road, string $markup): void {
    $result = poSave($road, poMarkup($markup, $this->own->id, $this->foreign), $this->member);

    expect((string) $result['stored'])->not->toContain('"'.$this->foreign.'"');
    // a frame's own content may be dropped by the sanitizer: then nothing is named and nothing refused
    if (! str_contains($markup, '<iframe')) {
        expect($result['refused'])->toBeTrue()
            ->and($result['stored'])->toBeIn([null, '<p>Cũ</p>']);
    }
})->with('save roads')->with('markup naming another website\'s picture');

it('draws no preview of a text a save refuses', function (string $markup): void {
    $ulid = poIn(1, fn (): string => poEntry($this->member)->ulid);
    $html = poMarkup($markup, $this->own->id, $this->foreign);

    $this->actingAs($this->member)->post("http://a.test/admin/content/{$ulid}/builder-preview", [
        'locale' => 'vi', 'title' => 'Giới thiệu', 'nonce' => '0123456789abcdef0123456789abcdef',
        'blocks' => json_encode(poText($html), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ])->assertStatus(422);
})->with([
    'a stray quote' => ['<p>Ảnh</p><img data-media-id="@own" alt=""><img data-media-id="@foreign" \'>'],
    'an unquoted value' => ['<p>Ảnh</p><img data-media-id="@foreign" alt=it\'s>'],
    'a tag never closed' => ['<p>Ảnh</p><img data-media-id="@foreign"'],
    'a character the sanitizer removes' => ["<p>Ảnh</p><\u{FFFE}img data-media-id=\"@foreign\">"],
]);

it('keeps this website\'s pictures, Trash included, with their texts, sizes and places', function (string $road): void {
    [$trashed, $urls] = poIn(1, function (): array {
        $trashed = StorefrontCards::media('anh-thung-rac');
        $trashed->delete();
        $prose = app(EntryProseBody::class);

        return [$trashed, ['own' => e($prose->editorUrl($this->own->storage_key)), 'trashed' => e($prose->editorUrl($trashed->storage_key))]];
    });

    $result = poSave($road, '<p>Ảnh &amp; chữ</p><IMG SRC="'.$urls['own'].'" ALT="Máy > 5 trục" DATA-SIZE="md" data-align="left">'
        .'<figure><img src="'.$urls['trashed'].'" alt="Hai &quot;nháy&quot;"><figcaption>Chú thích</figcaption></figure>'
        .'<p>Cuối<br></p><img data-media-id="'.$this->own->id.'" alt="">', $this->member);

    expect($result)->toBe(['refused' => false, 'stored' => '<p>Ảnh &amp; chữ</p><img data-media-id="'.$this->own->id.'" alt="Máy &gt; 5 trục" data-size="md" data-align="left" />'
        .'<figure><img data-media-id="'.$trashed->id.'" alt="Hai &quot;nháy&quot;" /><figcaption>Chú thích</figcaption></figure>'
        .'<p>Cuối<br /></p><img data-media-id="'.$this->own->id.'" alt="" />']);
})->with('save roads');

it('refuses a picture of another website beside words only, never storing an empty body instead', function (string $road): void {
    $result = poSave($road, '<img src="https://example.com/anh.png" alt="">', $this->member);

    expect($result['refused'])->toBeTrue()->and($result['stored'])->toBeIn([null, '<p>Cũ</p>']);
})->with('save roads');

it('lets a library address decide over the id sent with it', function (): void {
    poIn(1, function (): void {
        $second = StorefrontCards::media('anh-thu-hai');
        $prose = app(EntryProseBody::class);
        $address = e($prose->editorUrl($second->storage_key));

        // another picture of this website, and one of another website: the address names the picture
        foreach ([$this->own->id, $this->foreign] as $id) {
            expect($prose->forStorage('<img data-media-id="'.$id.'" src="'.$address.'" alt="">'))
                ->toBe(['html' => '<img data-media-id="'.$second->id.'" alt="" />', 'foreign' => 0]);
        }
        // an address of the library's form that is no picture of this website is foreign, whatever the id
        expect($prose->forStorage('<img data-media-id="'.$this->own->id.'" src="https://files.test/khac/library/x-0123456789ab.webp" alt="">')['foreign'])->toBe(1);
    });
});

it('takes no contact icon drawn as an SVG into a text, by its id or its address', function (string $road): void {
    [$icon, $address] = poIn(1, function (): array {
        $icon = StorefrontCards::media('bieu-tuong');
        $icon->update(['mime' => 'image/svg+xml']);

        return [$icon, e(app(EntryProseBody::class)->editorUrl($icon->storage_key))];
    });
    foreach (['data-media-id="'.$icon->id.'"', 'src="'.$address.'"'] as $named) {
        expect(poIn(1, fn (): array => app(EntryProseBody::class)->forStorage('<p>Ảnh</p><img '.$named.' alt="">')))->toMatchArray(['foreign' => 1]);
    }

    $result = poSave($road, '<p>Ảnh</p><img data-media-id="'.$icon->id.'" alt="">', $this->member);
    expect($result['refused'])->toBeTrue()->and($result['stored'])->toBeIn([null, '<p>Cũ</p>']);
})->with('save roads');

it('counts each picture that is not this website\'s once', function (): void {
    poIn(1, function (): void {
        $html = '<img data-media-id="'.$this->own->id.'" alt=""><img data-media-id="'.$this->foreign.'" alt="">'
            .'<img data-media-id="'.$this->foreign.'" alt=it\'s><img src="https://example.com/a.png" alt=""><img data-media-id="99999999999999999999" alt="">';

        expect(app(EntryProseBody::class)->forStorage($html)['foreign'])->toBe(4);
    });
});

it('counts a picture whose id is no number the library can hold', function (): void {
    poIn(1, function (): void {
        $stored = app(EntryProseBody::class)->forStorage('<p>a</p><img data-media-id="99999999999999999999" alt=it\'s>');

        expect($stored['html'])->toContain('data-media-id="99999999999999999999"')
            ->and($stored['foreign'])->toBe(1);
    });
});

it('looks pictures up within this website, besides the rows the database shows it', function (): void {
    poIn(1, function (): void {
        $prose = app(EntryProseBody::class);
        $address = e($prose->editorUrl($this->own->storage_key));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $prose->forStorage('<img src="'.$address.'" alt=""><img data-media-id="'.$this->foreign.'" alt="">');
        $lookups = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'from "media"')));
        DB::disableQueryLog();
        DB::flushQueryLog();

        expect($lookups)->toHaveCount(2)->each->toContain('"media"."site_id" = ?');
    });
});

it('returns text the casts store unchanged, so what was judged is what is stored', function (string $html): void {
    poIn(1, function () use ($html): void {
        $stored = app(EntryProseBody::class)->forStorage(poMarkup($html, $this->own->id, $this->foreign));

        expect($stored['foreign'])->toBe(0)
            ->and(app(RichTextSanitizer::class)->cms($stored['html']))->toBe($stored['html'])
            ->and(array_diff(RichHtml::imageIds($stored['html']), [(int) $this->own->id]))->toBe([]);
    });
})->with([
    'words only' => ['<p onclick="x()">Chữ <b>đậm</b></p><script>1</script>'],
    'a picture' => ['<p>a</p><img data-media-id="@own" alt=it\'s>'],
    'a picture left open' => ['<p>a</p><img data-media-id="@own"'],
    'a table and a video' => ['<table><tr><td style="width:50%">1</td></tr></table><div class="video-embed"><iframe src="https://www.youtube.com/embed/abc" allowfullscreen></iframe></div><img data-media-id="@own" alt="">'],
    'a tag written as words' => ['<p>&lt;img data-media-id="@foreign"&gt;</p>'],
]);

it('looks the pictures up in one media query, whatever their number, and in none for words only', function (): void {
    poIn(1, function (): void {
        $prose = app(EntryProseBody::class);
        $urls = array_map(fn (int $i): string => e($prose->editorUrl(StorefrontCards::media("nhieu-{$i}")->storage_key)), range(1, 5));
        $sent = fn (array $sources): string => '<p>x</p>'.implode('', array_map(fn (string $src): string => '<img src="'.$src.'" alt="">', $sources));

        expect(countQueries(fn () => $prose->forStorage('<p>Chỉ có chữ</p>')))->toBe(0);
        $one = countQueries(fn () => $prose->forStorage($sent([$urls[0]])));
        expect($one)->toBe(countQueries(fn () => Media::withTrashed()->whereIn('storage_key', ['x'])->pluck('id', 'storage_key')))
            ->and(countQueries(fn () => $prose->forStorage($sent($urls))))->toBe($one)
            ->and(countQueries(fn () => $prose->forStorage('<img data-media-id="'.$this->own->id.'" alt="">')))->toBe($one);
    });
});

it('looks the pictures of a layout\'s texts up together, judging each text on its own', function (): void {
    poIn(1, function (): void {
        $prose = app(EntryProseBody::class);
        $layout = app(LayoutForStorage::class);
        $sent = [];
        $stored = [];
        foreach (range(1, 5) as $i) {
            $picture = StorefrontCards::media("khoi-{$i}");
            $sent["b{$i}"] = "<p>{$i}</p>".'<img src="'.e($prose->editorUrl($picture->storage_key)).'" alt="">';
            $stored["b{$i}"] = "<p>{$i}</p>".'<img data-media-id="'.$picture->id.'" alt="" />';
        }
        $blocks = fn (array $htmls): array => array_merge(...array_map(poText(...), array_values($htmls)));

        $one = countQueries(fn () => $layout->blocks($blocks(['b1' => $sent['b1']])));
        expect($one)->toBeGreaterThan(0)
            ->and(countQueries(fn () => $layout->blocks($blocks($sent))))->toBe($one)
            ->and($layout->blocks($blocks($sent)))->toBe($blocks($stored));

        // and back to the editor's form, each text its own pictures
        $shown = $prose->allForEditor($stored);
        expect(array_keys($shown))->toBe(array_keys($stored))
            ->and(countQueries(fn () => $prose->allForEditor($stored)))->toBe($one);
        foreach ($stored as $key => $html) {
            expect($shown[$key])->toBe($prose->forEditor($html));
        }

        // another website's picture is counted in the text that names it, by address or by id, and only there
        $judged = $prose->allForStorage([...$stored, 'theirs' => '<img data-media-id="'.$this->foreign.'" alt="">', 'none' => '<p>Chữ</p>', 'long' => str_repeat('a', EntryProseBody::MAX_SENT_BYTES + 1)]);
        expect(array_filter(array_map(fn (array $text): int => $text['foreign'], $judged)))->toBe(['theirs' => 1])
            ->and($judged['none']['html'])->toBe('<p>Chữ</p>');
        expect(fn () => $layout->blocks([...$blocks($sent), ...poText('<img src="https://example.com/a.png" alt="">')]))->toThrow(ValidationException::class);
        expect($prose->allForStorage([]))->toBe([])->and($prose->allForEditor([]))->toBe([]);
    });
});

it('refuses a text too long for a body on every road before looking anything up', function (string $road): void {
    $long = str_repeat('<img data-media-id="'.$this->own->id.'" alt="">', 12_000);
    expect(strlen($long))->toBeGreaterThan(EntryProseBody::MAX_SENT_BYTES);
    poIn(1, function () use ($long): void {
        expect(countQueries(fn () => app(EntryProseBody::class)->forStorage($long)))->toBe(0);
    });

    $result = poSave($road, $long, $this->member);

    expect($result['refused'])->toBeTrue()->and($result['stored'])->toBeIn([null, '<p>Cũ</p>']);
})->with('save roads');

it('refuses a text of words too long for a body instead of emptying it', function (string $text): void {
    $result = poSave('written body', $text, $this->member);

    expect($result)->toBe(['refused' => true, 'stored' => '<p>Cũ</p>']);
})->with([
    'a text the tag stripper would empty' => ['<'.str_repeat('chữ ', 90_000)],
    'more characters than a body may hold' => [str_repeat('<b>', 60_000)],
]);

it('looks nothing up for a layout with more blocks or more text than a body may hold', function (): void {
    poIn(1, function (): void {
        $layout = app(LayoutForStorage::class);
        $picture = '<img data-media-id="'.$this->foreign.'" alt="">';
        $many = array_fill(0, ValidPageJson::MAX_BLOCKS + 1, poText($picture)[0]);
        $heavy = array_fill(0, 4, poText($picture.'<p>'.str_repeat('x', 90_000).'</p>')[0]);

        foreach ([$many, $heavy] as $blocks) {
            // handed back as sent: every road then refuses it with the body rule's own message
            expect(countQueries(fn () => $layout->blocks($blocks)))->toBe(0);
            expect(validator(['blocks' => $layout->blocks($blocks)], ['blocks' => [app(ValidPageJson::class)]])->fails())->toBeTrue();
        }
    });
});

it('names no picture outside a website', function (): void {
    expect(app(EntryProseBody::class)->forStorage('<img data-media-id="'.$this->own->id.'" alt="">')['foreign'])->toBe(1)
        ->and(app(EntryProseBody::class)->forStorage('<img data-media-id="'.$this->foreign.'" alt=it\'s>')['foreign'])->toBe(1);
});
