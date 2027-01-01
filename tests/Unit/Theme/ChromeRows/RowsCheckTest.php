<?php

use App\Modules\Theme\Chrome\Rows\ItemType;
use App\Modules\Theme\Chrome\Rows\RowOptions;
use App\Modules\Theme\Chrome\Rows\RowPlace;
use App\Modules\Theme\Chrome\Rows\RowsCheck;
use App\Modules\Theme\Chrome\Rows\RowsFault;
use App\Modules\Theme\Chrome\Rows\RowsProblem;
use App\Modules\Theme\Chrome\Rows\RowsRejected;

/*
 * What may be saved as the rows of a header or a footer: each kind of item only in its places, each
 * once-only kind once, every limit held, nothing unknown, and nothing copied from a source.
 */

const ROWS_ULID = '01JGZZZZZZZZZZZZZZZZZZZZZA';

/** The least a kind of item needs to be saved. */
function rowItem(ItemType $type, int $n = 1): array
{
    return [
        'id' => "{$type->value}{$n}", 't' => $type->value,
        ...($type->needsWords() ? ['text' => ['vi' => "Chữ {$n}"]] : []),
        ...($type->needsTarget() ? ['do' => ['k' => 'page', 'page' => ROWS_ULID]] : []),
    ];
}

/** A header whose first row, phone row or phone menu holds the given items in one cell. */
function headerWith(RowPlace $place, array $items, array $row = []): array
{
    return [
        'rows_version' => 1,
        'rows' => [['id' => 'row1', 'cells' => [$place === RowPlace::Header ? $items : [], [], []], ...$row]],
        'phone_row' => ['id' => 'row-phone', 'cells' => [[], $place === RowPlace::PhoneRow ? $items : [], []]],
        'drawer' => ['items' => $place === RowPlace::Drawer ? $items : []],
    ];
}

function footerWith(array $items, array $row = []): array
{
    return ['rows_version' => 1, 'rows' => [['id' => 'row1', 'cells' => [$items], ...$row]]];
}

/** @return list<string> "fault path", [] when it may be saved */
function rowProblems(array $value, bool $footer = false): array
{
    try {
        $footer ? RowsCheck::footer($value, 'vi') : RowsCheck::header($value, 'vi');
    } catch (RowsRejected $e) {
        return array_map(static fn (RowsProblem $p): string => "{$p->fault->value} {$p->path}", $e->problems);
    }

    return [];
}

function problemsIn(RowPlace $place, array $items): array
{
    return $place === RowPlace::Footer ? rowProblems(footerWith($items), true) : rowProblems(headerWith($place, $items));
}

it('takes each kind of item in its places and refuses it anywhere else', function (ItemType $type, string $places) {
    foreach (['h' => RowPlace::Header, 'f' => RowPlace::Footer, 'm' => RowPlace::PhoneRow, 'd' => RowPlace::Drawer] as $letter => $place) {
        $problems = problemsIn($place, [rowItem($type)]);
        str_contains($places, $letter)
            ? expect($problems)->toBe([], "{$type->value} in {$place->value}")
            : expect($problems)->toHaveCount(1)->and($problems[0])->toStartWith('misplaced ');
    }
})->with([
    [ItemType::Phone, 'hfmd'], [ItemType::Email, 'hfd'], [ItemType::Address, 'hfd'], [ItemType::Hours, 'hfd'],
    [ItemType::Contact, 'f'], [ItemType::Branch, 'f'], [ItemType::Map, 'f'], [ItemType::Social, 'hfd'],
    [ItemType::Nav, 'h'], [ItemType::Burger, 'm'], [ItemType::Menu, 'hf'], [ItemType::Link, 'hfd'],
    [ItemType::Button, 'hfmd'], [ItemType::Search, 'hm'], [ItemType::SearchBox, 'hd'], [ItemType::Language, 'hfmd'],
    [ItemType::TextSize, 'hd'], [ItemType::Categories, 'h'], [ItemType::Cart, 'hm'], [ItemType::Logo, 'hfm'],
    [ItemType::Title, 'f'], [ItemType::About, 'f'], [ItemType::Text, 'hfd'], [ItemType::Block, 'f'],
    [ItemType::Form, 'f'], [ItemType::Image, 'hf'], [ItemType::App, 'hf'], [ItemType::TradeSeal, 'f'],
]);

