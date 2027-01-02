<?php

declare(strict_types=1);

use App\Modules\Theme\Chrome\Rows\ChromeDraft;
use App\Modules\Theme\Chrome\Rows\ChromeDraftEdits;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\RowOptions;
use App\Modules\Theme\Chrome\Rows\RowsCheck;
use App\Modules\Theme\Chrome\Rows\RowsProblem;
use App\Modules\Theme\Chrome\Rows\RowTemplates;
use App\Modules\Theme\Chrome\Rows\SiteFacts;

/*
 * The steps a person takes on a header or footer not saved yet: each gives a new draft that a save would
 * take, or the reason it cannot be done, and never touches the draft it was given.
 */

/** @param  list<list<list<array<string, mixed>>>>  $rows  the cells of each row r0, r1… */
function cdeHeader(array $rows, array $phone = [[], [], []], array $drawer = []): ChromeDraft
{
    return ChromeDraft::of(['header' => [
        'rows_version' => 1, 'rows' => array_map(static fn (array $cells, int $i): array => ['id' => "r{$i}", 'bg' => 'light', 'cells' => $cells], $rows, array_keys($rows)),
        'phone_row' => ['id' => 'phone', 'bg' => 'light', 'cells' => $phone], 'drawer' => ['items' => $drawer],
    ]], 'vi') ?? throw new RuntimeException('not a draft');
}

/** @param  list<list<list<array<string, mixed>>>>  $rows */
function cdeFooter(array $rows): ChromeDraft
{
    return ChromeDraft::of(['footer' => ['rows_version' => 1, 'rows' => array_map(static fn (array $cells, int $i): array => ['id' => "r{$i}", 'bg' => 'dark', 'cells' => $cells], $rows, array_keys($rows))]], 'vi')
        ?? throw new RuntimeException('not a draft');
}

function cdeButton(string $id, string $text = 'Đặt lịch'): array
{
    return ['id' => $id, 't' => 'btn', 'text' => ['vi' => $text], 'do' => ['k' => 'tel']];
}

/** What the step gave: the reason, or the ids row by row and cell by cell. */
function cdeSeen(ChromeDraft|RowsProblem $done, string $part = 'header'): string
{
    if ($done instanceof RowsProblem) {
        return $done->fault->value.($done->limit === null ? '' : " {$done->limit}");
    }
    $value = $done->{$part};
    $part === 'header' ? RowsCheck::header($value, 'vi') : RowsCheck::footer($value, 'vi');   // a save would take it
    $cell = static fn (array $items): string => implode(',', array_column($items, 'id'));
    $row = static fn (array $row): string => $row['id'].'['.implode('|', array_map($cell, $row['cells'])).']';

    return implode(' ', [...array_map($row, $value['rows']), ...($part === 'header' ? [$row($value['phone_row']), 'drawer['.$cell($value['drawer']['items']).']'] : [])]);
}

it('adds, moves and removes rows up to the most a header and a footer hold', function (): void {
    $four = cdeHeader(array_fill(0, RowOptions::HEADER_ROWS - 1, [[], [], []]));
    $four = ChromeDraftEdits::addRow($four, 'header', ['bg' => 'dark'], 0);

    expect(cdeSeen($four))->toBe('r5[||] r0[||] r1[||] r2[||] phone[||] drawer[]')
        ->and($four->header['rows'][0]['bg'])->toBe('dark')
        ->and(cdeSeen(ChromeDraftEdits::addRow($four, 'header')))->toBe('too_many 4')
        ->and(cdeSeen(ChromeDraftEdits::moveRow($four, 'header', 'r5', 2)))->toBe('r0[||] r1[||] r5[||] r2[||] phone[||] drawer[]')
        ->and(cdeSeen(ChromeDraftEdits::removeRow($four, 'header', 'r1')))->toBe('r5[||] r0[||] r2[||] phone[||] drawer[]')
        ->and(cdeSeen(ChromeDraftEdits::moveRow($four, 'header', 'phone', 0)))->toBe('gone');

    $five = cdeFooter(array_fill(0, RowOptions::FOOTER_ROWS, [[]]));
    expect(cdeSeen(ChromeDraftEdits::addRow($five, 'footer')))->toBe('too_many 5')
        ->and(cdeSeen(ChromeDraftEdits::addRow($five, 'header')))->toBe('gone')
        ->and(cdeSeen(ChromeDraftEdits::addRow(cdeFooter([]), 'footer', columns: 3), 'footer'))->toBe('r1[||]');
});

