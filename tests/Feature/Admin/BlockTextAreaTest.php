<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Entries\EntryBodyLines;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Support\TemplateSamples;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Support\JobPosting;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Theme\Rendering\ArticleToc;
use App\Modules\Theme\Rendering\BlockRenderer;
use App\Modules\Theme\Seo\DescriptionFallback;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The text of «Giới thiệu» and «Văn bản» is one formatted text in one writing area. A block saved with plain
 * paragraphs opens as the same text formatted: nothing is written until its body really changes, and then
 * the text alone is stored. Whatever road a text comes by, only the simple marks are kept.
 */
beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function blockTextMember(): User
{
    $user = User::factory()->create();
    grantRole($user, 'block-text-editor', ['entries.view', 'entries.create', 'entries.edit.any']);

    return $user->fresh() ?? $user;
}

/** @param list<array<string, mixed>> $blocks */
function blockTextPage(User $by, array $blocks): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $entry->fresh() ?? $entry;
}

/** @return list<array<string, mixed>> */
function blockTextOld(): array
{
    return [
        ['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'paragraphs' => ["Dòng một & <b>hai</b>\nDòng ba", 'Đoạn **hai**']]],
        ['type' => 'richtext', 'props' => ['heading' => 'Quy trình', 'paragraphs' => ['Có **chữ đậm**']]],
    ];
}

function blockTextOpen(User $member, Entry $page): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->call('openBuilder');
}

/** The stored body, as the row holds it. */
function blockTextStored(Entry $page): string
{
    return (string) EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'vi')->toBase()->value('body');
}

/** @param array<string, mixed> $props */
function blockTextDrawn(string $type, array $props): string
{
    return app(BlockRenderer::class)->render(['blocks' => [['type' => $type, 'props' => $props]]]);
}

it('opens old paragraphs as one formatted text, escaped, and writes nothing by it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $page = blockTextPage($member, blockTextOld());
        $stored = blockTextStored($page);

        $c = blockTextOpen($member, $page);

        expect($c->get('blocks.0.props'))->toMatchArray(['html' => '<p>Dòng một &amp; &lt;b&gt;hai&lt;/b&gt;<br />Dòng ba</p><p>Đoạn **hai**</p>'])->not->toHaveKey('paragraphs')
            ->and($c->get('blocks.1.props.html'))->toBe('<p>Có <strong>chữ đậm</strong></p>')
            ->and(blockTextStored($page))->toBe($stored)
            ->and($c->html())->not->toContain('props.paragraphs');
    });
});

it('keeps the stored form when the text is untouched, and stores the text alone once the body changes', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $page = blockTextPage($member, blockTextOld());
        $stored = blockTextStored($page);

        blockTextOpen($member, $page)->set('excerpt', 'Tóm tắt mới')->call('save')->assertHasNoErrors();
        expect(blockTextStored($page))->toBe($stored);

        blockTextOpen($member, $page)->set('blocks.0.props.html', '<p>Mới</p>')->call('save')->assertHasNoErrors();
        $blocks = json_decode(blockTextStored($page), true)['blocks'];

        expect($blocks[0]['props']['html'])->toBe('<p>Mới</p>')
            ->and($blocks[1]['props']['html'])->toBe('<p>Có <strong>chữ đậm</strong></p>')
            ->and($blocks[0]['props'])->not->toHaveKey('paragraphs')
            ->and($blocks[1]['props'])->not->toHaveKey('paragraphs');
    });
});