it('takes a once-only kind once in the header rows, the phone row and the phone menu each', function () {
    $once = array_values(array_filter(ItemType::cases(), static fn (ItemType $t): bool => $t->once()));
    expect(array_map(static fn (ItemType $t): string => $t->value, $once))
        ->toEqualCanonicalizing(['logo', 'nav', 'burger', 'cart', 'search', 'lang', 'size', 'sbox', 'cats']);

    foreach ($once as $type) {
        foreach ($type->places() as $place) {
            expect(problemsIn($place, [rowItem($type, 1), rowItem($type, 2)])[0])->toStartWith('repeated ');
        }
    }

    $two = headerWith(RowPlace::Header, [rowItem(ItemType::Nav, 1)]);
    $two['rows'][] = ['id' => 'row2', 'cells' => [[rowItem(ItemType::Nav, 2)], [], []]];
    expect(rowProblems($two))->toBe(['repeated rows.1.cells.0.0']);

    $everywhere = headerWith(RowPlace::Header, [rowItem(ItemType::Language, 1)]);
    $everywhere['phone_row']['cells'][2] = [rowItem(ItemType::Language, 2)];
    $everywhere['drawer']['items'] = [rowItem(ItemType::Language, 3)];
    expect(rowProblems($everywhere))->toBe([]);
});

it('holds the limits of the whole footer across its rows', function (ItemType $type, int $max) {
    $rows = static fn (int $n): array => ['rows_version' => 1, 'rows' => array_map(
        static fn (int $i): array => ['id' => "row{$i}", 'cells' => [[rowItem($type, $i)]]], range(1, $n),
    )];
    expect(rowProblems($rows($max), true))->toBe([])
        ->and(rowProblems($rows($max + 1), true))->toBe(["too_many rows.{$max}.cells.0.0"]);
})->with([[ItemType::Block, 3], [ItemType::Map, 1], [ItemType::Form, 1], [ItemType::App, 1], [ItemType::TradeSeal, 1]]);

it('holds the number of rows, cells and items', function () {
    $row = static fn (int $i, int $cells): array => ['id' => "row{$i}", 'cells' => array_fill(0, $cells, [])];
    $header = static fn (int $rows, int $cells = 3): array => [...headerWith(RowPlace::Header, []), 'rows' => array_map(static fn (int $i): array => $row($i, $cells), range(1, $rows))];
    $footer = static fn (int $rows, int $cells = 1): array => ['rows_version' => 1, 'rows' => array_map(static fn (int $i): array => $row($i, $cells), range(1, $rows))];

    expect(rowProblems($header(4)))->toBe([])
        ->and(rowProblems($header(5)))->toBe(['too_many rows'])
        ->and(rowProblems($header(1, 2)))->toBe(['shape rows.0.cells'])
        ->and(rowProblems($header(1, 4)))->toBe(['too_many rows.0.cells'])
        ->and(rowProblems($footer(5, 5), true))->toBe([])
        ->and(rowProblems($footer(6), true))->toBe(['too_many rows'])
        ->and(rowProblems($footer(1, 6), true))->toBe(['too_many rows.0.cells'])
        ->and(rowProblems([...$footer(1), 'rows' => [['id' => 'row1', 'cells' => []]]], true))->toBe(['shape rows.0.cells']);

    $links = static fn (int $n): array => array_map(static fn (int $i): array => rowItem(ItemType::Link, $i), range(1, $n));
    foreach ([[RowPlace::Header, 'rows.0.cells.0'], [RowPlace::Footer, 'rows.0.cells.0'], [RowPlace::Drawer, 'drawer.items']] as [$place, $path]) {
        expect(problemsIn($place, $links(6)))->toBe([])->and(problemsIn($place, $links(7)))->toBe(["too_many {$path}"]);
    }
});

