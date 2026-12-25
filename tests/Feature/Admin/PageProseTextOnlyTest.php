<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\StorefrontCards;

/*
 * A page made only of text (design 07, «Soạn thảo» for text pages): text blocks — formatted text and the
 * older plain text — that share one look, led by at most one page band, open in «Soạn thảo» as one
 * document; the band is kept as it is, first in «Trình dựng», and stored in front of the text. Any other
 * block, or text blocks of different looks, keep the page in «Trình dựng» with the lock in «Soạn thảo».
 */

/** A draft page of the current site whose vi body is $blocks. */
function textPage(User $by, array $blocks, string $type = 'page'): Entry
{
    $entry = Entry::query()->create(['type' => $type, 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Chính sách bảo mật', 'slug' => 'chinh-sach-bao-mat', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $entry;
}

/** @return list<array<string, mixed>> */
function textPageBlocks(Entry $entry): array
{
    return $entry->fresh()?->translationFor('vi')?->body['blocks'] ?? [];
}

function textPageBand(): array
{
    return ['type' => 'page_header', 'props' => ['title' => 'Chính sách bảo mật', 'subtitle' => 'Cách chúng tôi bảo vệ thông tin của bạn', 'pattern' => 'on']];
}

/** @return list<array{type: string, props: array<string, mixed>}> the privacy page of the An Vinh pack, shortened: a band and $n plain-text blocks */
function privacyPage(int $n): array
{
    $blocks = [textPageBand()];
    foreach (range(1, $n) as $i) {
        $blocks[] = ['type' => 'richtext', 'props' => ['heading' => "Mục {$i}", 'paragraphs' => ["Đoạn {$i}"]]];
    }

    return $blocks;
}

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    StorefrontCards::pinMediaConfig();
    $this->editor = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($this->editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'media.view']));
});

it('opens a page band and plain-text blocks in «Soạn thảo» as one document, the band first in «Trình dựng»', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $entry = textPage($this->editor, privacyPage(11));

        $c = Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', true)
            ->assertSet('converted', true)
            ->assertSet('blocks', [])
            ->assertSeeHtml('data-rte="bodyHtml"')
            ->assertDontSee('Trang này gồm')
            // the band leads «Trình dựng»; the text is the one row after it
            ->assertSeeHtml('data-prose-head')
            ->assertSeeInOrder(['Băng tiêu đề trang', 'Chính sách bảo mật'])
            // the text row's own label, not the editor toolbar's «Đoạn văn»
            ->assertSeeHtml('<span class="text-small font-semibold text-text">Đoạn văn</span>')
            ->assertSee('Bố cục trang · 2 khối')
            // the conversion is not an unsaved change of the person's
            ->assertViewHas('changes', 0);

        $html = implode('', array_map(fn (int $i): string => "<h2>Mục {$i}</h2><p>Đoạn {$i}</p>", range(1, 11)));
        expect($c->get('bodyHtml'))->toBe($html)
            ->and($c->get('proseHead'))->toMatchArray(textPageBand())
            ->and($c->get('proseHead')['id'] ?? null)->toBeString();
    });
});

it('saves the band as it is and the text as one formatted-text block, and opens them the same way again', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $old = privacyPage(3);
        $entry = textPage($this->editor, $old);

        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->set('bodyHtml', '<h2>Mục 1</h2><p>Đoạn đã sửa &amp; <b>đậm</b></p>')
            ->call('save')
            ->assertHasNoErrors();

        $stored = textPageBlocks($entry);
        expect(array_column($stored, 'type'))->toBe(['page_header', 'richtext_html'])
            // the stored JSON keeps its own key order
            ->and($stored[0]['props'])->toEqual(textPageBand()['props'])
            ->and($stored[1]['props'])->toBe(['html' => '<h2>Mục 1</h2><p>Đoạn đã sửa &amp; <b>đậm</b></p>']);
        // the old body is kept first, so the history can bring it back
        $revision = EntryRevision::query()->where('entry_id', $entry->id)->sole();
        expect($revision->kind)->toBe(RevisionKind::Baseline)
            ->and($revision->snapshot['body'])->toEqual(['blocks' => $old]);

        $again = Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', true)
            ->assertSet('converted', false)
            ->assertSet('bodyHtml', '<h2>Mục 1</h2><p>Đoạn đã sửa &amp; <b>đậm</b></p>');
        expect($again->get('proseHead'))->toMatchArray(textPageBand())
            ->and($again->get('proseHead')['id'])->toBe($stored[0]['id']);

        // saved again unchanged: the same two blocks, the same band
        $again->call('save')->assertHasNoErrors();
        expect(textPageBlocks($entry))->toBe($stored);
    });
});