it('stores only the simple marks, from the editor and from any other write', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $page = blockTextPage($member, blockTextOld());
        $sent = '<h2 style="color:red">Lớn</h2><p onclick="x()" class="y">a <a href="javascript:x()">b</a></p><img src=x onerror=alert(1)><script>alert(1)</script><table><tbody><tr><td>ô</td></tr></tbody></table>';

        blockTextOpen($member, $page)->set('blocks.0.props.html', $sent)->call('save')->assertHasNoErrors();
        $props = $page->translations()->firstOrFail()->body['blocks'][0]['props'];
        expect($props['html'])->toStartWith('<p>Lớn</p><p>a <a>b</a></p>')->toContain('ô')
            ->not->toMatch('/<(?!\/?(?:p|a)\b)|style|class|onclick|javascript|alert/');

        // straight through the model, with old paragraphs beside it
        $page->translations()->firstOrFail()->update(['body' => ['blocks' => [['type' => 'about', 'props' => ['html' => $sent, 'paragraphs' => ['cũ']]]]]]);
        expect($page->translations()->firstOrFail()->body['blocks'][0]['props'])->toBe(['html' => $props['html']]);
    });
});

it('cleans once more at print a text that holds more than the simple marks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        expect(blockTextDrawn('richtext', ['html' => '<h2>A</h2><p style="color:#ff0000;">b</p>']))->toContain('<p>A</p>')->toContain('<p>b</p>')->not->toContain('style=');
    });
});

it('prints an old block byte for byte as before', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $about = blockTextDrawn('about', ['heading' => 'H', 'paragraphs' => ['Một & hai', 'Ba']]);
        $letter = blockTextDrawn('about', ['variant' => 'letter', 'paragraphs' => ['Kính gửi', 'Thân', 'Tên', 'Chức vụ']]);
        $text = blockTextDrawn('richtext', ['heading' => 'H', 'paragraphs' => ["a **b**\nc", 'd']]);

        expect($about)->toContain("        <h2 class=\"about__heading\">H</h2>\n                            <p class=\"about__paragraph\">Một &amp; hai</p>\n                    <p class=\"about__paragraph\">Ba</p>\n                    </div>\n    </section>")
            ->and($letter)->toContain("<p class=\"about__paragraph about__paragraph--greeting\">Kính gửi</p>\n                    <p class=\"about__paragraph\">Thân</p>\n                    <div class=\"about__signature\"><p class=\"about__signer\">Tên</p><p class=\"about__signer-role\">Chức vụ</p></div>")
            ->and($text)->toContain("            <h2>H</h2>\n                <p>a <strong>b</strong><br>c</p>\n            <p>d</p>\n    </section>");
    });
});

it('prints a formatted text with the classes its paragraphs always had, and a letter with greeting and signature', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        expect(blockTextDrawn('about', ['html' => '<p>a</p><ul><li>b</li></ul>']))->toContain('<div class="about__text"><p class="about__paragraph">a</p><ul><li>b</li></ul></div>')
            ->and(blockTextDrawn('about', ['variant' => 'letter', 'html' => '<p>Kính gửi</p><p>Thân</p><p>Tên</p><p>Chức vụ</p>']))
            ->toContain('<p class="about__paragraph about__paragraph--greeting">Kính gửi</p><p class="about__paragraph">Thân</p></div>')
            ->toContain('<div class="about__signature"><p class="about__signer">Tên</p><p class="about__signer-role">Chức vụ</p></div>')
            ->and(blockTextDrawn('richtext', ['html' => '<p>a</p>', 'paragraphs' => ['cũ']]))->toContain('<p>a</p>')->not->toContain('cũ')
            ->and(blockTextDrawn('about', ['html' => '']))->not->toContain('about__text');
    });
});

it('lists the texts of these blocks in «Soạn thảo» with the panel\'s own bar and link row, and the way back to the panel', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $html = blockTextOpen($member, blockTextPage($member, blockTextOld()))->html();
        // «Soạn thảo» alone: the panel, printed after it, has the same bars
        $prose = substr($html, (int) strpos($html, 'data-pb-prose'));
        $end = strpos($prose, 'id="pb-right"');
        expect($end)->toBeInt();
        $prose = substr($prose, 0, (int) $end);

        expect($prose)->toContain('data-pv-card data-pv-i="0"', 'data-pv-card data-pv-i="1"', 'data-pv-simple')
            ->not->toContain('data-pv-cmd="h2"', 'data-pv-del=');
        preg_match_all('/data-pv-cmd="(\w+)"/', $prose, $bars);
        expect($bars[1])->toBe([...$bar = ['bold', 'italic', 'ul', 'ol', 'link'], ...$bar])
            ->and(preg_match_all('/<button[^>]*x-on:click="closeProse\(([01]), true\)"[^>]*data-pv-panel="\1"/', $prose))->toBe(2)
            ->and(substr_count($prose, '<span class="tx__say">'.__('entries.pb.tx_panel').'</span>'))->toBe(2)
            ->and(substr_count($prose, 'data-pv-link '))->toBe(2);
    });
});

