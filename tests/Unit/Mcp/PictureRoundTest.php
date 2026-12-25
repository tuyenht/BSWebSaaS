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
    return str_contains($name, ':') || $name[0] === '/' ? $name : 'https://cu.example/'.$name;
}

function mcpRoundKey(string $name): string
{
    return (string) WpPicture::address(mcpRoundAt($name))?->key;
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
        $code === null ? ImportOutcome::Created : (in_array($code, [ImportProblem::NotReached, ImportProblem::WebsiteClosed], true) ? ImportOutcome::NotReached : ImportOutcome::Failed),
        $code === null ? null : 'Vì sao',
        code: $code,
    ), $came, array_keys($came)), goesOn: $goesOn));
}

it('takes those never tried first, one size of each, then the one tried longest ago', function (): void {
    $round = mcpRoundOf(['f2.jpg', 'a.jpg', 'a-300x200.jpg', 'f1.jpg', 'here-100x100.jpg', 'b.jpg', 'thung.jpg']);
    $states = [mcpRoundKey('f1.jpg') => 'failed', mcpRoundKey('here.jpg') => 'here', mcpRoundKey('thung.jpg') => 'trash', mcpRoundKey('f2.jpg') => 'failed'];

    expect(mcpRoundNames($round->choose($states, 20)))->toBe(['a.jpg', 'b.jpg', 'a-300x200.jpg', 'f1.jpg', 'thung.jpg', 'f2.jpg'])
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

it('does not go on when something ended the call that calling again does not change', function (ImportProblem $why): void {
    $round = mcpRoundOf(['a.jpg', 'b.jpg', 'c.jpg'])->choose([], 20);
    $answer = mcpRoundReport($round, [null, $why, ImportProblem::NotReached])->answer([7], [mcpRoundKey('a.jpg') => 'here'], '');

    expect([$answer['goes_on'], $answer['brought'], $answer['left'], $answer['more_failed']])->toBe([false, 1, 2, 0])
        ->and($answer['failed'][0])->toBe(['old_id' => 7, 'code' => $why->value, 'problem' => 'Vì sao', 'old' => ['address' => 'https://cu.example/b.jpg']]);
})->with([ImportProblem::StorageFull, ImportProblem::Forbidden, ImportProblem::ConnectionLost]);

it('goes on when the import says so', function (): void {
    $round = mcpRoundOf(['a.jpg', 'b.jpg'])->choose([mcpRoundKey('a.jpg') => 'failed', mcpRoundKey('b.jpg') => 'failed'], 20);
    $report = mcpRoundReport($round, [null, ImportProblem::NotReached], true);

    expect($report->answer([7], [mcpRoundKey('b.jpg') => 'failed', mcpRoundKey('a.jpg') => 'here'], '')['goes_on'])->toBeTrue()->and($report->tried())->toBe(1);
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
    $round = mcpRoundOf(['a.jpg?X-Signature=bimat&amp;mail=thu@mail.example', "thu.ha@mail.example/\u{202E}b.jpg", '/wp-content/c.jpg?k=bimat', 'data:image/png;base64,bimat'])->choose([], 20);
    $answer = mcpRoundReport($round, [ImportProblem::FetchFailed, ImportProblem::FetchFailed])->answer([7], [], 'Không phải địa chỉ');
    $said = (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $outside = (string) json_encode([...$answer, 'failed' => array_map(static fn (array $row): array => array_diff_key($row, ['old' => 1]), $answer['failed'])], JSON_UNESCAPED_SLASHES);

    expect($said)->not->toContain('bimat')->not->toContain('mail.example')->not->toMatch('/\x{202E}/u')->toContain('Không phải địa chỉ')
        ->and(array_column(array_column($answer['failed'], 'old'), 'address'))->toContain('https://cu.example/a.jpg')->toContain('data:image/png')->toContain('/wp-content/c.jpg')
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
        ->toContain('tell the person about them')->toContain('no SVG and no AVIF')->toContain('get_website')->toContain('at most '.BringImages::MAX_ITEMS.' are tried');
});