it('refuses a seventh item in a cell, an item a place may not hold, and a second one of a kind that is there once', function (): void {
    $texts = array_map(static fn (int $i): array => ['id' => "t{$i}", 't' => 'text', 'text' => ['vi' => "Dòng {$i}"]], range(1, 6));
    $draft = cdeHeader([[$texts, [['id' => 'logo', 't' => 'logo']], [['id' => 'mail', 't' => 'email']]]]);

    expect(cdeSeen(ChromeDraftEdits::add($draft, 'header', 'r0', 0, ['t' => 'email'])))->toBe('too_many 6')
        ->and(cdeSeen(ChromeDraftEdits::move($draft, 'header', 'mail', 'r0', 0)))->toBe('too_many 6')
        ->and(cdeSeen(ChromeDraftEdits::add($draft, 'header', 'r0', 2, ['t' => 'logo'])))->toBe('repeated')
        ->and(cdeSeen(ChromeDraftEdits::add($draft, 'header', 'r0', 2, ['t' => 'form'])))->toBe('misplaced')
        ->and(cdeSeen(ChromeDraftEdits::move($draft, 'header', 'mail', 'phone', 2)))->toBe('misplaced')
        ->and(cdeSeen(ChromeDraftEdits::add($draft, 'header', 'r0', 2, ['t' => 'nothing'])))->toBe('unknown_item')
        ->and(cdeSeen(ChromeDraftEdits::add($draft, 'header', 'r0', 2, ['t' => 'btn', 'do' => ['k' => 'tel']])))->toBe('no_words')
        ->and(cdeSeen(ChromeDraftEdits::add($draft, 'header', 'r0', 2, ['t' => 'btn', 'text' => ['vi' => 'Xem'], 'do' => ['k' => 'url', 'url' => 'javascript:alert(1)']])))->toBe('target')
        ->and(cdeSeen(ChromeDraftEdits::add($draft, 'header', 'r0', 3, ['t' => 'email'])))->toBe('gone')
        ->and(cdeSeen(ChromeDraftEdits::add($draft, 'header', 'r9', 0, ['t' => 'email'])))->toBe('gone')
        ->and(cdeSeen(ChromeDraftEdits::add(cdeFooter([[[['id' => 'm', 't' => 'map']]]]), 'footer', 'r0', 0, ['t' => 'map'])))->toBe('too_many 1');
});

it('moves an item to its place in another row, in its own cell and into the phone menu, and leaves the first draft as it was', function (): void {
    $draft = cdeHeader([[[['id' => 'a', 't' => 'email'], ['id' => 'b', 't' => 'hours'], ['id' => 'c', 't' => 'address']], [], []], [[['id' => 'd', 't' => 'phone']], [], []]]);
    $before = $draft->toArray();

    expect(cdeSeen(ChromeDraftEdits::move($draft, 'header', 'a', 'r1', 0, 0)))->toBe('r0[b,c||] r1[a,d||] phone[||] drawer[]')
        ->and(cdeSeen(ChromeDraftEdits::move($draft, 'header', 'a', 'r0', 0, 1)))->toBe('r0[b,a,c||] r1[d||] phone[||] drawer[]')
        ->and(cdeSeen(ChromeDraftEdits::move($draft, 'header', 'c', 'r1', 2)))->toBe('r0[a,b||] r1[d||c] phone[||] drawer[]')
        ->and(cdeSeen(ChromeDraftEdits::move($draft, 'header', 'b', ChromeDraft::DRAWER, 0)))->toBe('r0[a,c||] r1[d||] phone[||] drawer[b]')
        ->and(cdeSeen(ChromeDraftEdits::move($draft, 'header', 'z', 'r1', 0)))->toBe('gone')
        ->and(cdeSeen(ChromeDraftEdits::remove($draft, 'header', 'b')))->toBe('r0[a,c||] r1[d||] phone[||] drawer[]')
        ->and($draft->toArray())->toBe($before);
});