it('lets one header row stay while the page scrolls, and only the last one lie over the picture', function () {
    $header = headerWith(RowPlace::Header, [], ['sticky' => true, 'over' => true]);
    $header['rows'][] = ['id' => 'row2', 'over' => true, 'cells' => [[], [], []]];
    $saved = RowsCheck::header($header, 'vi');
    expect($saved['rows'][0])->toHaveKey('sticky')->not->toHaveKey('over')
        ->and($saved['rows'][1])->toHaveKey('over');

    $header['rows'][1]['sticky'] = true;
    expect(rowProblems($header))->toBe(['too_many rows.1.sticky']);

    // a row only phones see never stays; the phone row does that
    expect(RowsCheck::header(headerWith(RowPlace::Header, [], ['dev' => 'phone', 'sticky' => true]), 'vi')['rows'][0])->not->toHaveKey('sticky');
});

it('knows every choice of a row and refuses another', function () {
    foreach (['bg' => ['light', 'soft', 'brand', 'second', 'dark', 'hot'], 'h' => ['s', 'm', 'l'], 'dev' => ['all', 'desk', 'phone']] as $field => $values) {
        foreach ($values as $value) {
            expect(rowProblems(headerWith(RowPlace::Header, [], [$field => $value])))->toBe([])
                ->and(rowProblems(footerWith([], [$field => $value]), true))->toBe([]);
        }
        expect(rowProblems(headerWith(RowPlace::Header, [], [$field => '#ff0000'])))->toBe(["option rows.0.{$field}"]);
    }
    foreach (['w' => ['eq', 'first', 'last'], 'ts' => ['plain', 'line', 'caps']] as $field => $values) {
        foreach ($values as $value) {
            expect(rowProblems(footerWith([], [$field => $value]), true))->toBe([]);
        }
        expect(rowProblems(footerWith([], [$field => 'x']), true))->toBe(["option rows.0.{$field}"])
            ->and(rowProblems(headerWith(RowPlace::Header, [], [$field => $values[0]])))->toBe(["unknown_field rows.0.{$field}"]);
    }
    expect(rowProblems(footerWith([], ['sticky' => true]), true))->toBe(['unknown_field rows.0.sticky']);
});

it('knows the looks of each kind and refuses another', function () {
    foreach (ItemType::cases() as $type) {
        foreach ($type->places() as $place) {
            foreach ($type->styles($place) as $style) {
                expect(problemsIn($place, [[...rowItem($type), 'sty' => $style]]))->toBe([]);
            }
            expect(problemsIn($place, [[...rowItem($type), 'sty' => 'glow']])[0])->toStartWith($type->styles($place) === [] ? 'unknown_field ' : 'option ');
        }
    }
    expect(problemsIn(RowPlace::Header, [[...rowItem(ItemType::Social), 'sty' => 'card']]))->toBe(['option rows.0.cells.0.0.sty']);
});

it('refuses what is unknown, and words or numbers copied from a source', function () {
    expect(problemsIn(RowPlace::Header, [['id' => 'a', 't' => 'weather']]))->toBe(['unknown_item rows.0.cells.0.0.t'])
        ->and(problemsIn(RowPlace::Header, [['id' => 'a', 't' => 'phone', 'text' => ['vi' => '0900 000 000']]]))->toBe(['unknown_field rows.0.cells.0.0.text'])
        ->and(problemsIn(RowPlace::Footer, [['id' => 'a', 't' => 'address', 'value' => 'x']]))->toBe(['unknown_field rows.0.cells.0.0.value'])
        ->and(rowProblems([...headerWith(RowPlace::Header, []), 'sticky' => true]))->toBe(['unknown_field sticky'])
        ->and(rowProblems([...headerWith(RowPlace::Header, []), 'rows_version' => 2]))->toBe(['version rows_version'])
        ->and(rowProblems(['rows_version' => 1, 'rows' => []]))->toBe(['shape phone_row', 'shape drawer']);
});

