<?php

declare(strict_types=1);

use App\Modules\Import\Actions\ImportImages as BringImages;
use App\Modules\Import\Data\ImportedPicture;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Import\WordPress\WpItems;
use App\Modules\Import\WordPress\WpPicture;
use App\Modules\Import\WordPress\WpPictures;
use App\Modules\Mcp\Server\Tools\ImportImages;
use App\Modules\Mcp\Support\AnswerLength;
use App\Modules\Mcp\Support\OldWebsites;
use App\Modules\Mcp\Support\PictureRound;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * Which pictures one call of import_images tries, what it says of them, and that whoever follows goes_on stops.
 */

beforeEach(function (): void {
    $app = new Container;
    $app->instance('config', new Repository(['tenancy' => ['primary_base' => 'web.example']]));
    Container::setInstance($app);
});
afterEach(function (): void {
    Container::setInstance(null);
});

/** @param  list<string>  $names  of files, or whole addresses, in the text of item 7 */
function mcpRoundOf(array $names, string $alt = 'x', ?WpItems $items = null): PictureRound
{
    $html = implode('', array_map(static fn (string $name): string => '<img alt="'.$alt.'" src="'.mcpRoundAt($name).'">', $names));
    $items ??= new WpItems([new WpItem(id: 7, type: 'page', link: 'https://cu.example/a/', html: $html)]);

    return PictureRound::of($items, WpPictures::of($items->items, SourceHost::of('cu.example', ['moi.example'])));
}

function mcpRoundAt(string $name): string
{
    return str_contains($name, ':') || in_array($name[0], ['/', '.'], true) ? $name : 'https://cu.example/'.$name;
}

function mcpRoundKey(string $name): string
{
    return (string) WpPicture::address(mcpRoundAt($name))?->key;
}

/**
 * What ImportImages does with the pictures of one call, without files: which of their addresses gives what, tried
 * in order until the first that does not say «gone»; one row for a failure, under the original's address; a picture
 * that came in takes the failures of its other addresses away; and by its own rule whether to go on.
 *
 * @param  array<string, 'here'|'trash'|'failed'>  $rows  by key, the one written longest ago first; written on
 * @param  Closure(string): (ImportProblem|null)  $gives  what is at an address; null: a new file
 * @param  int  $atOnce  how many the time is enough for
 */
function mcpRoundImport(PictureRound $round, array &$rows, Closure $gives, int $atOnce): PictureRound
{
    $came = $firstFailure = $limit = false;
    $asked = 0;
    $codes = $left = [];
    foreach ($round->batch() as $place => $one) {
        $keys = array_column(WpPicture::of($one->sourceUrl)->candidates, 'key', 'url');
        $known = array_find($keys, static fn (string $key): bool => in_array($rows[$key] ?? null, ['here', 'trash'], true));
        if ($known !== null) {
            $codes[$place] = $rows[$known] === 'here' ? ImportProblem::AlreadyHere : ImportProblem::FileInTrash;

            continue;
        }
        if ($asked >= $atOnce) {
            $codes[$place] = ImportProblem::NotReached;
            $left[] = $keys;
            $limit = true;

            continue;
        }
        $asked++;
        foreach ($keys as $url => $key) {
            $code = $gives($url);
            if ($code !== ImportProblem::NotFound) {
                break;
            }
        }
        $codes[$place] = $code;
        if (in_array($code, [null, ImportProblem::AlreadyHere, ImportProblem::FileInTrash], true)) {
            $came = true;
            $rows = array_filter($rows, static fn (string $state, string $of): bool => $state !== 'failed' || ! in_array($of, $keys, true), ARRAY_FILTER_USE_BOTH);
            $rows[$key] = $code === ImportProblem::FileInTrash ? 'trash' : 'here';
        } else {
            $firstFailure = $firstFailure || array_intersect_key($rows, array_flip($keys)) === [];
            $first = array_first($keys);
            unset($rows[$first]);
            $rows[$first] = 'failed';
        }
    }
    $goesOn = $limit && ($came || ($firstFailure && array_any($left, static fn (array $keys): bool => array_intersect_key($rows, array_flip($keys)) === [])));

    return mcpRoundReport($round, $codes, $goesOn);
}

/** @return list<string> the names of the files a round tries */
function mcpRoundNames(PictureRound $round): array
{
    return array_map(static fn (ImportedPicture $one): string => basename($one->sourceUrl), $round->batch());
}