it('turns a heading or paragraph that holds markup into inert text, through the sanitizer of formatted text', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $entry = textPage($this->editor, [
            textPageBand(),
            ['type' => 'richtext', 'props' => ['heading' => '<script>alert(1)</script>Điều khoản', 'paragraphs' => ['<img src=x onerror="alert(2)"> & <a href="javascript:alert(3)">bấm</a>']]],
        ]);

        $old = textPageBlocks($entry);

        // the paragraph is read as formatted text (SectionText), so it comes in as the sanitizer spells it: a
        // quote between words is written plain, as every save stores it
        $shown = '<h2>&lt;script&gt;alert(1)&lt;/script&gt;Điều khoản</h2><p>&lt;img src=x onerror="alert(2)"&gt; &amp; &lt;a href="javascript:alert(3)"&gt;bấm&lt;/a&gt;</p>';
        $opened = Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', true)
            ->assertSet('bodyHtml', $shown)
            ->assertViewHas('changes', 0)
            ->assertDontSeeHtml('<script>alert(1)');
        // opening writes nothing: the stored text is the one it was, with no version of it kept
        expect(textPageBlocks($entry))->toBe($old)
            ->and(EntryRevision::query()->where('entry_id', $entry->id)->count())->toBe(0);
        $opened->call('save')->assertHasNoErrors();

        $html = textPageBlocks($entry)[1]['props']['html'];
        // what was shown is what the save stores, so opening it again finds no change either
        expect($html)->toBe($shown);
        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('bodyHtml', $shown)
            ->assertSet('converted', false)
            ->assertViewHas('changes', 0);
        expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;Điều khoản')
            ->not->toContain('<script')
            ->not->toContain('<img')
            ->not->toContain('<a ')
            // the would-be tag is words on the page: its quotes are plain text inside it
            ->toContain('&lt;img src=x onerror=')
            ->toContain('&lt;a href=');
    });
});

it('opens formatted-text blocks of one look in «Soạn thảo», with or without a band', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $look = ['bg' => 'tint'];
        $only = textPage($this->editor, [
            ['type' => 'richtext_html', 'props' => $look + ['html' => '<p>Một</p>']],
            ['type' => 'richtext_html', 'props' => $look + ['html' => '<p>Hai</p>']],
        ]);
        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $only->ulid])
            ->assertSet('prose', true)
            ->assertSet('proseHead', null)
            ->assertSet('proseLook', $look)
            ->assertSet('bodyHtml', '<p>Một</p><p>Hai</p>')
            ->assertSet('converted', true);

        $banded = textPage($this->editor, [textPageBand(), ['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ</p>']], ['type' => 'richtext', 'props' => ['paragraphs' => ['Thêm']]]]);
        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $banded->ulid])
            ->assertSet('prose', true)
            ->assertSet('bodyHtml', '<p>Chữ</p><p>Thêm</p>');
    });
});

it('keeps the look the merged text blocks share with the page, and gives it back to the block when «Trình dựng» opens', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        // every look prop the blocks share (StyleProps::RESERVED), in the order EntryProseBody::look() gives
        $look = ['anchor_id' => 'chinh-sach', 'bg' => 'tint', 'spacing_bottom' => 'l', 'spacing_top' => 'xl', 'width' => 'narrow'];
        $entry = textPage($this->editor, [
            textPageBand(),
            ['type' => 'richtext', 'props' => ['heading' => 'Mục 1', 'paragraphs' => ['Đoạn 1']] + $look],
            ['type' => 'richtext_html', 'props' => $look + ['html' => '<p>Đoạn 2</p>']],
        ]);
        $html = '<h2>Mục 1</h2><p>Đoạn 1</p><p>Đoạn 2</p>';

        // merged into one document: the shared look is held with it
        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', true)
            ->assertSet('converted', true)
            ->assertSet('bodyHtml', $html)
            ->assertSet('proseLook', $look)
            ->call('save')
            ->assertHasNoErrors();

        // saved with the page: the one formatted-text block carries the look
        $stored = textPageBlocks($entry);
        expect(array_column($stored, 'type'))->toBe(['page_header', 'richtext_html'])
            ->and($stored[1]['props'])->toEqual($look + ['html' => $html]);

        // opened again: still one document of that look, nothing to convert
        $again = Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', true)
            ->assertSet('converted', false)
            ->assertSet('bodyHtml', $html)
            ->assertSet('proseLook', $look);

        // «Trình dựng»: the text block gets exactly that look back, its own panel shows it
        $again->call('openBuilder')->assertSet('prose', false);
        $blocks = $again->get('blocks');
        expect(array_column($blocks, 'type'))->toBe(['page_header', 'richtext_html'])
            ->and($blocks[1]['props'])->toEqual($look + ['html' => $html])
            ->and(EntryProseBody::look($blocks[1]['props']))->toBe($look);

        // closed and saved unchanged: the same stored body
        $again->call('closeBuilder')
            ->assertSet('prose', true)
            ->assertSet('proseLook', $look)
            ->call('save')
            ->assertHasNoErrors();
        expect(textPageBlocks($entry))->toEqual($stored);
    });
});