it('offers one formatted text to a translation, and still the paragraphs of a block that has only them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $translation = app(BlockLayoutTranslation::class);
        $segments = $translation->segments(['blocks' => [
            ['id' => 'a', 'type' => 'about', 'props' => ['html' => '<p>Mới</p>', 'paragraphs' => ['cũ']]],
            ['id' => 'b', 'type' => 'richtext', 'props' => ['paragraphs' => ['Một']]],
        ]]);

        expect($segments)->toBe([
            ['id' => 'a.html', 'type' => 'html', 'text' => '<p>Mới</p>'],
            ['id' => 'b.paragraphs.0', 'type' => 'textarea', 'text' => 'Một'],
        ]);
    });
});

it('puts a page template in with its texts formatted, and still knows their sample words', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $c = blockTextOpen($member, blockTextPage($member, []));
        $c->call('applyPageTemplate', 'template:policy-page', 'append', $c->get('layoutVersion'));
        $texts = array_values(array_filter($c->get('blocks'), static fn (array $b): bool => in_array($b['type'], ['about', 'richtext'], true)));

        expect($texts)->not->toBeEmpty();
        foreach ($texts as $block) {
            expect($block['props'])->not->toHaveKey('paragraphs')->and($block['props']['html'])->toStartWith('<p>');
        }

        $samples = app(TemplateSamples::class);
        $err = json_decode((string) file_get_contents(base_path('database/page-templates/sample-registry.json')), true);
        $known = collect($err['err'])->first(static fn (string $text): bool => str_contains($text, 'thiết kế và gia công đồ gá'));
        $said = str_replace(TemplateSamples::BRAND, TemplateSamples::brand(), $known);
        $block = static fn (string $words): array => [['type' => 'about', 'props' => ['html' => '<p>Mở đầu</p><p>'.e($words).'</p>']]];
        expect($samples->count($block($said)))->toBe(1)
            ->and($samples->count($block($said.' Đã sửa.')))->toBe(0)
            ->and($samples->count($block('Gọi '.collect($err['placeholders'])->first(static fn (string $slot): bool => $slot !== '').' nhé')))->toBe(1);
    });
});

it('holds the change of a live page cleaned, and writes no change for a page only opened and saved', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $author = User::factory()->create();
        grantRole($author, 'block-text-author', ['entries.view', 'entries.create', 'entries.edit.any']);
        $publisher = User::factory()->create();
        grantRole($publisher, 'block-text-publisher', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = blockTextPage($publisher, blockTextOld());
        app(PublishEntry::class)->handle($page, 'vi', $publisher->fresh());
        $stored = blockTextStored($page);
        $versions = EntryRevision::query()->where('entry_id', $page->id)->count();
        $change = static fn (): ?EntryDraft => EntryDraft::query()->where('entry_id', $page->id)->first();

        blockTextOpen($author->fresh(), $page)->call('save')->assertHasNoErrors();
        expect($change())->toBeNull()->and(EntryRevision::query()->where('entry_id', $page->id)->count())->toBe($versions);

        blockTextOpen($author->fresh(), $page)->set('blocks.0.props.html', '<p>Mới<img src=x onerror=alert(1)></p><script>alert(1)</script>')->call('save')->assertHasNoErrors();
        $held = json_encode($change()?->content);

        expect($held)->toContain('<p>M')->not->toContain('onerror')->not->toContain('<script')->not->toContain('alert(1)')->not->toContain('paragraphs')
            ->and(blockTextStored($page))->toBe($stored);
    });
});

