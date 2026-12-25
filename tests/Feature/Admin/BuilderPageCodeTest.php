<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\PageCode;
use App\Modules\Admin\Support\Locales;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Theme\Rendering\BlockRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Mã trang (chữ để dịch)» of the full-screen builder (board 27, owner 03/12/2026) and the stable block
 * ids it stands on.
 *
 * - Every block of a page body carries an `id` (BlockIds) and, when made from another language's
 *   block, `src`. A body saved before ids existed gets them when the editor opens it (the same ids on
 *   every opening, by place), and the next save stores them. A copy, a new block or a ready-made one
 *   gets a new id; moving a block keeps it; «Hoàn tác» and a save keep them. The storefront ignores both.
 * - The drawer copies this version's text as `[#segment] text` lines, and takes the AI tool's answer
 *   back: in the version it came from (same: text replaced in place), into an empty version (create:
 *   the source's saved layout, `src` set), or into one that has blocks (update: only blocks of the same
 *   source change). A report says what it would do before anything changes.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

const BPC_ID = '/\A[a-z0-9][a-z0-9_-]{5,39}\z/';

/** A member of site 1 who may edit pages; call inside site 1's tenancy. */
function bpcMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any']): User
{
    $user = User::factory()->create();
    grantRole($user, 'bpc-'.md5(implode(',', $permissions)), $permissions);

    return $user->fresh() ?? $user;
}

/** A draft page of site 1 with a VI body and, when given, an EN body. */
function bpcPage(User $by, array $vi, ?array $en = null): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu-'.Str::lower(Str::random(6)), 'status' => 'draft', 'body' => ['blocks' => $vi]]);
    if ($en !== null) {
        $entry->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about-'.Str::lower(Str::random(6)), 'status' => 'draft', 'body' => ['blocks' => $en]]);
    }

    return $entry->fresh() ?? $entry;
}

function bpcEnglish(): void
{
    SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => false, 'is_default' => false]);
}

function bpcCta(string $heading, string $text = '', array $own = []): array
{
    return $own + ['type' => 'cta', 'props' => ['heading' => $heading, 'text' => $text]];
}

function bpcOpen(User $member, Entry $page, string $locale = 'vi'): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => $locale]);
}

/** The value the last call returned. */
function bpcReturned(Testable $c): mixed
{
    return $c->effects['returns'][0] ?? null;
}

/** The export's segment lines, id => text. */
function bpcSegments(string $export): array
{
    $out = [];
    foreach (explode("\n", $export) as $line) {
        if (preg_match('/^\[#([^\]]+)\] (.*)$/u', $line, $m) === 1) {
            $out[$m[1]] = $m[2];
        }
    }

    return $out;
}

/** An AI tool's answer: the export's header, each line through $fn. */
function bpcAnswer(string $export, callable $fn): string
{
    $lines = explode("\n", $export);
    $out = [$lines[0], $lines[1], ''];
    foreach (bpcSegments($export) as $id => $text) {
        $out[] = "[#{$id}] ".$fn($text, $id);
    }

    return implode("\n", $out);
}

it('gives every block an id on opening, the same on every opening, and stores it with the next save that writes the body', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpcMember();
        $page = bpcPage($member, [bpcCta('A'), bpcCta('B')]);

        $ids = array_column(bpcOpen($member, $page)->get('blocks'), 'id');
        expect($ids)->toHaveCount(2)
            ->and($ids[0])->toMatch(BPC_ID)->and($ids[1])->toMatch(BPC_ID)->and($ids[0])->not->toBe($ids[1])
            ->and(array_column(bpcOpen($member, $page)->get('blocks'), 'id'))->toBe($ids);

        // ids alone are not a change: a save of the same page writes no body (SanitizedPageBody::compare)
        bpcOpen($member, $page)->set('title', 'Giới thiệu mới')->call('save')->assertHasNoErrors();
        expect(EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'vi')->firstOrFail()->body['blocks'][0])->not->toHaveKey('id');

        $c = bpcOpen($member, $page);
        $c->set('blocks.0.props.heading', 'A mới')->call('save')->assertHasNoErrors();
        $stored = EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'vi')->firstOrFail()->body['blocks'];
        expect(array_column($stored, 'id'))->toBe($ids)
            ->and(array_column(bpcOpen($member, $page)->get('blocks'), 'id'))->toBe($ids);
    });
});