it('keeps a page with any other block, or text blocks of different looks, in «Trình dựng»', function (array $blocks): void {
    app(Tenancy::class)->enter(1, function () use ($blocks): void {
        $entry = textPage($this->editor, $blocks);

        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', false)
            ->assertSet('proseHead', null)
            ->assertSet('converted', false)
            ->assertSee('Trang này gồm '.count($blocks).' khối')
            ->assertSee('Xem bố cục trang')
            ->assertDontSeeHtml('data-rte="bodyHtml"')
            ->call('save')
            ->assertHasNoErrors();

        expect(array_column(textPageBlocks($entry), 'type'))->toBe(array_column($blocks, 'type'));
    });
})->with([
    'another block' => [[textPageBand(), ['type' => 'richtext', 'props' => ['paragraphs' => ['Chữ']]], ['type' => 'cta', 'props' => ['heading' => 'Liên hệ']]]],
    'different looks' => [[textPageBand(), ['type' => 'richtext', 'props' => ['paragraphs' => ['Một'], 'bg' => 'tint']], ['type' => 'richtext_html', 'props' => ['html' => '<p>Hai</p>']]]],
    'a band alone' => [[textPageBand()]],
    'two bands' => [[textPageBand(), textPageBand(), ['type' => 'richtext', 'props' => ['paragraphs' => ['Chữ']]]]],
    'a band further down' => [[['type' => 'richtext', 'props' => ['paragraphs' => ['Chữ']]], textPageBand()]],
]);

it('leaves a post led by a band in «Trình dựng» (a post has no outline to show the band in)', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $entry = textPage($this->editor, privacyPage(2), 'post');

        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', false)
            ->assertSet('proseHead', null);
    });
});

it('opens «Trình dựng» on the band and the text, and writes the text again when it closes on them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $entry = textPage($this->editor, privacyPage(2));

        $c = Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid]);
        $head = $c->get('proseHead');
        $html = $c->get('bodyHtml');

        $c->call('openBuilder')
            ->assertSet('prose', false)
            ->assertSet('proseHead', null)
            ->assertSet('bodyHtml', '')
            // opening the other editor is not an edit
            ->assertViewHas('changes', 0);
        $blocks = $c->get('blocks');
        expect(array_column($blocks, 'type'))->toBe(['page_header', 'richtext_html'])
            ->and($blocks[0])->toBe($head)
            ->and($blocks[1]['props'])->toBe(['html' => $html]);

        // the band's own form is the builder's: a change of it is kept when the builder closes
        $c->set('blocks.0.props.title', 'Chính sách quyền riêng tư')
            ->call('closeBuilder')
            ->assertSet('prose', true)
            ->assertSet('blocks', [])
            ->assertSet('bodyHtml', $html)
            ->assertDispatched('admin-editor-set-html');
        expect($c->get('proseHead')['props']['title'])->toBe('Chính sách quyền riêng tư');

        $c->call('save')->assertHasNoErrors();
        $stored = textPageBlocks($entry);
        expect(array_column($stored, 'type'))->toBe(['page_header', 'richtext_html'])
            ->and($stored[0]['props']['title'])->toBe('Chính sách quyền riêng tư');
    });
});

it('stays in «Trình dựng» when the builder closes on a layout that is not text only', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $entry = textPage($this->editor, privacyPage(1));

        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->call('openBuilder')
            ->call('addBlock', 'cta')
            ->call('closeBuilder')
            ->assertSet('prose', false)
            ->call('save')
            ->assertHasNoErrors();

        expect(array_column(textPageBlocks($entry), 'type'))->toBe(['page_header', 'richtext_html', 'cta']);
    });
});

it('takes the band off its first row and keeps the text', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $entry = textPage($this->editor, privacyPage(1));

        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->call('removeBlock', 0)
            ->assertSet('proseHead', null)
            ->assertSet('prose', true)
            ->assertSet('bodyHtml', '<h2>Mục 1</h2><p>Đoạn 1</p>')
            ->assertDontSeeHtml('data-prose-head')
            ->call('save')
            ->assertHasNoErrors();

        expect(array_column(textPageBlocks($entry), 'type'))->toBe(['richtext_html']);
    });
});