it('reads a formatted text for the contents list, the description and a job posting', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $props = ['heading' => 'Quy trình', 'html' => '<p>Tuyển thợ tiện <strong>lành nghề</strong> làm tại xưởng.</p><h3>Nhỏ</h3><ul><li>Ca ngày</li></ul>'];
        $html = blockTextDrawn('richtext', $props);
        $job = app(JobPosting::class)->forPost(
            (new Entry)->forceFill(['type' => 'post', 'meta' => []]),
            (new EntryTranslation)->forceFill(['title' => 'Thợ tiện', 'excerpt' => null, 'body' => ['blocks' => [['type' => 'richtext', 'props' => $props]]]]),
            'job', 'https://a.test/tho-tien', ['name' => 'Xưởng Mẫu', 'address_line' => '12 Đường Số 1', 'province' => 'Hà Nội'],
        );

        expect(array_column(ArticleToc::numbered($html.blockTextDrawn('richtext', ['heading' => 'Cam kết', 'html' => '<p>a</p>']))['items'], 'label'))->toBe(['Quy trình', 'Cam kết'])
            ->and(DescriptionFallback::fromHtml($html, 'Tên trang'))->toBe('Tuyển thợ tiện lành nghề làm tại xưởng.')
            ->and($job['ld']['description'] ?? null)->toBe('Tuyển thợ tiện lành nghề làm tại xưởng.');
    });
});

/** The first of the old blocks, «Giới thiệu», as the form holds it. */
function blockTextShown(): string
{
    return '<p>Dòng một &amp; &lt;b&gt;hai&lt;/b&gt;<br />Dòng ba</p><p>Đoạn **hai**</p>';
}

/** The value the last call returned. */
function blockTextReturned(Testable $c): mixed
{
    return $c->effects['returns'][0] ?? null;
}

/*
 * Blocks kept anywhere while their text was still plain paragraphs enter the form with the text in its
 * writing area: nothing hides, and typing replaces only what is shown.
 */
it('gives back whole a text kept on the device as plain paragraphs, and a save keeps it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $page = blockTextPage($member, [['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]]);

        $c = blockTextOpen($member, $page)->call('restoreKept', ['blocks' => blockTextOld()]);
        expect($c->get('blocks.0.props.html'))->toBe(blockTextShown())
            ->and($c->get('blocks.0.props'))->not->toHaveKey('paragraphs')
            ->and($c->html())->toContain(e(blockTextShown()));

        $c->set('blocks.0.props.html', blockTextShown().'<p>Thêm</p>')->call('save')->assertHasNoErrors();
        expect(blockTextStored($page))->not->toContain('paragraphs')
            ->and(json_decode(blockTextStored($page), true)['blocks'][0]['props']['html'])->toBe(blockTextShown().'<p>Thêm</p>');
    });
});

it('puts a block copied with plain paragraphs, and a step of «Hoàn tác» that holds them, in with the text formatted', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $page = blockTextPage($member, []);
        Cache::put('builder-clip:1:'.$member->id, ['name' => 'Giới thiệu', 'block' => blockTextOld()[0]], now()->addHour());

        $c = blockTextOpen($member, $page)->call('pasteBlock')->assertHasNoErrors();
        expect($c->get('blocks.0.props.html'))->toBe(blockTextShown())->and($c->get('blocks.0.props'))->not->toHaveKey('paragraphs');

        $c->call('restoreLayout', json_encode(blockTextOld()), $c->get('layoutVersion'));
        expect($c->get('blocks'))->toHaveCount(2)
            ->and($c->get('blocks.0.props.html'))->toBe(blockTextShown())
            ->and($c->get('blocks.0.props'))->not->toHaveKey('paragraphs');
    });
});