/** @param  list<ImportProblem|null>  $came  what became of each picture sent; null: brought in */
function mcpRoundReport(PictureRound $round, array $came, bool $goesOn = false): PictureRound
{
    return $round->reported(new ImportReport(false, '01JZZZZZZZZZZZZZZZZZZZZZZR', array_map(static fn (?ImportProblem $code, int $place): ImportItemResult => new ImportItemResult(
        $place + 1,
        '',
        match ($code) {
            null => ImportOutcome::Created,
            ImportProblem::NotReached, ImportProblem::WebsiteClosed => ImportOutcome::NotReached,
            ImportProblem::AlreadyHere => ImportOutcome::Skipped,
            default => ImportOutcome::Failed,
        },
        $code === null ? null : 'Vì sao',
        code: $code,
    ), $came, array_keys($came)), goesOn: $goesOn));
}

it('takes those never tried first, one size of each, then the one that failed longest ago, last the Trash', function (): void {
    $round = mcpRoundOf(['f2.jpg', 'a.jpg', 'a-300x200.jpg', 'f1.jpg', 'here-100x100.jpg', 'b.jpg', 'thung.jpg']);
    $states = [mcpRoundKey('f1.jpg') => 'failed', mcpRoundKey('here.jpg') => 'here', mcpRoundKey('thung.jpg') => 'trash', mcpRoundKey('f2.jpg') => 'failed'];

    expect(mcpRoundNames($round->choose($states, 20)))->toBe(['a.jpg', 'b.jpg', 'a-300x200.jpg', 'f1.jpg', 'f2.jpg', 'thung.jpg'])
        ->and(mcpRoundNames($round->choose($states, 2)))->toBe(['a.jpg', 'b.jpg']);
});

it('counts every size of a picture once, and two of a name without an original as the two they are', function (): void {
    $round = mcpRoundOf(['a-300x200.jpg', 'a.jpg', 'a.jpg?w=20', 'm-600x1200.jpg', 'm-1200x2400.jpg'], '');
    $before = $round->answer([7], [], '');
    $after = $round->answer([7], [mcpRoundKey('a.jpg') => 'here', mcpRoundKey('m-600x1200.jpg') => 'here'], '');

    expect([$before['pictures'], $before['left'], $before['without_alt']])->toBe([2, 2, 2])
        ->and([$after['pictures'], $after['here'], $after['left']])->toBe([3, 2, 1])
        ->and(mcpRoundNames($round->choose([mcpRoundKey('m-600x1200.jpg') => 'here', mcpRoundKey('a.jpg') => 'here'], 20)))->toBe(['m-1200x2400.jpg']);
});

it('comes to an end for whoever follows goes_on, however many fail for ever', function (int $all, int $bad, int $atOnce): void {
    $round = mcpRoundOf(array_map(static fn (int $n): string => "{$n}.jpg", range(1, $all)));
    $states = [];
    $calls = 0;
    do {
        $tries = $round->choose($states, BringImages::MAX_ITEMS);
        $came = [];
        foreach ($tries->batch() as $place => $one) {
            $came[] = $code = $place >= $atOnce ? ImportProblem::NotReached : ((int) basename($one->sourceUrl) <= $bad ? ImportProblem::NotFound : null);
            if ($code !== ImportProblem::NotReached) {
                $key = mcpRoundKey(basename($one->sourceUrl));
                unset($states[$key]);
                $states[$key] = $code === null ? 'here' : 'failed';
            }
        }
        $answer = mcpRoundReport($tries, $came)->answer([7], $states, '');
    } while ($answer['goes_on'] && ++$calls < 100);

    expect($calls)->toBeLessThan(100)
        ->and([$answer['here'], $answer['left'], count($answer['failed']) + $answer['more_failed']])->toBe([$all - $bad, 0, $bad]);
})->with([[60, 25, 20], [60, 60, 20], [45, 3, 2], [20, 0, 20]]);

it('brings in what failed while the old website was down, call by call, once it is back', function (): void {
    $round = mcpRoundOf(array_map(static fn (int $n): string => "{$n}.jpg", range(1, 60)));
    $rows = array_fill_keys(array_map(static fn (int $n): string => mcpRoundKey("{$n}.jpg"), range(1, 60)), 'failed');
    $said = [];
    do {
        $answer = mcpRoundImport($round->choose($rows, BringImages::MAX_ITEMS), $rows, static fn (): null => null, 20)->answer([7], $rows, '');
        $said[] = [$answer['here'], $answer['more_failed'], $answer['goes_on']];
    } while ($answer['goes_on'] && count($said) < 10);

    expect($said)->toBe([[20, 40, true], [40, 20, true], [60, 0, false]]);
});