it('replaces a malformed or repeated id and drops a malformed source id', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpcMember();
        $page = bpcPage($member, [
            bpcCta('A', own: ['id' => 'BAD ID']),
            bpcCta('B', own: ['id' => 'keep-me-1', 'src' => '<script>']),
            bpcCta('C', own: ['id' => 'keep-me-1', 'src' => 'source-01']),
        ]);

        $blocks = bpcOpen($member, $page)->get('blocks');
        expect($blocks[0]['id'])->toMatch(BPC_ID)->not->toBe('BAD ID')
            ->and($blocks[1]['id'])->toBe('keep-me-1')->and($blocks[1])->not->toHaveKey('src')
            ->and($blocks[2]['id'])->toMatch(BPC_ID)->not->toBe('keep-me-1')
            ->and($blocks[2]['src'])->toBe('source-01');

        // a value the browser writes into the form is checked again by the save (one that writes the body)
        $c = bpcOpen($member, $page);
        $c->set('blocks.0.id', 'x')->set('blocks.1.src', 'NOT OK')->set('blocks.2.props.heading', 'C mới')->call('save')->assertHasNoErrors();
        $stored = EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'vi')->firstOrFail()->body['blocks'];
        expect($stored[0]['id'])->toMatch(BPC_ID)->not->toBe('x')
            ->and($stored[1])->not->toHaveKey('src');
    });
});

it('gives a copy and a new block a new id, and keeps every id when blocks move', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpcMember();
        $page = bpcPage($member, [bpcCta('A', own: ['id' => 'block-a1', 'src' => 'source-a']), bpcCta('B', own: ['id' => 'block-b1'])]);
        $c = bpcOpen($member, $page);

        $c->call('duplicateBlock', 0);
        $blocks = $c->get('blocks');
        expect($blocks[1]['props']['heading'])->toBe('A')
            ->and($blocks[1]['id'])->toMatch(BPC_ID)->not->toBe('block-a1')
            ->and($blocks[1])->not->toHaveKey('src')
            ->and($blocks[0]['id'])->toBe('block-a1');

        $c->call('addBlock', 'cta', 0);
        $new = $c->get('blocks')[0]['id'];
        expect($new)->toMatch(BPC_ID)->not->toBeIn(array_column($blocks, 'id'));

        $before = array_column($c->get('blocks'), 'id');
        $c->call('moveDown', 0);
        $after = array_column($c->get('blocks'), 'id');
        expect($after)->toBe([$before[1], $before[0], $before[2], $before[3]]);
    });
});

it('keeps the ids through «Hoàn tác» and a save and reload', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpcMember();
        $page = bpcPage($member, [bpcCta('A'), bpcCta('B')]);
        $c = bpcOpen($member, $page);
        $before = $c->get('blocks');
        $snap = (string) json_encode($before, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $c->call('removeBlock', 0, null, true);
        $c->call('restoreLayout', $snap, $c->get('layoutVersion'));
        expect($c->get('blocks'))->toBe($before);

        $c->call('save')->assertHasNoErrors();
        expect(array_column(bpcOpen($member, $page)->get('blocks'), 'id'))->toBe(array_column($before, 'id'));
    });
});

it('draws the storefront page the same with or without block ids', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $plain = ['blocks' => [bpcCta('Bắt đầu', 'Gọi ngay'), ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Giá?', 'a' => 'Liên hệ']]]]]];
        $withIds = ['blocks' => BlockIds::assign($plain['blocks'])];
        $withIds['blocks'][1]['src'] = 'source-01';

        expect(app(BlockRenderer::class)->render($withIds))->toBe(app(BlockRenderer::class)->render($plain))
            ->and(app(BlockRenderer::class)->render($plain))->toContain('Bắt đầu');
    });
});