it('keeps typed words per language, and needs those of the default one', function (ItemType $type, int $max) {
    $item = static fn (mixed $text): array => [...rowItem($type), 'text' => $text];
    $path = 'rows.0.cells.0.0.text';
    expect(problemsIn(RowPlace::Footer, [$item(['vi' => str_repeat('ữ', $max), 'en' => ''])]))->toBe([])
        ->and(problemsIn(RowPlace::Footer, [$item(['vi' => 'a', 'en' => str_repeat('ữ', $max + 1)])]))->toBe(["long_words {$path}.en"])
        ->and(problemsIn(RowPlace::Footer, [$item(['vi' => '  ', 'en' => 'Words'])]))->toBe(["no_words {$path}.vi"])
        ->and(problemsIn(RowPlace::Footer, [$item('Words')]))->toBe(["shape {$path}", "no_words {$path}.vi"]);

    $saved = RowsCheck::footer(footerWith([$item(['vi' => " Liên\nhệ ", 'en' => ' '])]), 'vi');
    expect($saved['rows'][0]['cells'][0][0]['text'])->toBe(['vi' => 'Liên hệ']);
})->with([[ItemType::Button, 60], [ItemType::Title, 60], [ItemType::Link, 120], [ItemType::Text, 300]]);

it('opens what a button of a page may open, and nothing chosen is refused', function () {
    $do = static fn (mixed $value): array => problemsIn(RowPlace::Header, [[...rowItem(ItemType::Button), 'do' => $value]]);
    foreach ([
        ['k' => 'page', 'page' => ROWS_ULID], ['k' => 'url', 'url' => 'https://example.com', 'blank' => false], ['k' => 'anchor', 'anchor' => 'bang-gia'],
        ['k' => 'tel'], ['k' => 'zalo'], ['k' => 'mail'], ['k' => 'tel', 'phone' => '0900 000 000'], ['k' => 'file', 'media' => ROWS_ULID],
    ] as $good) {
        expect($do($good))->toBe([]);
    }
    foreach ([null, 'x', [], ['k' => 'sms'], ['k' => 'page', 'page' => '/lien-he'], ['k' => 'url', 'url' => 'javascript:alert(1)'], ['k' => 'page', 'href' => '/x']] as $bad) {
        expect($do($bad))->toBe(['target rows.0.cells.0.0.do']);
    }
    expect($do(['k' => 'page']))->toBe(['target rows.0.cells.0.0.do.page'])
        ->and($do(['k' => 'url', 'url' => ' ']))->toBe(['target rows.0.cells.0.0.do.url']);

    // blanks are no number and no address: the company's own is opened
    $saved = static fn (array $value): array => RowsCheck::header(headerWith(RowPlace::Header, [[...rowItem(ItemType::Button), 'do' => $value]]), 'vi')['rows'][0]['cells'][0][0]['do'];
    expect($saved(['k' => 'tel', 'phone' => '  ']))->toBe(['k' => 'tel'])
        ->and($saved(['k' => 'zalo', 'phone' => "\t"]))->toBe(['k' => 'zalo'])
        ->and($saved(['k' => 'mail', 'email' => ' ', 'subject' => ' ']))->toBe(['k' => 'mail'])
        ->and($saved(['k' => 'tel', 'phone' => ' 0900 000 000 ']))->toBe(['k' => 'tel', 'phone' => '0900 000 000'])
        ->and($saved(['k' => 'url', 'url' => 'https://example.com', 'blank' => false]))->toBe(['k' => 'url', 'url' => 'https://example.com', 'blank' => false]);
});