it('goes on to the other size when the first one came in and the original is gone', function (): void {
    $names = array_map(static fn (int $n): string => "{$n}.jpg", range(1, 19));
    $round = mcpRoundOf([...$names, 'p-300x200.jpg', 'p-600x400.jpg']);
    $rows = array_fill_keys(array_map(mcpRoundKey(...), [...$names, 'p.jpg']), 'failed');
    $gives = static fn (string $url): ?ImportProblem => str_contains($url, '/p-') ? null : ImportProblem::NotFound;
    $first = $round->choose($rows, 20);
    $answer = mcpRoundImport($first, $rows, $gives, 20)->answer([7], $rows, '');
    $then = $round->choose($rows, 20);
    $last = mcpRoundImport($then, $rows, $gives, 20)->answer([7], $rows, '');

    expect(mcpRoundNames($first)[19])->toBe('p-300x200.jpg')
        ->and([$answer['here'], $answer['left'], $answer['goes_on']])->toBe([1, 1, true])
        ->and(mcpRoundNames($then)[0])->toBe('p-600x400.jpg')
        ->and([$last['here'], $last['left'], $last['goes_on']])->toBe([2, 0, false]);
});

it('goes on after pictures the library had already, but not for those in its Trash', function (?string $rest, bool $goesOn): void {
    $names = array_map(static fn (int $n): string => "{$n}.jpg", range(1, 21));
    $before = array_filter([mcpRoundKey('21.jpg') => $rest]);
    $round = mcpRoundReport(mcpRoundOf($names)->choose($before, 20), array_fill(0, 20, ImportProblem::AlreadyHere));
    $after = [...array_fill_keys(array_map(mcpRoundKey(...), array_slice($names, 0, 20)), 'here'), ...$before];

    expect($round->answer([7], $after, '')['goes_on'])->toBe($goesOn);
})->with(['one never tried' => [null, true], 'one that failed' => ['failed', true], 'one in the Trash' => ['trash', false]]);

it('ends for every caller who follows goes_on, whatever the old website gives and when', function (): void {
    $dice = new Randomizer(new Mt19937(20261225));
    $longest = 0;
    foreach (range(1, 400) as $case) {
        $names = [];
        foreach (range(1, $dice->getInt(1, 45)) as $n) {
            foreach ($dice->pickArrayKeys(['.jpg' => 1, '-300x200.jpg' => 1, '-600x400.jpg' => 1, '.jpg?w=300' => 1], $dice->getInt(1, 3)) as $size) {
                $names[] = $n.$size;
            }
        }
        $names = $dice->shuffleArray($names);
        $round = mcpRoundOf($names);
        $rows = [];
        foreach ($names as $name) {
            $was = [null, 'failed', 'failed', 'here', 'trash'][$dice->getInt(0, 4)];
            // the row of a failure is the original's
            $was === null ? null : $rows[$was === 'failed' ? WpPicture::of(mcpRoundAt($name))->candidates[0]['key'] : mcpRoundKey($name)] ??= $was;
        }
        $rows = array_filter([...array_fill_keys($dice->shuffleArray(array_keys($rows)), ''), ...$rows]);
        // some addresses never give a file; every other one gives or fails as it likes at each asking
        $gone = [];
        $luck = $dice->getInt(0, 9);
        $gives = static function (string $url) use ($dice, $luck, &$gone): ?ImportProblem {
            if ($gone[$url] ??= $dice->getInt(0, 3) === 0) {
                return ImportProblem::NotFound;
            }

            return $dice->getInt(0, 9) < $luck ? [null, null, ImportProblem::AlreadyHere, ImportProblem::FileInTrash][$dice->getInt(0, 3)] : ImportProblem::FetchFailed;
        };

        $calls = 0;
        do {
            $tries = $round->choose($rows, BringImages::MAX_ITEMS);
            if ($tries->batch() === []) {
                $answer = $tries->answer([7], $rows, '');
                break;
            }
            $report = mcpRoundImport($tries, $rows, $gives, $dice->getInt(1, 20));
            expect($report->stoodStill($rows))->toBeFalse();
            $answer = $report->answer([7], $rows, '');
            $calls++;
            // each further call found a file for a picture, or tried one for the first time
        } while ($answer['goes_on'] && $calls <= 2 * count($names));

        $longest = max($longest, $calls);
        $unsent = array_diff(mcpRoundNames($round->choose([], PHP_INT_MAX)), mcpRoundNames($tries));
        $forgotten = array_filter($unsent, static fn (string $name): bool => array_intersect_key($rows, array_column(WpPicture::of(mcpRoundAt($name))->candidates, 'key', 'key')) === []);
        expect($answer['goes_on'])->toBeFalse("case {$case} never ends")->and($forgotten)->toBe([], "case {$case} leaves some untried");
    }

    expect($longest)->toBeGreaterThan(5);
});

