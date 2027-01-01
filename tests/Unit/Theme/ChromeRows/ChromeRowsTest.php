<?php

use App\Modules\Theme\Chrome\Rows\ChromeNotice;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\RowsCheck;
use App\Modules\Theme\Chrome\StorefrontChrome;

/*
 * The rows as they are drawn, from the stored value. The cases in tests/Fixtures/chrome-rows are shared
 * with whoever draws them: `stored` is the setting, `drawn` what is read from it in `locale`.
 */

/** @return array<string, array{array<string, mixed>}> */
function chromeRowCases(): array
{
    $cases = [];
    foreach (glob(__DIR__.'/../../../Fixtures/chrome-rows/*.json') ?: [] as $file) {
        $cases[basename($file, '.json')] = [json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)];
    }

    return $cases;
}

it('reads each shared case as written in it', function (array $case) {
    $drawn = match ($case['part']) {
        'header' => ChromeRows::header($case['stored'], $case['locale'], $case['default']),
        'footer' => ChromeRows::footer($case['stored'], $case['locale'], $case['default']),
        'notice' => ChromeNotice::of($case['stored'], $case['locale'], $case['default'], $case['today']),
    };

    expect(json_decode((string) json_encode($drawn), true))->toBe($case['drawn']);

    $own = array_intersect_key($case['stored'], array_flip(['rows_version', 'rows', 'phone_row', 'drawer']));
    if ($case['saves'] && $case['part'] === 'notice') {
        expect(RowsCheck::notice($case['stored'], $case['default']))->toBe($case['stored']);
    } elseif ($case['saves']) {
        $line = array_intersect_key($case['stored'], ['copyright' => true, 'credit' => true]);
        if ($line !== []) {
            expect(RowsCheck::copyright($line, $case['default'], 2027))->toBe($line);
        }
        expect($case['part'] === 'header' ? RowsCheck::header($own, $case['default']) : RowsCheck::footer($own, $case['default']))->toBe($own);
    }
})->with(chromeRowCases());

it('reads a website without rows as having none, and its header and footer as before', function () {
    foreach ([null, [], 'x', ['sticky' => true], ['rows' => []], ['rows_version' => 1], ['rows_version' => 2, 'rows' => []], ['rows_version' => '1', 'rows' => []], ['rows_version' => 1, 'rows' => 'x'], ['rows_version' => 1, 'rows' => ['a' => []]]] as $raw) {
        expect(ChromeRows::header($raw, 'vi', 'vi'))->toBeNull()->and(ChromeRows::footer($raw, 'vi', 'vi'))->toBeNull();
    }
    // an empty list is a saved one
    expect(ChromeRows::footer(['rows_version' => 1, 'rows' => []], 'vi', 'vi')?->rows)->toBe([]);

    $old = ['sticky' => true, 'text_size' => true, 'mobile_corner' => 'cart'];
    $rows = ['rows_version' => 1, 'rows' => [['id' => 'a', 'cells' => [[], [], []]]], 'phone_row' => [], 'drawer' => []];
    expect(StorefrontChrome::header([...$old, ...$rows], 'vi', 'vi'))->toBe(StorefrontChrome::header($old, 'vi', 'vi'))
        ->and(StorefrontChrome::footer(['about' => 'x', ...$rows], 'vi', 'vi'))->toBe(StorefrontChrome::footer(['about' => 'x'], 'vi', 'vi'));
});

it('reads the words in the language of the page, else in the default one', function () {
    $read = static fn (array $text, string $locale): ?string => (ChromeRows::footer(['rows_version' => 1, 'rows' => [['id' => 'r', 'cells' => [[['id' => 'a', 't' => 'text', 'text' => $text]]]]]], $locale, 'vi')->rows[0]->cells[0][0] ?? null)?->text;
    expect($read(['vi' => 'Chào', 'en' => 'Hello'], 'en'))->toBe('Hello')
        ->and($read(['vi' => 'Chào', 'en' => ' '], 'en'))->toBe('Chào')
        ->and($read(['en' => 'Hello'], 'en'))->toBe('Hello')
        ->and($read(['en' => 'Hello'], 'vi'))->toBeNull();
});