it('restores a version saved with plain paragraphs, and shows no difference where the text is the same', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $page = blockTextPage($member, blockTextOld());
        app(RecordEntryRevision::class)->forLocale($page, $page->translationFor('vi'), RevisionKind::Edit, $member);
        $version = EntryRevision::query()->where('entry_id', $page->id)->firstOrFail();

        $c = blockTextOpen($member, $page)->call('loadRevisions')->call('viewRevision', $version->ulid);
        expect(array_filter(array_column($c->get('revView')['lines'], 'differs')))->toBe([])->and($c->get('revView')['gone'])->toBe([]);

        $c->set('blocks.0.props.html', '<p>Mới</p>')->call('save')->assertHasNoErrors();
        $c->call('loadRevisions')->call('askRestore', $version->ulid)->call('restoreRevision')->assertReturned(true);
        expect($c->get('blocks.0.props.html'))->toBe(blockTextShown())->and($c->get('blocks.0.props'))->not->toHaveKey('paragraphs');
    });
});

it('reads the words of a block the same from plain paragraphs and from the formatted text, its heading first', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $lines = static fn (array $props): array => app(EntryBodyLines::class)->blockLines([['type' => 'about', 'props' => $props]]);

        expect($lines(['paragraphs' => ['Đoạn một']]))->toBe($lines(['html' => '<p>Đoạn một</p>']))
            ->and($lines(['paragraphs' => ['Đoạn một']])[0]['t'])->toContain('Đoạn một')
            // the database hands the shorter key back first
            ->and($lines(['html' => '<p>Đoạn một</p>', 'heading' => 'Tên']))->toBe($lines(['heading' => 'Tên', 'paragraphs' => ['Đoạn một']]));
    });
});

it('keeps what a form opened before the change shows and sends', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $page = blockTextPage($member, []);
        $c = blockTextOpen($member, $page);
        // a request of a form whose state still is plain paragraphs, with the fields it sends
        $sent = static function (array $fields) use ($c): array {
            $form = $c->instance();
            $form->blocks = blockTextOld();
            $form->hydrateEditsBlockList();
            foreach ($fields as $name => $value) {
                $state = ['blocks' => $form->blocks];
                data_set($state, $name, $value);
                $form->blocks = $state['blocks'];
                $form->updatedEditsBlockList($name);
            }

            return array_map(static fn (array $block): array => array_diff_key($block['props'], ['heading' => true]), $form->blocks);
        };
        $second = ['html' => '<p>Có <strong>chữ đậm</strong></p>'];

        expect($sent([]))->toBe([['html' => blockTextShown()], $second])
            ->and($sent(['blocks.0.props.paragraphs.0' => 'Sửa một', 'blocks.0.props.paragraphs.1' => 'Sửa hai']))->toBe([['html' => '<p>Sửa một</p><p>Sửa hai</p>'], $second])
            ->and($sent(['blocks.0.props.paragraphs.1' => 'Sửa hai']))->toBe([['html' => '<p>Dòng một &amp; &lt;b&gt;hai&lt;/b&gt;<br />Dòng ba</p><p>Sửa hai</p>'], $second]);

        // a list sent beside a formatted text says nothing
        $c->set('blocks', [['type' => 'about', 'props' => ['html' => '<p>Mới</p>']]])->set('blocks.0.props.paragraphs.0', 'cũ');
        expect($c->get('blocks.0.props'))->toBe(['html' => '<p>Mới</p>']);
    });
});

it('opens a shared block saved with plain paragraphs with its text formatted', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function (): void {
        $member = User::factory()->create();
        grantRole($member, 'block-text-library', ['blocks.manage', 'entries.view', 'entries.create', 'entries.edit.any']);
        $block = ContentBlock::query()->create(['key' => 'gioi-thieu', 'name' => 'Giới thiệu', 'region' => 'inline', 'status' => 'draft']);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => blockTextOld()]]);

        $c = Livewire::actingAs($member->fresh())->test(BlockEditor::class, ['ulid' => $block->ulid]);
        expect($c->get('blocks.0.props.html'))->toBe(blockTextShown())->and($c->get('blocks.0.props'))->not->toHaveKey('paragraphs');
    });
});