it('shows an item on the screens of the row it is moved into, never on none', function (): void {
    $button = static fn (string $dev): array => [...cdeButton('b'), 'dev' => $dev];
    $dev = static fn (ChromeDraft|RowsProblem $done): string => preg_match('/"id":"b"[^}]*?"dev":"(\w+)"/', (string) json_encode($done->header), $m) === 1 ? $m[1] : 'all';
    // r0 has the logo, so phones have the phone row in its place; r1 is on every screen
    $draft = static fn (string $screens): ChromeDraft => cdeHeader([[[['id' => 'logo', 't' => 'logo']], [], []], [[$button($screens)], [], []]]);

    expect($dev($draft('desk')))->toBe('desk')
        ->and($dev(ChromeDraftEdits::move($draft('desk'), 'header', 'b', 'phone', 2)))->toBe('all')
        ->and($dev(ChromeDraftEdits::move($draft('phone'), 'header', 'b', 'r0', 2)))->toBe('all')
        // where a screen of its own shows it, it keeps its choice
        ->and($dev(ChromeDraftEdits::move($draft('desk'), 'header', 'b', 'r0', 2)))->toBe('desk')
        ->and($dev(ChromeDraftEdits::move($draft('phone'), 'header', 'b', 'phone', 2)))->toBe('phone')
        ->and($dev(ChromeDraftEdits::move($draft('phone'), 'header', 'b', 'r1', 2)))->toBe('phone')
        ->and($dev(ChromeDraftEdits::add(cdeHeader([]), 'header', 'phone', 2, array_diff_key($button('desk'), ['id' => true]))))->toBe('all');
});

it('keeps an item of the website’s own on a screen when a template gives it a place', function (): void {
    $site = new SiteFacts(languages: ['vi'], default: 'vi', menus: ['g1'], contactPage: '01HZZZZZZZZZZZZZZZZZZZZZZZ');
    // no template has a row for phones but the phone row, and their top rows are for computers
    $own = cdeHeader([[[['id' => 'hours', 't' => 'hours', 'dev' => 'phone'], ['id' => 'mail', 't' => 'email', 'dev' => 'phone'], ['id' => 'where', 't' => 'address', 'dev' => 'phone']], [], []]]);
    foreach (array_keys(RowTemplates::headers()) as $key) {
        ['draft' => $draft] = ChromeDraftEdits::template($own, 'header', (string) $key, $site);
        $drawn = ChromeRows::header($draft->header, 'vi', 'vi');
        $lost = [];
        foreach ([...$drawn->rows, $drawn->phoneRow] as $row) {
            foreach (array_merge(...$row->cells) as $item) {
                RowOptions::meet($row->dev, $item->dev) || $lost[] = "{$key}: {$item->id}";
            }
        }
        expect($lost)->toBe([]);
    }
});