it('holds the number of languages of every text', function () {
    $words = static function (int $n): array {
        $codes = array_map(static fn (int $i): string => 'a'.chr(97 + intdiv($i, 26)).chr(97 + $i % 26), range(1, $n - 1));

        return ['vi' => 'Chữ', ...array_fill_keys($codes, 'x')];
    };
    $problems = static function (callable $save): array {
        try {
            $save();
        } catch (RowsRejected $e) {
            return array_map(static fn (RowsProblem $p): string => "{$p->fault->value} {$p->path} {$p->limit}", $e->problems);
        }

        return [];
    };
    $max = RowOptions::LANGUAGES;
    foreach ([
        'rows.0.cells.0.0.text' => static fn (array $text) => RowsCheck::footer(footerWith([[...rowItem(ItemType::Text), 'text' => $text]]), 'vi'),
        'texts' => static fn (array $text) => RowsCheck::notice(['on' => true, 'texts' => $text], 'vi'),
        'copyright.holder' => static fn (array $text) => RowsCheck::copyright(['copyright' => ['holder' => $text]], 'vi', 2027),
        'credit.label' => static fn (array $text) => RowsCheck::copyright(['credit' => ['label' => $text]], 'vi', 2027),
    ] as $path => $save) {
        expect($problems(static fn () => $save($words($max))))->toBe([])
            ->and($problems(static fn () => $save($words($max + 1))))->toBe(["too_many {$path} {$max}"])
            ->and($problems(static fn () => $save($words(600))))->toBe(["too_many {$path} {$max}"]);
    }
});

it('refuses a phone row whose cells are not three lists', function () {
    foreach ([['a' => 1], [], 'x', [[], 'x', []]] as $cells) {
        expect(rowProblems([...headerWith(RowPlace::Header, []), 'phone_row' => ['id' => 'p', 'cells' => $cells]]))->toBe(['shape phone_row']);
    }
});

it('points at a source by a code, and lets nothing be chosen yet', function () {
    $pick = static fn (ItemType $type, mixed $value): array => problemsIn(RowPlace::Footer, [[...rowItem($type), 'pick' => $value]]);
    foreach ([ItemType::Branch, ItemType::Map] as $type) {
        foreach (['', 'allhq', 'all', 'hq', 'kho-1'] as $value) {
            expect($pick($type, $value))->toBe([]);
        }
        expect($pick($type, 'Kho 1'))->toBe(['pick rows.0.cells.0.0.pick']);
    }
    foreach ([ItemType::Block, ItemType::Form] as $type) {
        expect($pick($type, ROWS_ULID))->toBe([])->and($pick($type, ''))->toBe([])->and($pick($type, '17'))->toBe(['pick rows.0.cells.0.0.pick']);
    }
    expect($pick(ItemType::Phone, 'all'))->toBe([])->and($pick(ItemType::Phone, 'p2'))->toBe([])->and($pick(ItemType::Phone, '0900 000 000'))->not->toBe([])
        ->and($pick(ItemType::Menu, 'group_2'))->toBe([])->and($pick(ItemType::Menu, ['a']))->not->toBe([]);

    $pics = static fn (array $item): array => problemsIn(RowPlace::Footer, [[...rowItem(ItemType::Image), ...$item]]);
    $ulid = static fn (int $i): string => '01JGZZZZZZZZZZZZZZZZZZZZ'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
    expect($pics([]))->toBe([])
        ->and($pics(['pics' => [ROWS_ULID]]))->toBe(['no_words rows.0.cells.0.0.text.vi'])
        ->and($pics(['pics' => [ROWS_ULID], 'text' => ['vi' => 'Chứng nhận']]))->toBe([])
        ->and($pics(['pics' => array_map($ulid, range(1, 12))]))->toBe([])
        ->and($pics(['pics' => array_map($ulid, range(1, 13))]))->toBe(['too_many rows.0.cells.0.0.pics']);
});