it('knows each block of a shared block by an id while the form is open, and stores, counts and copies none', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function (): void {
        $member = User::factory()->create();
        grantRole($member, 'block-text-ids', ['blocks.manage', 'entries.view', 'entries.create', 'entries.edit.any']);
        $block = ContentBlock::query()->create(['key' => 'gioi-thieu', 'name' => 'Giới thiệu', 'region' => 'inline', 'status' => 'draft']);
        $same = ['type' => 'about', 'props' => ['html' => '<p>Một</p>', 'heading' => 'A']];
        // an id a layout does hold is its own and stays as it is
        $held = ['id' => 'khoi-co-san'] + $same;
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [$same, $same, $held]]]);
        $row = static fn (): string => (string) ContentBlockTranslation::query()->where('content_block_id', $block->id)->toBase()->value('body');
        $before = $row();

        $c = Livewire::actingAs($member->fresh())->test(BlockEditor::class, ['ulid' => $block->ulid]);
        $ids = array_column($c->get('blocks'), 'form_id');
        expect(array_unique($ids))->toHaveCount(3)->and($row())->toBe($before);
        // opened and saved as it is: nothing is unsaved and nothing changes in the row
        $c->assertViewHas('changes', 0)->assertSeeHtml($ids[0])->call('save')->assertHasNoErrors();
        expect($row())->toBe($before);
        // two blocks that say the same trade places: each keeps its id, and nothing is unsaved
        $c->call('moveUp', 1)->assertViewHas('changes', 0);
        expect(array_column($c->get('blocks'), 'form_id'))->toBe([$ids[1], $ids[0], $ids[2]]);
        $c->call('removeBlock', 0)->call('addBlock', 'about');
        $now = array_column($c->get('blocks'), 'form_id');
        expect(array_slice($now, 0, 2))->toBe([$ids[0], $ids[2]])->and($ids)->not->toContain($now[2]);

        // a copy holds none, and what is put in from it is a block of its own
        $c->call('copyBlock', 0)->assertHasNoErrors();
        expect(json_encode(Cache::get('builder-clip:1:'.$member->id)))->toContain('about')->not->toContain('form_id');
        $c->call('pasteBlock')->assertHasNoErrors();
        expect(array_unique(array_column($c->get('blocks'), 'form_id')))->toHaveCount(4);

        $c->call('save')->assertHasNoErrors()->assertViewHas('changes', 0);
        expect($row())->not->toContain('form_id')->toContain('khoi-co-san');
        // «Thoát không lưu» reads the saved layout again
        $c->call('removeBlock', 0)->assertViewHas('changes', 1)->call('resetChanges')->assertViewHas('changes', 0);
    });
});