it('exports the text as a header, the ask and one line per segment, with the blocks as data', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpcMember();
        $page = bpcPage($member, [
            bpcCta('Bắt đầu', "Dòng một\nDòng   hai", ['id' => 'block-cta']),
            ['id' => 'block-faq', 'type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Giá?', 'a' => '']]]],
        ]);

        $out = bpcReturned(bpcOpen($member, $page)->call('pageCode'));
        $lines = explode("\n", $out['text']);
        expect($lines[0])->toMatch('~^## Mã trang · Giới thiệu · nguồn VI · 2 khối · 4 đoạn · \d\d/\d\d \d\d:\d\d$~u')
            ->and($lines[1])->toBe('# '.__('entries.code.ask'))
            ->and($lines[2])->toBe('')
            ->and(array_slice($lines, 3, 4))->toBe([
                '[#block-cta.heading] Bắt đầu',
                '[#block-cta.text] Dòng một ⏎ Dòng hai',
                '[#block-faq.heading] Hỏi đáp',
                '[#block-faq.items.0.q] Giá?',
            ])
            ->and($out['blocks'])->toBe(2)->and($out['segments'])->toBe(4)
            ->and(json_decode($out['data'], true))->toEqual([
                ['type' => 'cta', 'props' => ['heading' => 'Bắt đầu', 'text' => "Dòng một\nDòng   hai"]],
                ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Giá?', 'a' => '']]]],
            ]);
    });
});

it('offers no block data when a block names a picture by its number', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpcMember();
        $page = bpcPage($member, [['type' => 'hero', 'props' => ['heading' => 'Chào', 'image_url' => 42]]]);

        $out = bpcReturned(bpcOpen($member, $page)->call('pageCode'));
        expect($out['data'])->toBeNull()->and($out['text'])->toContain('] Chào');
    });
});

it('reads a pasted answer: continuation lines, ⏎, comments, stray lines, the source language and the caps', function (): void {
    $raw = "## Page code · A · B · source EN · 3 blocks · 4 segments · 01/12 10:00\r\n"
        ."# Translate…\n"
        ."a line before any segment\n\n"
        ."[#b1.heading] Hello ⏎ world\n"
        ."  wrapped on\n"
        ."- [#b1.text] First\n"
        ."[#b1.text] Last wins\n"
        ."# a comment inside\n";
    $parsed = PageCode::parse($raw);
    expect($parsed['error'])->toBeNull()
        ->and($parsed['source'])->toBe('en')
        ->and($parsed['stray'])->toBe(1)
        ->and($parsed['lines'])->toBe(['b1.heading' => "Hello\nworld\nwrapped on", 'b1.text' => 'Last wins']);

    expect(PageCode::parse("# only a comment\nplain words")['error'])->toBe(PageCode::ERR_NONE)
        ->and(PageCode::parse('[#a.b] '.str_repeat('x', PageCode::MAX_BYTES))['error'])->toBe(PageCode::ERR_TOO_BIG)
        ->and(PageCode::parse(str_repeat("[#a.b] x\n", PageCode::MAX_LINES))['error'])->toBe(PageCode::ERR_TOO_BIG)
        ->and(PageCode::parse(str_repeat("[#a.b] x\n", PageCode::MAX_LINES - 1))['error'])->toBeNull()
        ->and(PageCode::parse('[#a.b] x')['source'])->toBeNull()
        ->and(PageCode::flat("  Một\r\n\r\nHai   ba  "))->toBe('Một ⏎  ⏎ Hai ba');
});