it('counts every picture that may have been downloaded, and at the old website only those that stand there', function (): void {
    $same = mcpRoundReport(mcpRoundOf(array_map(static fn (int $n): string => "{$n}.jpg", range(1, 20)))->choose([], 20), array_fill(0, 20, ImportProblem::AlreadyHere));
    $round = mcpRoundOf(['a.jpg', '/b.jpg', 'https://www.cu.example/c-300x200.jpg', '//cdn.example/d.jpg', 'https://khac.example/e.jpg', 'f.jpg', 'thung.jpg'])
        ->choose([mcpRoundKey('thung.jpg') => 'trash'], 20);
    $mixed = mcpRoundReport($round, [null, ImportProblem::FileInTrash, ImportProblem::NotFound, ImportProblem::TooLarge, ImportProblem::AlreadyHere, ImportProblem::NotReached, ImportProblem::FileInTrash]);
    $host = SourceHost::of('cu.example', ['moi.example']);

    expect([$same->tried(), $same->tried($host)])->toBe([20, 20])
        // not the one out of time, nor the one that was known to be in the Trash
        ->and([$mixed->tried(), $mixed->tried($host)])->toBe([5, 3])
        ->and($round->tried())->toBe(0);
});

it('does not go on when something ended the call that calling again does not change', function (ImportProblem $why): void {
    // d.jpg is not even sent
    $round = mcpRoundOf(['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg'])->choose([], 3);
    $answer = mcpRoundReport($round, [null, $why, ImportProblem::NotReached])->answer([7], [mcpRoundKey('a.jpg') => 'here'], '');

    expect([$answer['goes_on'], $answer['brought'], $answer['left'], $answer['more_failed']])->toBe([false, 1, 3, 0])
        ->and($answer['failed'][0])->toBe(['old_id' => 7, 'code' => $why->value, 'problem' => 'Vì sao', 'old' => ['address' => 'https://cu.example/b.jpg']]);
})->with([ImportProblem::StorageFull, ImportProblem::Forbidden, ImportProblem::ConnectionLost]);

it('goes on when the import says so', function (): void {
    $round = mcpRoundOf(['a.jpg', 'b.jpg'])->choose([mcpRoundKey('a.jpg') => 'failed', mcpRoundKey('b.jpg') => 'failed'], 20);
    $report = mcpRoundReport($round, [null, ImportProblem::NotReached], true);

    expect($report->answer([7], [mcpRoundKey('b.jpg') => 'failed', mcpRoundKey('a.jpg') => 'here'], '')['goes_on'])->toBeTrue()->and($report->tried())->toBe(1);
});

it('does not let pictures in the Trash take the places of those that failed', function (): void {
    $names = static fn (string $kind, int $many): array => array_map(static fn (int $n): string => "{$kind}{$n}.jpg", range(1, $many));
    $round = mcpRoundOf([...$names('t', 25), ...$names('f', 10)]);
    $rows = [...array_fill_keys(array_map(mcpRoundKey(...), $names('t', 25)), 'trash'), ...array_fill_keys(array_map(mcpRoundKey(...), $names('f', 10)), 'failed')];
    $answer = mcpRoundImport($round->choose($rows, 20), $rows, static fn (): null => null, 20)->answer([7], $rows, '');

    expect([$answer['here'], $answer['goes_on'], array_unique(array_column($answer['failed'], 'code'))])->toBe([10, false, ['file_in_trash']]);
});