it('never throws on a damaged value, whatever stands in whatever place', function () {
    $case = chromeRowCases()['header-shop-three-languages'][0]['stored'];
    $footer = chromeRowCases()['footer-branches-two-languages'][0]['stored'];
    $junk = [null, true, 0, -1.5, '', 'x', [], ['x'], [[]], ['a' => ['b' => []]], [null, [null, [null]]]];
    $damage = function (array $value, callable $read) use (&$damage, $junk): int {
        $n = 0;
        foreach (array_keys($value) as $key) {
            foreach ($junk as $bad) {
                $read([...$value, $key => $bad]);
                $n++;
            }
            if (is_array($value[$key])) {
                $n += $damage($value[$key], static fn (array $inner) => $read(array_replace($value, [$key => $inner])));
            }
        }

        return $n;
    };
    expect($damage($case, static fn (array $v) => ChromeRows::header($v, 'en', 'vi')))->toBeGreaterThan(500)
        ->and($damage($footer, static fn (array $v) => ChromeRows::footer($v, 'en', 'vi')))->toBeGreaterThan(300)
        ->and($damage(chromeRowCases()['notice-with-link'][0]['stored'], static fn (array $v) => ChromeNotice::of($v, 'en', 'vi', '2027-01-01')))->toBeGreaterThan(50);
});

it('gives a phone its menu button and logo when the phone row is damaged', function () {
    $header = ChromeRows::header(['rows_version' => 1, 'rows' => [], 'phone_row' => 'x', 'drawer' => null], 'vi', 'vi');
    expect(array_map(static fn (array $cell): array => array_map(static fn ($item): string => $item->type->value, $cell), $header->phoneRow->cells))->toBe([['burger'], ['logo'], []])
        ->and($header->drawer)->toBe([]);

    $button = ['id' => 'b', 't' => 'burger'];
    foreach ([['a' => 1], ['a' => [$button]], [], 'x', [[$button], 'x', []], [null, [$button], []]] as $cells) {
        $row = ChromeRows::header(['rows_version' => 1, 'rows' => [], 'phone_row' => ['id' => 'p', 'cells' => $cells], 'drawer' => ['items' => []]], 'vi', 'vi')->phoneRow;
        expect(array_map(static fn (array $cell): array => array_map(static fn ($item): string => $item->type->value, $cell), $row->cells))->toBe([['burger'], ['logo'], []]);
    }
    // one that was emptied on purpose stays empty
    expect(ChromeRows::header(['rows_version' => 1, 'rows' => [], 'phone_row' => ['id' => 'p', 'cells' => [[], [], []]], 'drawer' => ['items' => []]], 'vi', 'vi')->phoneRow->isEmpty())->toBeTrue();
});

it('lets the phone row stay and lie over the picture as the rows above it do', function () {
    $marks = static function (array ...$rows): array {
        $stored = [];
        foreach ($rows as $i => $row) {
            $stored[] = ['id' => "r{$i}", 'cells' => [[], [], []], ...$row];
        }
        $phone = ChromeRows::header(['rows_version' => 1, 'rows' => $stored, 'phone_row' => ['id' => 'p', 'cells' => [[], [], []]], 'drawer' => ['items' => []]], 'vi', 'vi')->phoneRow;

        return [$phone->sticky, $phone->over];
    };

    expect($marks())->toBe([false, false])
        ->and($marks([], []))->toBe([false, false])
        ->and($marks(['sticky' => true], []))->toBe([true, false])
        ->and($marks([], ['over' => true]))->toBe([false, true])
        ->and($marks(['sticky' => true, 'over' => true]))->toBe([true, true])
        // only the last row lies over the picture, and a row only phones see never stays
        ->and($marks(['over' => true], []))->toBe([false, false])
        ->and($marks(['dev' => 'phone', 'sticky' => true]))->toBe([false, false]);
});