it('replaces the text in place when the answer comes from this version', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpcMember();
        $page = bpcPage($member, [bpcCta('Bắt đầu', 'Gọi ngay'), bpcCta('Liên hệ')]);
        $c = bpcOpen($member, $page);
        $ids = array_column($c->get('blocks'), 'id');
        $answer = bpcAnswer(bpcReturned($c->call('pageCode'))['text'], fn (string $t): string => "Mới: {$t}");

        $check = bpcReturned($c->call('checkPageCode', $answer));
        expect($check)->toBe(['ok' => true, 'tone' => 'ok', 'lines' => ['Thay chữ ngay trên bản '.Locales::label('vi').' · khớp 3/3 đoạn']])
            ->and($c->get('blocks.0.props.heading'))->toBe('Bắt đầu');

        $c->call('applyPageCode', $answer)->assertDispatched('bs-toast');
        expect(array_column($c->get('blocks'), 'id'))->toBe($ids)
            ->and($c->get('blocks.0.props.heading'))->toBe('Mới: Bắt đầu')
            ->and($c->get('blocks.0.props.text'))->toBe('Mới: Gọi ngay')
            ->and($c->get('blocks.1.props.heading'))->toBe('Mới: Liên hệ');
    });
});

it('builds an empty version on the source version’s saved layout, each block made from its source', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        bpcEnglish();
        $member = bpcMember();
        $cat = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $cat->translations()->create(['locale' => 'vi', 'name' => 'Dịch vụ', 'slug' => 'dich-vu']);
        $cat->translations()->create(['locale' => 'en', 'name' => 'Services', 'slug' => 'services']);
        $page = bpcPage($member, [bpcCta('Bắt đầu'), ['type' => 'entry_grid', 'props' => ['heading' => 'Tin mới', 'taxonomy_key' => $cat->ulid, 'limit' => 3]]]);

        // copied from the VI editor that has not saved its ids yet
        $vi = bpcOpen($member, $page);
        $viIds = array_column($vi->get('blocks'), 'id');
        $answer = bpcAnswer(bpcReturned($vi->call('pageCode'))['text'], fn (string $t): string => "[en] {$t}");

        $en = bpcOpen($member, $page, 'en');
        expect(bpcReturned($en->call('checkPageCode', $answer)))->toBe(['ok' => true, 'tone' => 'ok', 'lines' => [
            'Tạo bản '.Locales::label('en').' theo bố cục bản '.Locales::label('vi').': 2 khối · khớp 2/2 đoạn · chuyên mục tự khớp: Dịch vụ → Services',
        ]]);

        $en->call('applyPageCode', $answer);
        $blocks = $en->get('blocks');
        expect(array_column($blocks, 'src'))->toBe($viIds)
            ->and(array_intersect(array_column($blocks, 'id'), $viIds))->toBe([])
            ->and($blocks[0]['props']['heading'])->toBe('[en] Bắt đầu')
            ->and($blocks[1]['props']['taxonomy_key'])->toBe($cat->ulid)
            ->and($blocks[1]['props']['limit'])->toBe(3);

        $en->set('title', 'About')->call('save')->assertHasNoErrors();
        $stored = EntryTranslation::query()->where('entry_id', $page->id)->where('locale', 'en')->firstOrFail()->body['blocks'];
        expect(array_column($stored, 'src'))->toBe($viIds);
    });
});

it('keeps the old text as a version when a paste builds the layout of a version shown converted', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        bpcEnglish();
        $member = bpcMember();
        $page = bpcPage($member, [bpcCta('Bắt đầu')], [
            ['type' => 'richtext', 'props' => ['paragraphs' => ['One']]],
            ['type' => 'richtext', 'props' => ['paragraphs' => ['Two']]],
        ]);
        $answer = bpcAnswer(bpcReturned(bpcOpen($member, $page)->call('pageCode'))['text'], fn (string $t): string => "[en] {$t}");

        $en = bpcOpen($member, $page, 'en')->assertSet('converted', true)->set('bodyHtml', '');
        $en->call('applyPageCode', $answer);
        expect($en->get('blocks.0.props.heading'))->toBe('[en] Bắt đầu');
        $en->call('save')->assertHasNoErrors();

        $kept = EntryRevision::query()->where('entry_id', $page->id)->where('kind', RevisionKind::Baseline->value)->sole();
        expect(array_column($kept->snapshot['body']['blocks'], 'type'))->toBe(['richtext', 'richtext']);
    });
});