it('shows a button on phones with the words it has on computers, and hands them over when the first one goes', function (): void {
    $draft = cdeHeader([[[cdeButton('b1')], [], [cdeButton('b2', 'Gọi ngay'), ['id' => 'cats', 't' => 'cats']]]]);
    $both = ChromeDraftEdits::toPhone($draft, 'b1');
    $menu = ChromeDraftEdits::toPhone($both, 'b2');

    expect(cdeSeen($both))->toBe('r0[b1||b2,cats] phone[||i6] drawer[]')
        ->and($both->header['phone_row']['cells'][2][0])->toBe(['id' => 'i6', 't' => 'btn', 'ref' => 'b1'])
        // the phone row has its button: the next one goes to the phone menu
        ->and(cdeSeen($menu))->toBe('r0[b1||b2,cats] phone[||i6] drawer[i7]');

    $left = ChromeDraftEdits::remove($both, 'header', 'b1');
    expect(cdeSeen($left))->toBe('r0[||b2,cats] phone[||i6] drawer[]')
        ->and($left->header['phone_row']['cells'][2][0])->toBe(['id' => 'i6', 't' => 'btn', 'text' => ['vi' => 'Đặt lịch'], 'do' => ['k' => 'tel']])
        ->and(ChromeDraftEdits::removeRow($both, 'header', 'r0')->header['phone_row']['cells'][2][0]['text'])->toBe(['vi' => 'Đặt lịch'])
        ->and(ChromeDraftEdits::toPhone($draft, 'cats')->menu)->toBe(['drawer_products' => true]);
});

it('changes how a row looks: one row stays at the top, only the last lies over the picture, and no other field is taken', function (): void {
    $draft = ChromeDraftEdits::rowOptions(cdeHeader([[[], [], []], [[], [], []]]), 'header', 'r0', ['sticky' => true, 'h' => 's']);
    $next = ChromeDraftEdits::rowOptions($draft, 'header', 'r1', ['sticky' => true, 'over' => true]);

    expect($draft->header['rows'][0])->toMatchArray(['sticky' => true, 'h' => 's'])
        ->and($next->header['rows'][0])->not->toHaveKey('sticky')
        ->and($next->header['rows'][1])->toMatchArray(['sticky' => true, 'over' => true])
        ->and(cdeSeen(ChromeDraftEdits::rowOptions($draft, 'header', 'r0', ['over' => true])))->toBe('misplaced')
        ->and(cdeSeen(ChromeDraftEdits::rowOptions($draft, 'header', 'r0', ['bg' => 'url(x)'])))->toBe('option')
        ->and(cdeSeen(ChromeDraftEdits::rowOptions($draft, 'header', 'r0', ['cells' => []])))->toBe('unknown_field')
        ->and(ChromeDraftEdits::rowOptions($draft, 'header', 'phone', ['bg' => 'dark'])->header['phone_row']['bg'])->toBe('dark')
        ->and(cdeSeen(ChromeDraftEdits::rowOptions($draft, 'header', 'phone', ['sticky' => true])))->toBe('unknown_field');
});

it('says so when a row for phones alone is asked to stay at the top, and leaves the one that does', function (): void {
    $draft = ChromeDraftEdits::rowOptions(cdeHeader([[[], [], []], [[], [], []], [[['id' => 'logo', 't' => 'logo']], [], []]]), 'header', 'r0', ['sticky' => true]);
    $phones = ChromeDraftEdits::rowOptions($draft, 'header', 'r1', ['dev' => 'phone']);

    expect(cdeSeen(ChromeDraftEdits::rowOptions($phones, 'header', 'r1', ['sticky' => true])))->toBe('misplaced')
        ->and(ChromeDraftEdits::rowOptions($phones, 'header', 'r1', ['sticky' => true])->path)->toBe('rows.1.sticky')
        ->and($phones->header['rows'][0]['sticky'])->toBeTrue()
        ->and(cdeSeen(ChromeDraftEdits::addRow(cdeHeader([]), 'header', ['sticky' => true, 'dev' => 'phone'])))->toBe('misplaced')
        // on every screen again it can, and a row with the logo is never for phones alone
        ->and(ChromeDraftEdits::rowOptions($phones, 'header', 'r1', ['sticky' => true, 'dev' => 'all'])->header['rows'][1]['sticky'])->toBeTrue()
        ->and(ChromeDraftEdits::rowOptions($draft, 'header', 'r2', ['sticky' => true, 'dev' => 'phone'])->header['rows'][2]['sticky'])->toBeTrue()
        ->and(ChromeDraftEdits::rowOptions($draft, 'header', 'r0', ['sticky' => false])->header['rows'][0])->not->toHaveKey('sticky');
});