it('keeps a phone item whose number may be gone, for the main number to stand in', function () {
    $phone = ['id' => 'a', 't' => 'phone', 'pick' => 'sales'];
    $header = ChromeRows::header(['rows_version' => 1, 'rows' => [], 'phone_row' => ['id' => 'p', 'cells' => [[], [], [$phone]]], 'drawer' => ['items' => [[...$phone, 'id' => 'b']]]], 'vi', 'vi');
    expect([$header->phoneRow->cells[2][0]->pick, $header->drawer[0]->pick])->toBe(['sales', 'sales']);
});

it('never leaves out the words of the default language when a text has too many', function () {
    $codes = array_map(static fn (int $i): string => 'a'.chr(97 + intdiv($i, 26)).chr(97 + $i % 26), range(0, 99));
    $text = [...array_fill_keys($codes, 'x'), 'vi' => 'Chào'];
    $item = ChromeRows::footer(['rows_version' => 1, 'rows' => [['id' => 'r', 'cells' => [[['id' => 'a', 't' => 'text', 'text' => $text]]]]]], 'en', 'vi')->rows[0]->cells[0][0];
    expect($item->text)->toBe('Chào');
});

it('shares the words and the target of an item, never its look', function () {
    $header = ChromeRows::header([
        'rows_version' => 1,
        'rows' => [['id' => 'r', 'bg' => 'second', 'cells' => [[
            ['id' => 'a', 't' => 'btn', 'sty' => 'pill', 'ico' => 'phone', 'text' => ['vi' => 'Gọi ngay'], 'do' => ['k' => 'tel']],
        ], [], [['id' => 'n', 't' => 'nav']]]], ['id' => 's', 'dev' => 'phone', 'cells' => [[], [], []]]],
        'phone_row' => ['id' => 'p', 'cells' => [[], [], [['id' => 'b', 't' => 'btn', 'ref' => 'a', 'sty' => 'line']]]],
        'drawer' => ['items' => []],
    ], 'vi', 'vi');
    $twin = $header->phoneRow->cells[2][0];

    expect([$twin->text, $twin->do, $twin->icon, $twin->style])->toBe(['Gọi ngay', ['k' => 'tel'], 'phone', 'line'])
        // the second colour is drawn as the brand one; the phone row stands in for a row with the menu
        ->and([$header->rows[0]->bg, $header->rows[0]->dev, $header->rows[1]->dev, $header->phoneRow->dev])->toBe(['brand', 'desk', 'phone', 'phone'])
        ->and([$header->rows[0]->isEmpty(), $header->rows[1]->isEmpty()])->toBe([false, true]);
});

it('draws pictures as a strip, one alone with its link, and leaves out what is not chosen yet', function () {
    $ulid = '01JGZZZZZZZZZZZZZZZZZZZZZA';
    $picture = ['t' => 'img', 'text' => ['vi' => 'Chứng nhận'], 'do' => ['k' => 'mail']];
    $cells = ChromeRows::footer(['rows_version' => 1, 'rows' => [['id' => 'r', 'cells' => [
        [['id' => 'one', 'pics' => [$ulid], ...$picture], ['id' => 'two', 'pics' => [$ulid, '01JGZZZZZZZZZZZZZZZZZZZZZB'], ...$picture]],
        [['id' => 'a', 't' => 'menu'], ['id' => 'b', 't' => 'block'], ['id' => 'c', 't' => 'form'], ['id' => 'd', 't' => 'img'], ['id' => 'e', 't' => 'contact', 'show' => []]],
        [['id' => 'f', 't' => 'branch'], ['id' => 'g', 't' => 'map'], ['id' => 'h', 't' => 'phone'], ['id' => 'i', 't' => 'contact']],
    ]]]], 'vi', 'vi')->rows[0]->cells;

    expect([$cells[0][0]->do, count($cells[0][0]->pics)])->toBe([['k' => 'mail'], 1])
        ->and([$cells[0][1]->do, count($cells[0][1]->pics)])->toBe([null, 2])
        ->and($cells[1])->toBe([])
        ->and([$cells[2][0]->pick, $cells[2][1]->pick, $cells[2][2]->pick])->toBe(['all', 'all', 'main'])
        ->and($cells[2][3]->lines)->toBe(['address', 'phone', 'more', 'email']);
});