it('changes only the text of blocks made from the same source when the version already has blocks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        bpcEnglish();
        $member = bpcMember();
        $page = bpcPage(
            $member,
            [bpcCta('Bắt đầu', 'Gọi ngay', ['id' => 'vi-block-1']), bpcCta('Liên hệ', own: ['id' => 'vi-block-2'])],
            [bpcCta('Own block', own: ['id' => 'en-block-0']), bpcCta('Start', 'Call now', ['id' => 'en-block-1', 'src' => 'vi-block-1'])],
        );
        $answer = bpcAnswer(bpcReturned(bpcOpen($member, $page)->call('pageCode'))['text'], fn (string $t): string => "EN {$t}");

        $en = bpcOpen($member, $page, 'en');
        expect(bpcReturned($en->call('checkPageCode', $answer)))->toBe(['ok' => true, 'tone' => 'ok', 'lines' => [
            'Cập nhật chữ cho 1/2 khối cùng nguồn — bố cục bản '.Locales::label('en').' giữ nguyên · khớp 3/3 đoạn',
        ]]);

        $en->call('applyPageCode', $answer);
        $blocks = $en->get('blocks');
        expect(array_column($blocks, 'id'))->toBe(['en-block-0', 'en-block-1'])
            ->and($blocks[0]['props']['heading'])->toBe('Own block')
            ->and($blocks[1]['props'])->toMatchArray(['heading' => 'EN Bắt đầu', 'text' => 'EN Gọi ngay'])
            ->and($blocks[1]['src'])->toBe('vi-block-1');
    });
});

it('reports missing and unknown lines, keeping the original text for what is missing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpcMember();
        $page = bpcPage($member, [bpcCta('Bắt đầu', 'Gọi ngay', ['id' => 'block-one1']), bpcCta('Liên hệ', own: ['id' => 'block-two2'])]);
        $c = bpcOpen($member, $page);
        $answer = "## Mã trang · Giới thiệu · nguồn VI · 2 khối · 3 đoạn · 01/12 10:00\n"
            ."lời chào lạc\n"
            ."[#block-one1.heading] Start\n"
            ."[#zzzzzz.heading] From another page\n";

        expect(bpcReturned($c->call('checkPageCode', $answer)))->toBe(['ok' => true, 'tone' => 'warn', 'lines' => [
            'Thay chữ ngay trên bản '.Locales::label('vi').' · khớp 1/3 đoạn · 2 đoạn thiếu — giữ chữ gốc, nhớ sửa sau · 2 dòng lạ — bỏ qua',
        ]]);
        $c->call('applyPageCode', $answer);
        expect($c->get('blocks.0.props.heading'))->toBe('Start')
            ->and($c->get('blocks.0.props.text'))->toBe('Gọi ngay')
            ->and($c->get('blocks.1.props.heading'))->toBe('Liên hệ');
    });
});

it('refuses a paste with no lines, one for another page, one with no source layout and one too long, changing nothing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        bpcEnglish();
        $member = bpcMember();
        $page = bpcPage($member, [bpcCta('Bắt đầu', own: ['id' => 'block-one1'])]);
        $c = bpcOpen($member, $page);
        $before = $c->get('blocks');

        $refusals = [
            'Hello, here is your translation.' => __('entries.code.err_none'),
            "[#someother.heading] Hi\n[#another1.text] There" => __('entries.code.err_page'),
            "## Page code · X · source EN · 1 blocks · 1 segments · 01/12 10:00\n[#block-one1.heading] Hi" => __('entries.code.err_source', ['lang' => Locales::label('en')]),
            str_repeat("[#block-one1.heading] Hi\n", PageCode::MAX_LINES + 1) => __('entries.code.err_big', ['kb' => 200, 'lines' => '2.000']),
        ];
        foreach ($refusals as $paste => $why) {
            expect(bpcReturned($c->call('checkPageCode', $paste)))->toBe(['ok' => false, 'tone' => 'error', 'lines' => [$why]]);
            expect(bpcReturned($c->call('applyPageCode', $paste)))->toMatchArray(['ok' => false])
                ->and($c->get('blocks'))->toBe($before);
        }
    });
});