it('says which block the written text of a page became, and which block became the written text', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $text = ['type' => 'richtext_html', 'props' => ['html' => '<p>Bài viết</p>']];
        $page = blockTextPage($member, [$text]);
        $before = blockTextStored($page);
        $c = blockTextOpen($member, $page)->assertSet('prose', true);

        // another text with a block above it: the written text is the second one
        $c->call('addBlock', 'richtext_html', 0)->assertSet('prose', false)->assertSet('bodyHtml', '');
        expect($c->get('blocks.1.props.html'))->toBe('<p>Bài viết</p>')->and($c->get('proseId'))->toBe($c->get('blocks.1.id'));

        // «Hoàn tác» back to the written text, and «Làm lại»
        $two = (string) json_encode($c->get('blocks'));
        $id = $c->get('blocks.1.id');
        $c->call('removeBlock', 0, null, true)->assertSet('prose', true)->assertSet('proseId', $id);
        $c->call('restoreLayout', $two, $c->get('layoutVersion'))->assertSet('prose', false)->assertSet('blocks.1.id', $id)->assertSet('proseId', $id);
        $c->call('restoreLayout', (string) json_encode([$text]), $c->get('layoutVersion'))->assertSet('prose', true);
        expect($c->get('proseId'))->not->toBe('');

        // the other text stays when the first one goes
        $c->call('restoreLayout', $two, $c->get('layoutVersion'));
        $other = $c->get('blocks.0.id');
        $c->call('removeBlock', 1, null, true)->assertSet('prose', true)->assertSet('proseId', $other);
        expect(blockTextStored($page))->toBe($before);

        // a page with nothing written yet: the new empty text is where one writes on
        $blank = tap(Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]),
            static fn (Entry $entry) => $entry->translations()->create(['locale' => 'vi', 'title' => 'Trống', 'slug' => 'trong', 'status' => 'draft', 'body' => ['blocks' => []]]));
        $full = static fn (string $type, ?string $second = null): string => (string) json_encode([
            ['type' => $type, 'props' => ['html' => '<p>Có chữ</p>']],
            ...($second === null ? [['type' => 'cta', 'props' => ['heading' => 'A']]] : [['type' => $type, 'props' => ['html' => $second]]]),
        ]);
        foreach (['richtext_html', 'richtext'] as $type) {
            $empty = blockTextOpen($member, $blank)->call('addBlock', $type);
            expect($empty->get('proseId'))->not->toBe('')->toBe($empty->get('blocks.0.id'), $type);
            // «Hoàn tác» to the empty text, then «Làm lại»
            $id = $empty->get('proseId');
            $added = (string) json_encode($empty->get('blocks'));
            $empty->call('restoreLayout', '[]', $empty->get('layoutVersion'))->assertSet('prose', true)->assertSet('proseId', '')
                ->call('restoreLayout', $added, $empty->get('layoutVersion'));
            expect($empty->get('proseId'))->toBe($id, $type);
            // a text with words of its own is never written over; the empty one beside it is the one
            $empty->call('restoreLayout', '[]', $empty->get('layoutVersion'))->call('restoreLayout', $full($type), $empty->get('layoutVersion'))->assertSet('proseId', '');
            $empty->call('restoreLayout', '[]', $empty->get('layoutVersion'))->call('restoreLayout', $full($type, ''), $empty->get('layoutVersion'));
            expect($empty->get('proseId'))->toBe($empty->get('blocks.1.id'), $type);
            // two empty texts, one of each kind: the first
            $empty->call('restoreLayout', '[]', $empty->get('layoutVersion'))->call('restoreLayout', (string) json_encode([
                ['type' => $type, 'props' => ['html' => '']],
                ['type' => $type === 'richtext' ? 'richtext_html' : 'richtext', 'props' => ['html' => '']],
            ]), $empty->get('layoutVersion'));
            expect($empty->get('proseId'))->not->toBe('')->toBe($empty->get('blocks.0.id'), $type);
        }
    });
});

it('builds and updates a language version from «Mã trang» of a page saved with plain paragraphs', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => false, 'is_default' => false]);
        $member = blockTextMember();
        $page = blockTextPage($member, blockTextOld());
        $vi = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi'])->call('pageCode');
        $answer = static fn (string $about): string => str_replace(['Dòng một', 'Có '], [$about, 'Has '], blockTextReturned($vi)['text']);

        $en = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])->call('applyPageCode', $answer('Line one'));
        expect(blockTextReturned($en)['ok'])->toBeTrue()
            ->and($en->get('blocks.0.props.html'))->toStartWith('<p>Line one')
            ->and($en->get('blocks.0.props'))->not->toHaveKey('paragraphs')
            ->and($en->get('blocks.1.props.html'))->toStartWith('<p>Has ');

        $en->call('applyPageCode', $answer('First line'));
        expect(blockTextReturned($en)['tone'])->toBe('ok')->and($en->get('blocks.0.props.html'))->toStartWith('<p>First line');
    });
});