it('says what ended the call, whatever another size of the same picture failed with', function (): void {
    $round = mcpRoundOf(['p-300x200.jpg', 'p-600x400.jpg', 'q.jpg'])->choose([mcpRoundKey('p.jpg') => 'failed', mcpRoundKey('q.jpg') => 'failed'], 20);
    $answer = mcpRoundReport($round, [ImportProblem::NotFound, ImportProblem::StorageFull, ImportProblem::NotReached])
        ->answer([7], [mcpRoundKey('q.jpg') => 'failed', mcpRoundKey('p.jpg') => 'failed'], '');

    expect(array_column($answer['failed'], 'code'))->toBe(['storage_full'])->and([$answer['more_failed'], $answer['goes_on']])->toBe([1, false]);
});

it('names what ended the call first, for a full answer is cut at its end', function (): void {
    $names = array_map(static fn (int $n): string => "{$n}.jpg", range(1, 20));
    $round = mcpRoundOf($names)->choose([], 20);
    $answer = mcpRoundReport($round, [...array_fill(0, 19, ImportProblem::FetchFailed), ImportProblem::StorageFull])->answer(range(1, 25), [], '');

    expect($answer['failed'][0]['code'])->toBe('storage_full')
        ->and(array_column(array_column($answer['failed'], 'old'), 'address'))->toBe(array_map(static fn (int $n): string => "https://cu.example/{$n}.jpg", [20, ...range(1, 19)]));
});

it('goes on after first tries, also when files were deleted for good meanwhile', function (): void {
    $names = array_map(static fn (int $n): string => "{$n}.jpg", range(1, 50));
    $keys = array_map(mcpRoundKey(...), $names);
    $round = mcpRoundOf($names)->choose(array_fill_keys(array_slice($keys, 30), 'here'), 20);
    $answer = mcpRoundReport($round, array_fill(0, 20, ImportProblem::NotFound))->answer([7], array_fill_keys(array_slice($keys, 0, 20), 'failed'), '');

    expect([$answer['left'], $answer['goes_on']])->toBe([30, true]);
});

it('knows a call that had no time for what failed before', function (): void {
    $before = [mcpRoundKey('a.jpg') => 'failed', mcpRoundKey('b.jpg') => 'failed'];
    $round = mcpRoundOf(['a.jpg', 'b.jpg'])->choose($before, 20);

    expect(mcpRoundReport($round, [ImportProblem::NotReached, ImportProblem::NotReached])->stoodStill($before))->toBeTrue()
        ->and(mcpRoundReport($round, [ImportProblem::NotFound, ImportProblem::NotReached])->stoodStill($before))->toBeFalse();
});

it('knows a call that tried nothing', function (array $came, array $states, bool $still): void {
    $round = mcpRoundOf(['a.jpg', 'b.jpg'])->choose([mcpRoundKey('b.jpg') => 'trash'], 20);

    expect(mcpRoundReport($round, $came)->stoodStill($states + [mcpRoundKey('b.jpg') => 'trash']))->toBe($still)
        ->and($round->stoodStill([]))->toBeFalse();
})->with([
    'no time' => [[ImportProblem::NotReached, ImportProblem::FileInTrash], [], true],
    'another call brought it' => fn (): array => [[ImportProblem::NotReached, ImportProblem::FileInTrash], [mcpRoundKey('a.jpg') => 'here'], false],
    'one failed' => [[ImportProblem::Fault, ImportProblem::FileInTrash], [], false],
    'storage full' => [[ImportProblem::StorageFull, ImportProblem::FileInTrash], [], false],
]);