it('sets the number of columns and loses nothing of those taken away', function (): void {
    $mail = static fn (string $id): array => ['id' => $id, 't' => 'email'];
    $draft = cdeFooter([[[$mail('a')], [$mail('b')], [$mail('c')]]]);
    $full = cdeFooter([[array_map($mail, ['a', 'b', 'c', 'd']), array_map($mail, ['e', 'f', 'g'])]]);

    expect(cdeSeen(ChromeDraftEdits::columns($draft, 'r0', 5), 'footer'))->toBe('r0[a|b|c||]')
        ->and(cdeSeen(ChromeDraftEdits::columns($draft, 'r0', 2), 'footer'))->toBe('r0[a|b,c]')
        ->and(cdeSeen(ChromeDraftEdits::columns($draft, 'r0', 6)))->toBe('too_many 5')
        ->and(cdeSeen(ChromeDraftEdits::columns($draft, 'r0', 0)))->toBe('too_many 5')
        ->and(cdeSeen(ChromeDraftEdits::columns($full, 'r0', 1)))->toBe('too_many 6');
});

it('puts a template in place of the rows, with what the website made itself kept or named', function (): void {
    $site = new SiteFacts(languages: ['vi'], default: 'vi', menus: ['g1'], contactPage: '01HZZZZZZZZZZZZZZZZZZZZZZZ');
    $own = cdeHeader([[[['id' => 'mine', 't' => 'text', 'text' => ['vi' => 'Giao hàng toàn quốc']], ['id' => 'logo', 't' => 'logo', 'sz' => 'l', 'tpl' => true]], [], []]]);
    $key = (string) array_key_first(RowTemplates::headers());
    ['draft' => $draft, 'left' => $left] = ChromeDraftEdits::template($own, 'header', $key, $site);
    $json = (string) json_encode($draft->header, JSON_UNESCAPED_UNICODE);

    expect(cdeSeen($draft))->toContain('mine')
        ->and($left)->toBe([])
        ->and($json)->toContain('Giao hàng toàn quốc')->not->toContain('"id":"logo"')
        ->and(ChromeDraftEdits::template($own, 'header', 'no-such', $site))->toBeNull();

    $blocks = ChromeDraft::of(['footer' => ['rows_version' => 1, 'rows' => [['id' => 'r0', 'bg' => 'dark', 'cells' => [array_map(static fn (int $i): array => ['id' => "k{$i}", 't' => 'block', 'pick' => '01HZZZZZZZZZZZZZZZZZZZZZZ'.$i], [1, 2, 3])]]]]], 'vi');
    ['draft' => $kept, 'left' => $none] = ChromeDraftEdits::template($blocks, 'footer', (string) array_key_first(RowTemplates::footers()), $site);
    expect(cdeSeen($kept, 'footer'))->toContain('k1')->toContain('k2')->toContain('k3')->and($none)->toBe([]);

    // a template full of texts has no cell for six more in a header whose cells are full: those are named
    $texts = static fn (string $start): array => array_map(static fn (int $i): array => ['id' => $start.$i, 't' => 'text', 'text' => ['vi' => "Dòng {$i}"]], range(1, 6));
    $crowd = cdeHeader(array_map(static fn (int $r): array => [$texts("a{$r}-"), $texts("b{$r}-"), $texts("c{$r}-")], range(0, 3)));
    ['draft' => $packed, 'left' => $over] = ChromeDraftEdits::template($crowd, 'header', $key, $site);
    $shown = cdeSeen($packed);
    expect($over)->not->toBe([])->and(array_filter($over, static fn (array $item): bool => preg_match('/[\[|,]'.$item['id'].'[\]|,]/', $shown) === 1))->toBe([]);
});