it('lets no member without the right to edit open or close the builder or take the band off', function (string $call, array $args): void {
    $ulid = app(Tenancy::class)->enter(1, fn (): string => textPage($this->editor, privacyPage(2))->ulid);

    app(Tenancy::class)->enter(1, function () use ($ulid, $call, $args): void {
        $c = Livewire::actingAs($this->editor->fresh())->test(Editor::class, ['ulid' => $ulid])->assertSet('prose', true);

        Role::findByName('editor')->syncPermissions(['entries.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $c->call($call, ...$args)->assertForbidden();
        expect(textPageBlocks(Entry::query()->where('ulid', $ulid)->sole()))->toEqual(privacyPage(2))
            ->and(EntryRevision::query()->count())->toBe(0);
    });
})->with([
    'openBuilder' => ['openBuilder', []],
    'closeBuilder' => ['closeBuilder', []],
    'removeBlock' => ['removeBlock', [0]],
]);

it('opens a text-only page in the same number of queries whatever the number of its blocks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $written = textPage($this->editor, [['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ</p>']]]);
        $one = textPage($this->editor, privacyPage(1));
        $eleven = textPage($this->editor, privacyPage(11));
        $user = $this->editor->fresh();

        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $written->ulid]); // warm the per-process caches
        $countWritten = countQueries(fn () => Livewire::actingAs($user)->test(Editor::class, ['ulid' => $written->ulid]));
        $countOne = countQueries(fn () => Livewire::actingAs($user)->test(Editor::class, ['ulid' => $one->ulid]));
        $countEleven = countQueries(fn () => Livewire::actingAs($user)->test(Editor::class, ['ulid' => $eleven->ulid]));

        // the band and the text cost no query beyond a written body's
        expect($countOne)->toBe($countWritten)
            ->and($countEleven)->toBe($countOne);
    });
});

it('counts taking the band off as an unsaved change, so the page warns and saves it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $entry = textPage($this->editor, privacyPage(1));

        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertViewHas('changes', 0)
            ->call('removeBlock', 0)
            ->assertViewHas('changes', 1)
            ->assertSet('blocksChanged', 1);
    });
});

it('keeps the old body as a revision when the builder closes on blocks that become one text', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $old = [
            ['type' => 'cta', 'props' => []],
            ['type' => 'richtext', 'props' => ['heading' => 'Mục 1', 'paragraphs' => ['Đoạn 1']]],
            ['type' => 'richtext', 'props' => ['heading' => 'Mục 2', 'paragraphs' => ['Đoạn 2']]],
        ];
        $entry = textPage($this->editor, $old);

        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', false)
            ->call('removeBlock', 0)
            ->call('closeBuilder')
            ->assertSet('prose', true)
            ->assertSet('converted', true)
            ->call('save')
            ->assertHasNoErrors();

        expect(array_column(textPageBlocks($entry), 'type'))->toBe(['richtext_html'])
            ->and(EntryRevision::query()->where('entry_id', $entry->id)->where('kind', RevisionKind::Baseline)->exists())->toBeTrue();
    });
});

it('opens a language version quietly when its block was made from a text block that the written source merged away', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true]);
        $first = BlockIds::fresh();
        $second = BlockIds::fresh();
        $entry = textPage($this->editor, [
            ['id' => $first, 'type' => 'richtext_html', 'props' => ['html' => '<p>Một</p>']],
            ['id' => $second, 'type' => 'richtext_html', 'props' => ['html' => '<p>Hai</p>']],
        ]);
        // made from the SECOND source block, which opening the Vietnamese version folds into the first
        $entry->translations()->create(['locale' => 'en', 'title' => 'Privacy', 'slug' => 'privacy', 'status' => 'draft', 'body' => ['blocks' => [
            ['id' => BlockIds::fresh(), 'src' => $second, 'type' => 'richtext_html', 'props' => ['html' => '<p>English text</p>']],
        ]]]);

        Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid])
            ->assertSet('prose', true)
            ->assertSet('converted', true);

        // opening the merge saved nothing, so the English version is not older than its source
        $en = Livewire::actingAs($this->editor->fresh())
            ->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'en'])
            ->assertHasNoErrors()
            ->assertSet('bodyHtml', '<p>English text</p>')
            ->assertViewHas('langBar', function (array $bar): bool {
                $kinds = collect($bar)->pluck('kind', 'code')->all();

                // «outdated» is decided by the saved times only, never by `src`: the English version is on the
                // bar and counted as written, not as older than its source
                return in_array($kinds['en'] ?? null, ['saved', 'partial'], true);
            });
        $en->call('save')->assertHasNoErrors();

        $stored = $entry->fresh()?->translationFor('en')?->body['blocks'] ?? [];
        expect($stored)->toHaveCount(1)
            ->and($stored[0]['props']['html'])->toContain('English text');
    });
});