it('gives an address only under old, without its query, cleaned and cut', function (): void {
    $round = mcpRoundOf(['a.jpg?X-Signature=bimat&amp;mail=thu@mail.example', "thu.ha@mail.example/\u{202E}b.jpg", '/wp-content/c.jpg?k=bimat', '../d.jpg?k=bimat', 'data:image/png;base64,bimat'])->choose([], 20);
    $answer = mcpRoundReport($round, array_fill(0, 3, ImportProblem::FetchFailed))->answer([7], [], 'Không phải địa chỉ');
    $said = (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $outside = (string) json_encode([...$answer, 'failed' => array_map(static fn (array $row): array => array_diff_key($row, ['old' => 1]), $answer['failed'])], JSON_UNESCAPED_SLASHES);

    expect($said)->not->toContain('bimat')->not->toContain('mail.example')->not->toMatch('/\x{202E}/u')->toContain('Không phải địa chỉ')
        ->and(array_column(array_column($answer['failed'], 'old'), 'address'))->toContain('https://cu.example/a.jpg')->toContain('data:image/png')->toContain('/wp-content/c.jpg')
        ->and($round->batch()[2]->sourceUrl)->toBe('https://cu.example/wp-content/c.jpg?k=bimat')
        ->and($outside)->not->toContain('cu.example')->not->toContain('wp-content');
});

it('stays within an answer, says how many failed besides, and is quick for endless addresses', function (): void {
    $round = mcpRoundOf([
        ...array_map(static fn (int $n): string => $n.str_repeat('\\', 900).'.jpg', range(1, 40)),
        ...array_map(static fn (int $n): string => "/{$n}".str_repeat('a@b.cc ', 14_000), range(1, 10)),
    ])->choose([], 20);
    expect($round->batch())->toHaveCount(20);
    $began = hrtime(true);
    $answer = mcpRoundReport($round, array_fill(0, count($round->batch()), ImportProblem::NotFound))
        ->answer(range(1, 25), array_fill_keys(array_slice($round->keys(), 0, 20), 'failed'), str_repeat('w', 200));

    expect(AnswerLength::of($answer))->toBeLessThanOrEqual(AnswerLength::MOST)
        ->and(count($answer['failed']))->toBeLessThanOrEqual(PictureRound::MAX_FAILED)
        ->and($answer['here'] + $answer['left'] + count($answer['failed']) + $answer['more_failed'])->toBe($answer['pictures'])
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(2.0);
});

it('takes for lost only what it knows and what has no address to fetch, under any size of the picture', function (): void {
    $pictures = ['none' => null, 'new' => WpPicture::of(mcpRoundAt('new.png')), 'other' => WpPicture::of(mcpRoundAt('other.png'))];
    foreach (['failed', 'trash', 'here'] as $state) {
        $pictures[$state] = WpPicture::of(mcpRoundAt("{$state}-300x200.png"));
        $states[mcpRoundKey("{$state}.png")] = $state;
    }
    $states[mcpRoundKey('nobody.png')] = 'failed';

    expect(PictureRound::lost($pictures, $states))->toBe(['none' => true, 'failed' => true, 'trash' => true, 'here' => true])
        ->and(PictureRound::keysOf($pictures))->toContain(mcpRoundKey('failed.png'), mcpRoundKey('failed-300x200.png'), mcpRoundKey('new.png'))
        ->and(PictureRound::keysOf(['none' => null]))->toBe([]);
});

it('names the items that were not read as compare_texts does', function (): void {
    $items = new WpItems(
        [new WpItem(id: 1, type: 'page', link: 'https://cu.example/a/'), new WpItem(id: 5, type: 'page', link: 'https://cu.example/b/', html: str_repeat('<b>', 100_000))],
        [['id' => 2, 'field' => 'title'], ['id' => 3, 'field' => 'protected']], [4], [1],
    );
    $answer = mcpRoundOf([], items: $items)->answer([1, 2, 3, 4, 5], [], '');

    expect(array_column($answer['items_missing'], 'code', 'old_id'))->toBe([2 => 'answer_unreadable', 3 => 'old_item_gone', 4 => 'old_item_gone', 5 => 'answer_unreadable'])
        ->and($answer['covers_not_read'])->toBe([1])->and($answer['pictures'])->toBe(0)->and($answer['run'])->toBeNull()->and($answer['goes_on'])->toBeFalse();
});

it('has the last picture ended and stored before the worker is stopped', function (): void {
    // two name lookups (A, AAAA) of some ten seconds each cannot be cut short
    expect(OldWebsites::SECONDS + BringImages::SECONDS + 2 * 10)->toBeLessThanOrEqual(OldWebsites::TIME_LIMIT - 5)
        ->and(OldWebsites::TIME_LIMIT)->toBeLessThan(OldWebsites::LOCK_SECONDS);
});

it('tells the application when to call it and when to stop', function (): void {
    $said = (new ReflectionProperty(ImportImages::class, 'description'))->getDefaultValue();

    expect($said)->toContain('after list_old_items and before the drafts')->toContain('While goes_on is true, send the same call again')->toContain('never two at once')
        ->toContain('tell the person about them')->toContain('no SVG and no AVIF')->toContain('get_website')->toContain('at most '.BringImages::MAX_ITEMS.' are tried')
        ->toContain('after storage_full it may be sent once more');
});