it('draws the notice while it is on, has words and its last day has not passed', function () {
    $read = static fn (array $notice, string $locale = 'vi', string $today = '2027-02-20'): ?ChromeNotice => ChromeNotice::of(['on' => true, 'texts' => ['vi' => 'Nghỉ lễ'], ...$notice], $locale, 'vi', $today);

    expect($read([])?->text)->toBe('Nghỉ lễ')
        ->and([$read([])->do, $read([])->bg, $read([])->until])->toBe([null, 'hot', null])
        ->and($read([], 'en')?->text)->toBe('Nghỉ lễ')
        ->and($read(['bg' => 'second'])->bg)->toBe('brand')
        ->and($read(['on' => false]))->toBeNull()
        ->and($read(['on' => 1]))->toBeNull()
        ->and($read(['texts' => ['vi' => "\u{200B} "]]))->toBeNull()
        ->and($read(['until' => '2027-02-20'])?->until)->toBe('2027-02-20')
        ->and($read(['until' => '2027-02-20'], 'vi', '2027-02-21'))->toBeNull()
        // a day that is none hides nothing, and a bad address leaves the words alone
        ->and($read(['until' => '2027-02-31', 'do' => ['k' => 'url', 'url' => 'javascript:x']])?->do)->toBeNull()
        ->and(ChromeNotice::of('x', 'vi', 'vi', '2027-02-20'))->toBeNull();
});

it('always gives a footer with rows its last line', function () {
    $read = static fn (array $footer, string $locale = 'vi') => ChromeRows::footer(['rows_version' => 1, 'rows' => [], ...$footer], $locale, 'vi')->copyright;
    $plain = [null, null, null, null, 'l', 'dark', ''];

    foreach ([[], ['copyright' => 'x', 'credit' => [[]]], ['copyright' => ['start_year' => '2019', 'align' => 'r', 'bg' => 'pink', 'links' => []]]] as $footer) {
        expect(array_values(get_object_vars($read($footer))))->toBe($plain);
    }
    $line = $read(['copyright' => ['holder' => ['vi' => 'Tên', 'en' => 'Name'], 'start_year' => 2019, 'align' => 'c', 'bg' => 'second', 'links' => 'g1'], 'credit' => ['label' => 'Đơn vị', 'url' => 'https://example.com']], 'en');
    expect(array_values(get_object_vars($line)))->toBe(['Name', 2019, 'Đơn vị', 'https://example.com', 'c', 'brand', 'g1'])
        ->and($read(['credit' => ['url' => 'https://example.com']])->creditUrl)->toBeNull();

    // the words and the year a footer without rows shows are read the same here
    $old = ['copyright' => ['holder' => ['vi' => 'Tên'], 'start_year' => 2019], 'credit' => ['label' => ['vi' => 'Đơn vị'], 'url' => 'https://example.com']];
    $classic = StorefrontChrome::footer($old, 'en', 'vi');
    $new = $read($old, 'en');
    expect([$new->holder, $new->startYear, $new->creditLabel, $new->creditUrl])
        ->toBe([$classic['holder'], $classic['start_year'], $classic['credit']['label'], $classic['credit']['url']]);

    // and the new options change nothing for a website without rows
    $more = ['copyright' => [...$old['copyright'], 'align' => 'c', 'bg' => 'light', 'links' => 'g1'], 'credit' => $old['credit']];
    expect(StorefrontChrome::footer($more, 'en', 'vi'))->toBe($classic);
    $notice = ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ']];
    expect(StorefrontChrome::notice([...$notice, 'until' => '2027-02-20', 'do' => ['k' => 'tel'], 'bg' => 'soft'], 'vi'))->toBe('Nghỉ lễ');
});