it('keeps the chosen contact lines in the order they are shown', function () {
    $save = static fn (array $show): array => RowsCheck::footer(footerWith([[...rowItem(ItemType::Contact), 'show' => $show]]), 'vi')['rows'][0]['cells'][0][0];
    expect($save(['hours', 'name'])['show'])->toBe(['name', 'hours'])
        ->and($save(['email', 'more', 'phone', 'address']))->not->toHaveKey('show')
        ->and($save([])['show'])->toBe([])
        ->and(problemsIn(RowPlace::Footer, [[...rowItem(ItemType::Contact), 'show' => ['fax']]]))->toBe(['option rows.0.cells.0.0.show.0']);
});

it('lets an item of the phone name one of the rows instead of repeating its words', function () {
    $with = static function (array $shared): array {
        $header = headerWith(RowPlace::Header, [rowItem(ItemType::Button)]);
        $header['drawer']['items'] = [['id' => 'again', 't' => 'btn', ...$shared]];

        return $header;
    };
    expect(rowProblems($with(['ref' => 'btn1', 'sty' => 'pill'])))->toBe([])
        ->and(rowProblems($with(['ref' => 'gone'])))->toBe(['shared drawer.items.0.ref'])
        ->and(rowProblems($with(['ref' => 'again'])))->toBe(['shared drawer.items.0.ref'])
        ->and(rowProblems($with(['ref' => 'btn1', 't' => 'link'])))->toBe(['shared drawer.items.0.ref'])
        ->and(rowProblems($with(['ref' => 'btn1', 'text' => ['vi' => 'Khác']])))->toBe(['unknown_field drawer.items.0.text'])
        ->and(problemsIn(RowPlace::Footer, [rowItem(ItemType::Button), [...rowItem(ItemType::Button, 2), 'ref' => 'btn1']]))->toBe(['unknown_field rows.0.cells.0.1.ref']);
});

it('needs an id of its own on every row and item', function () {
    expect(rowProblems(headerWith(RowPlace::Header, [rowItem(ItemType::Email), rowItem(ItemType::Email)])))->toBe(['id rows.0.cells.0.1.id'])
        ->and(rowProblems(headerWith(RowPlace::Header, [], ['id' => 'row-phone'])))->toBe(['id phone_row.id'])
        ->and(rowProblems(headerWith(RowPlace::Header, [], ['id' => 'Hàng 1'])))->toBe(['id rows.0.id']);
});

it('stores no default, and saving what was saved changes nothing', function () {
    $saved = RowsCheck::header(headerWith(RowPlace::Header, [[...rowItem(ItemType::Nav), 'dev' => 'all', 'sty' => 'plain', 'home' => false]], ['h' => 'm', 'dev' => 'phone', 'sticky' => false]), 'vi');
    expect(RowsCheck::footer(footerWith([['id' => 'i', 't' => 'img', 'pics' => []], ['id' => 'b', 't' => 'branch', 'pick' => 'all']]), 'vi')['rows'][0]['cells'][0])
        ->toBe([['id' => 'i', 't' => 'img'], ['id' => 'b', 't' => 'branch']])
        ->and($saved['rows'][0])->toBe(['id' => 'row1', 'bg' => 'light', 'cells' => [[['id' => 'nav1', 't' => 'nav']], [], []]])
        ->and(RowsCheck::header($saved, 'vi'))->toBe($saved);
});

it('says in plain words what is wrong, and where', function () {
    foreach (RowsFault::cases() as $fault) {
        expect($fault->plain())->not->toBe('');
    }
    expect(fn () => RowsCheck::footer(footerWith([['id' => 'a', 't' => 'nav']]), 'vi'))
        ->toThrow(RowsRejected::class, 'rows.0.cells.0.0: This item cannot sit in this place.')
        ->and(RowOptions::HEADER_ROWS)->toBe(4)->and(RowOptions::FOOTER_ROWS)->toBe(5);
});