it('names each category of the copy in the new language, and one with no name there, never another site’s', function (): void {
    $foreignKey = app(Tenancy::class)->enter(2, function (): string {
        $cat = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $cat->translations()->create(['locale' => 'vi', 'name' => 'Bí mật B', 'slug' => 'bi-mat-b']);
        $cat->translations()->create(['locale' => 'en', 'name' => 'Secret B', 'slug' => 'secret-b']);

        return $cat->ulid;
    });

    app(Tenancy::class)->enter(1, function () use ($foreignKey): void {
        bpcEnglish();
        $member = bpcMember();
        $own = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $own->translations()->create(['locale' => 'vi', 'name' => 'Tin nội bộ', 'slug' => 'tin-noi-bo']);
        $page = bpcPage($member, [
            ['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'taxonomy_key' => $own->ulid, 'limit' => 3]],
            ['type' => 'entry_grid', 'props' => ['heading' => 'Khác', 'taxonomy_key' => $foreignKey, 'limit' => 3]],
        ]);
        $answer = bpcAnswer(bpcReturned(bpcOpen($member, $page)->call('pageCode'))['text'], fn (string $t): string => "EN {$t}");

        $report = bpcReturned(bpcOpen($member, $page, 'en')->call('checkPageCode', $answer));
        expect($report['tone'])->toBe('warn')
            ->and($report['lines'][1])->toBe('Chuyên mục chưa có tên '.Locales::label('en').': Tin nội bộ, '.strtoupper($foreignKey).' — khối đó sẽ trống ở bản này.')
            ->and(implode(' ', $report['lines']))->not->toContain('Bí mật')->not->toContain('Secret');
    });
});

it('refuses every «Mã trang» call to a member whose edit right is gone', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $editor = User::factory()->create();
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = bpcPage($editor, [bpcCta('Bắt đầu', own: ['id' => 'block-one1'])]);
        // one form per call: a refused call leaves its form behind
        [$open, $check, $apply] = array_map(fn (): Testable => Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid]), [1, 2, 3]);

        grantRole($editor, 'editor', ['entries.view']);
        app(TeamContext::class)->forget();
        $open->call('pageCode')->assertForbidden();
        $check->call('checkPageCode', '[#block-one1.heading] Hi')->assertForbidden();
        $apply->call('applyPageCode', '[#block-one1.heading] Hi')->assertForbidden();
        expect(EntryTranslation::query()->where('entry_id', $page->id)->firstOrFail()->body['blocks'][0]['props']['heading'])->toBe('Bắt đầu');
    });
});

it('opens the drawer and checks a paste within a small query budget, whatever the number of blocks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        bpcEnglish();
        $member = bpcMember();
        $blocks = [];
        for ($i = 0; $i < 30; $i++) {
            $blocks[] = bpcCta("Khối {$i}", "Chữ {$i}");
        }
        $page = bpcPage($member, $blocks);
        $vi = bpcOpen($member, $page);
        $answer = bpcAnswer(bpcReturned($vi->call('pageCode'))['text'], fn (string $t): string => "EN {$t}");
        $en = bpcOpen($member, $page, 'en');
        $en->call('checkPageCode', $answer); // warm up (permissions, settings)
        $vi->call('pageCode');

        DB::enableQueryLog();
        $vi->call('pageCode');
        $open = count(DB::getQueryLog());
        DB::flushQueryLog();
        $en->call('checkPageCode', $answer);
        $check = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($open)->toBeLessThanOrEqual(6)
            ->and($check)->toBeLessThanOrEqual(8);
    });
});

it('opens from the builder’s «⋯» menu as a labelled dialog', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bpcMember();
        $page = bpcPage($member, [bpcCta('Bắt đầu')]);

        bpcOpen($member, $page)->call('openBuilder')
            ->assertSeeHtml('data-pb-code-open')
            ->assertSee(__('entries.code.menu'))
            ->assertSeeHtml('aria-label="'.e(__('entries.code.label')).'"')
            ->assertSee(__('entries.code.title', ['lang' => Locales::label('vi')]))
            ->assertSee(__('entries.code.ph'));
    });
});