it('marks the panel\'s area apart from the cards of «Soạn thảo», with the state of each button and a word for one that cannot start', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $html = blockTextOpen($member, blockTextPage($member, blockTextOld()))->html();

        expect(substr_count($html, 'data-tx-card '))->toBe(2)
            ->and(substr_count($html, 'data-pv-card '))->toBe(2)
            ->and($html)->toMatch('/<button[^>]*class="tx__b"[^>]*aria-pressed="false"[^>]*data-pv-cmd="bold"/')
            ->toMatch('/data-bs-lazy-error>\s*<p[^>]*role="alert"[^>]*>.*?<span>'.preg_quote(__('entries.pb.tx_failed'), '/').'/s')
            ->toContain(">Dòng một &amp; &lt;b&gt;hai&lt;/b&gt;\nDòng ba\nĐoạn **hai**</div>");
    });
});

it('prints the words inside each area for as long as its engine has not started, and leaves the hidden fields to the browser in a redraw', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $html = blockTextOpen($member, blockTextPage($member, blockTextOld()))->html();

        expect($html)->toMatch('/<div class="tx__area" wire:ignore data-pv-area[^>]*>\s*(?:<!--.*?-->\s*)*<div class="whitespace-pre-line[^>]*>Dòng một &amp; &lt;b&gt;hai&lt;\/b&gt;\nDòng ba\nĐoạn \*\*hai\*\*<\/div>/')
            // the two areas of the panel and the two cards of «Soạn thảo»
            ->and(preg_match_all('/<input[^>]*data-pv-sync/', $html))->toBe(4)
            ->and(preg_match_all('/<input type="hidden" wire:ignore\.self data-pv-sync wire:model="blocks\.[01]\.props\.html">/', $html))->toBe(4);
    });
});

it('gives the area one bar with names and keys, a link row shut until asked for, and one line of help that is no live region', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = blockTextMember();
        $html = blockTextOpen($member, blockTextPage($member, blockTextOld()))->html();
        $area = substr($html, (int) strpos($html, 'data-tx-card '));
        $area = substr($area, 0, (int) strpos($area, 'data-bs-lazy-error'));
        preg_match_all('/data-pv-cmd="(\w+)" title="([^"]+)" aria-label="([^"]+)"/', $area, $tools, PREG_SET_ORDER);
        $line = substr($area, (int) strpos($area, 'data-pv-line'));

        expect(array_map(fn (array $t): array => array_slice($t, 1), $tools))->toBe([
            ['bold', 'Đậm (Ctrl+B)', 'Đậm'], ['italic', 'Nghiêng (Ctrl+I)', 'Nghiêng'],
            ['ul', 'Danh sách chấm', 'Danh sách chấm'], ['ol', 'Danh sách số', 'Danh sách số'],
            ['link', 'Liên kết (Ctrl+K)', 'Liên kết'],
        ])
            ->and($area)->toMatch('/<button[^>]*data-pv-open="0"[^>]*>.*?<span class="tx__say">Mở khung lớn<\/span>/s')
            ->toMatch('/<div class="tx__lk"[^>]*wire:ignore data-pv-link hidden>/')
            ->toMatch('/<label class="sr-only" for="([^"]+)">Địa chỉ liên kết<\/label>.*?<input id="\1"[^>]*data-pv-url>/s')
            ->toMatch('/<p[^>]*role="alert"[^>]* data-pv-link-bad="data-pv-link-bad" hidden="hidden"[^>]*>.*?<span>'.preg_quote(__('entries.btn_err_url_unsafe'), '/').'<\/span><\/p>/s')
            ->and($line)->toContain('<span data-pv-say="enter">Nhấn Enter để sang đoạn mới.</span>', '<span data-pv-say="more" hidden>', '<span data-pv-say="chosen" hidden>')
            ->not->toContain('aria-live', 'role="status"')
            ->and($html)->toContain('&quot;pick&quot;:&quot;Hãy bôi đen chữ cần gắn liên kết trước.&quot;');
        // each row's field has a name of its own
        preg_match_all('/<input id="([^"]+)"[^>]*data-pv-url>/', $html, $ids);
        expect($ids[1])->toHaveCount(4)->and(array_unique($ids[1]))->toHaveCount(4);
    });
});