it('saves a notice with its words, its last day and what it opens', function () {
    $problems = static function (array $notice): array {
        try {
            RowsCheck::notice($notice, 'vi');
        } catch (RowsRejected $e) {
            return array_map(static fn (RowsProblem $p): string => "{$p->fault->value} {$p->path}", $e->problems);
        }

        return [];
    };
    $good = ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ', 'en' => 'Closed'], 'until' => '2028-02-29', 'do' => ['k' => 'page', 'page' => ROWS_ULID], 'bg' => 'soft'];

    expect(RowsCheck::notice($good, 'vi'))->toBe($good)
        ->and(RowsCheck::notice(['bg' => 'hot', 'until' => '', 'texts' => ['vi' => ' ']], 'vi'))->toBe(['on' => false, 'texts' => []])
        ->and($problems([...$good, 'texts' => ['en' => 'Closed']]))->toBe(['no_words texts.vi'])
        ->and($problems([...$good, 'on' => false, 'texts' => ['en' => 'Closed']]))->toBe([])
        ->and($problems([...$good, 'texts' => ['vi' => str_repeat('a', 301)]]))->toBe(['long_words texts.vi'])
        ->and($problems([...$good, 'until' => '2027-02-29']))->toBe(['day until'])
        ->and($problems([...$good, 'until' => '20/02/2027']))->toBe(['day until'])
        ->and($problems([...$good, 'do' => ['k' => 'page']]))->toBe(['target do.page'])
        ->and($problems([...$good, 'do' => ['k' => 'sms']]))->toBe(['target do'])
        ->and($problems([...$good, 'bg' => 'pink']))->toBe(['option bg'])
        ->and($problems([...$good, 'on' => 1]))->toBe(['option on'])
        ->and($problems([...$good, 'sticky' => true]))->toBe(['unknown_field sticky']);
});

it('saves the last line of the footer in the keys it already has', function () {
    $problems = static function (array $line, array $credit = []): array {
        try {
            RowsCheck::copyright(['copyright' => $line, 'credit' => $credit], 'vi', 2027);
        } catch (RowsRejected $e) {
            return array_map(static fn (RowsProblem $p): string => "{$p->fault->value} {$p->path}", $e->problems);
        }

        return [];
    };
    $good = [
        'copyright' => ['holder' => ['vi' => 'Tên', 'en' => 'Name'], 'start_year' => 2019, 'align' => 'c', 'bg' => 'light', 'links' => 'g1'],
        'credit' => ['label' => 'Đơn vị', 'url' => 'https://example.com'],
    ];

    expect(RowsCheck::copyright($good, 'vi', 2027))->toBe($good)
        ->and(RowsCheck::copyright(['copyright' => ['holder' => '', 'align' => 'l', 'bg' => 'dark', 'links' => '']], 'vi', 2027))->toBe(['copyright' => [], 'credit' => []])
        // no name in the default language: the website's own name stands there
        ->and($problems(['holder' => ['en' => 'Name']]))->toBe([])
        ->and($problems(['holder' => str_repeat('a', 301)]))->toBe(['long_words copyright.holder'])
        ->and($problems(['start_year' => 2027]))->toBe([])
        ->and($problems(['start_year' => 2028]))->toBe(['year copyright.start_year'])
        ->and($problems(['start_year' => 1899]))->toBe(['year copyright.start_year'])
        ->and($problems(['start_year' => '2019']))->toBe(['year copyright.start_year'])
        ->and($problems(['align' => 'r']))->toBe(['option copyright.align'])
        ->and($problems(['bg' => 'pink']))->toBe(['option copyright.bg'])
        ->and($problems(['links' => 'nhóm 1']))->toBe(['pick copyright.links'])
        ->and($problems(['height' => 's']))->toBe(['unknown_field copyright.height'])
        ->and($problems([], ['label' => 'Đơn vị', 'url' => '/lien-he']))->toBe(['target credit.url'])
        ->and($problems([], ['url' => 'x']))->toBe([]);
});