it('leaves no item of a changed row on no screen, and no row loses its place at the top without a word', function (): void {
    $mail = ['id' => 'mail', 't' => 'email', 'dev' => 'phone'];
    $draft = cdeHeader([[[['id' => 'logo', 't' => 'logo']], [], []], [[$mail], [], []]]);
    $screen = static fn (mixed $done): ?string => $done instanceof ChromeDraft ? $done->header['rows'][1]['cells'][0][0]['dev'] ?? 'all' : null;

    expect($screen(ChromeDraftEdits::move($draft, 'header', 'logo', 'r1', 1)))->toBe('all')
        ->and($screen(ChromeDraftEdits::rowOptions($draft, 'header', 'r1', ['dev' => 'desk'])))->toBe('all')
        ->and($screen(ChromeDraftEdits::rowOptions($draft, 'header', 'r1', ['bg' => 'dark'])))->toBe('phone');

    // a row without the logo or the menu can be for phones alone, and then cannot stay at the top
    $stuck = ChromeDraftEdits::rowOptions($draft, 'header', 'r1', ['sticky' => true]);
    expect($stuck)->toBeInstanceOf(ChromeDraft::class)
        ->and(cdeSeen(ChromeDraftEdits::rowOptions($stuck, 'header', 'r1', ['dev' => 'phone'])))->toStartWith('misplaced');
    $freed = ChromeDraftEdits::rowOptions($stuck, 'header', 'r1', ['dev' => 'phone', 'sticky' => false]);
    expect($freed)->toBeInstanceOf(ChromeDraft::class)
        ->and($freed->header['rows'][1]['dev'])->toBe('phone')->and($freed->header['rows'][1])->not->toHaveKey('sticky')
        ->and(ChromeDraftEdits::rowOptions($stuck, 'header', 'r1', ['dev' => 'phone', 'sticky' => null]))->toBeInstanceOf(ChromeDraft::class);

    // the row with the logo is never for phones alone: the choice is left out and it stays at the top, each time
    $logo = ChromeDraftEdits::rowOptions($draft, 'header', 'r0', ['sticky' => true, 'dev' => 'phone']);
    $again = ChromeDraftEdits::rowOptions($logo, 'header', 'r0', ['dev' => 'phone']);
    expect($again)->toBeInstanceOf(ChromeDraft::class)->and($again->header['rows'][0]['sticky'])->toBeTrue();
});

it('refuses a step on a part that is neither the header nor the footer', function (): void {
    $draft = cdeFooter([[[['id' => 'mail', 't' => 'email']]]]);

    $facts = new SiteFacts(languages: ['vi'], default: 'vi');

    foreach (['notice', 'menu', 'nope'] as $part) {
        $steps = [
            ChromeDraftEdits::addRow($draft, $part),
            ChromeDraftEdits::moveRow($draft, $part, 'r0', 0),
            ChromeDraftEdits::removeRow($draft, $part, 'r0'),
            ChromeDraftEdits::rowOptions($draft, $part, 'r0', ['bg' => 'light']),
            ChromeDraftEdits::add($draft, $part, 'r0', 0, ['t' => 'phone']),
            ChromeDraftEdits::move($draft, $part, 'mail', 'r0', 0),
            ChromeDraftEdits::remove($draft, $part, 'mail'),
        ];
        foreach ($steps as $step) {
            expect(cdeSeen($step))->toStartWith('shape');
        }
        // a template the footer does have, so that only the part is what is refused
        expect(ChromeDraftEdits::template($draft, $part, 'invitation', $facts))->toBeNull();
    }
});

it('reads a part given empty as the website\'s own', function (): void {
    $stored = ['on' => true, 'texts' => ['vi' => 'Khuyến mãi'], 'until' => '2026-12-31'];
    $draft = ChromeDraft::of(['notice' => [], 'header' => [], 'footer' => []], 'vi');

    expect($draft)->not->toBeNull()->and($draft->noticeValue($stored))->toBe($stored)
        ->and($draft->header)->toBeNull()->and($draft->footer)->toBeNull()
        ->and(ChromeDraft::of(['notice' => ['x' => 1]], 'vi')?->noticeValue($stored))->toBe($stored);
});
