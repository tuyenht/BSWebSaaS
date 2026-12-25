<?php

declare(strict_types=1);

use App\Modules\Import\Data\ImportedRedirect;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Mcp\Server\Tools\ImportRedirects;
use App\Modules\Mcp\Support\AnswerLength;
use App\Modules\Mcp\Support\DraftRound;
use App\Modules\Mcp\Support\RedirectRound;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/*
 * What import_redirects makes of its rows before and after the import itself: their form, and the answer.
 */

beforeEach(function (): void {
    $app = new Container;
    $app->instance('translator', new Translator(new FileLoader(new Filesystem, dirname(__DIR__, 3).'/lang'), 'vi'));
    Container::setInstance($app);
});
afterEach(function (): void {
    Container::setInstance(null);
});

/** @return array<string, mixed> */
function mcpRdrRow(array $change = []): array
{
    return array_filter($change + ['from' => '/cu', 'to' => '/moi'], static fn (mixed $value): bool => $value !== 'none');
}

/**
 * The answer about these results, each an outcome with its code and its sentence.
 *
 * @param  list<array{0: ImportOutcome, 1?: ImportProblem, 2?: string}>  $results
 * @return array<string, mixed>
 */
function mcpRdrAnswer(array $results, bool $trial = false, bool $found = true, string $from = '/cu-'): array
{
    $places = array_keys($results);
    $round = new RedirectRound(array_map(static fn (int $place): ImportedRedirect => new ImportedRedirect('vi', $from.$place, '/moi-'.$place, '301'), $places), $found);
    $items = array_map(static fn (int $place): ImportItemResult => new ImportItemResult($place + 1, 'x', $results[$place][0], $results[$place][2] ?? null, code: $results[$place][1] ?? null), $places);

    return $round->reported(new ImportReport($trial, $trial ? null : 'RUN', $items))->answer($trial, str_repeat('c', 250));
}

it('takes rows of the right form, 301 when they do not say', function (): void {
    $rows = RedirectRound::rows([mcpRdrRow(), mcpRdrRow(['code' => 302]), mcpRdrRow(['from' => str_repeat('a', 2048), 'to' => ''])]);

    expect(array_column((array) $rows, 'code'))->toBe(['301', '302', '301'])
        ->and(RedirectRound::rows(array_fill(0, 100, mcpRdrRow())))->toHaveCount(100);
});

it('refuses rows that are not right', function (mixed $rows): void {
    expect(RedirectRound::rows($rows))->toBeNull();
})->with([
    'none' => [[]],
    'no list' => ['/cu'],
    'one row alone' => [mcpRdrRow()],
    'more than a hundred' => [array_fill(0, 101, mcpRdrRow())],
    'a row that is a text' => [['/cu']],
    'a field it does not have' => [[mcpRdrRow(['external' => true])]],
    'a language' => [[mcpRdrRow(['locale' => 'vi'])]],
    'no old address' => [[mcpRdrRow(['from' => 'none'])]],
    'a new address that is a number' => [[mcpRdrRow(['to' => 7])]],
    'an old address that is too long' => [[mcpRdrRow(['from' => str_repeat('a', 2049)])]],
    'a new address that is too long' => [[mcpRdrRow(['to' => str_repeat('ạ', 1000)])]],
    'another kind' => [[mcpRdrRow(['code' => 307])]],
    'a kind as text' => [[mcpRdrRow(['code' => '301'])]],
]);

it('takes the path of an old address written in full, or of a new one on this website', function (string $from, string $to, string $given, string $leads): void {
    $as = static fn (string $from, string $to, string $code): ImportedRedirect => new ImportedRedirect('en', $from, $to, $code);
    $row = RedirectRound::typed((array) RedirectRound::rows([mcpRdrRow(['from' => $from, 'to' => $to])]), 'www.cu.example', ['moi.example'], $as)->batch()[0];

    expect([$row->from, $row->to, $row->locale, $row->code])->toBe([$given, $leads, 'en', '301']);
})->with([
    'in full' => ['https://cu.example/gioi-thieu/?p=1', '/moi', '/gioi-thieu/?p=1', '/moi'],
    'with www' => ['http://www.cu.example', 'https://www.moi.example/moi#a', '/', '/moi#a'],
    'on this website' => ['https://moi.example/en/a', '/en/b', '/en/a', '/en/b'],
    'a path' => ['/gioi-thieu', '/moi', '/gioi-thieu', '/moi'],
    'another website' => ['https://khac.example/a', 'https://khac.example/b', 'https://khac.example/a', 'https://khac.example/b'],
    'a new address on the old website' => ['/a', 'https://cu.example/b', '/a', 'https://cu.example/b'],
    'its name without https://' => ['www.cu.example/a', 'moi.example/b', '/a', '/b'],
    'no first slash, and spaces' => [' gioi-thieu.html ', ' moi', '/gioi-thieu.html', '/moi'],
    'a new address on the old website, without https://' => ['/a', 'cu.example/b', '/a', 'https://cu.example/b'],
    'another port, without https://' => ['cu.example:8080/a', '/moi', 'cu.example:8080/a', '/moi'],
    'another port' => ['https://cu.example:8080/a', '/moi', 'https://cu.example:8080/a', '/moi'],
]);

it('answers a call that found none with zeros and where to go on', function (): void {
    expect((new RedirectRound([], true))->answer(true, 'tiep'))->toBe([
        'trial' => true, 'run' => null, 'created' => 0, 'skipped' => 0, 'failed' => 0, 'not_reached' => 0, 'items' => [], 'more_items' => 0, 'next_cursor' => 'tiep',
    ])->and(mcpRdrAnswer([[ImportOutcome::Created]], found: false))->not->toHaveKey('next_cursor');
});

it('counts every redirect, and names first what a person has to act on, in the order of the call', function (): void {
    $results = [
        ...array_fill(0, 200, [ImportOutcome::Created]), ...array_fill(0, 200, [ImportOutcome::Skipped, ImportProblem::AlreadyHere, 'Đã có.']),
        ...array_fill(0, 95, [ImportOutcome::Failed, ImportProblem::FieldsInvalid, str_repeat('Dài ', 150)]),
        [ImportOutcome::Failed, ImportProblem::FieldsInvalid, 'Lý do khác.'], ...array_fill(0, 4, [ImportOutcome::Skipped, ImportProblem::DraftDeleted, 'Đã xoá.']),
    ];
    $answer = mcpRdrAnswer($results);
    $places = array_column($answer['items'], 'position');
    $sorted = $places;
    sort($sorted);

    expect([$answer['created'], $answer['skipped'], $answer['failed'], $answer['not_reached']])->toBe([200, 204, 96, 0])
        ->and($answer['more_items'])->toBe(500 - count($places))->and($places)->toBe($sorted)
        // the only one of its reason is there, though there is no room for all that failed
        ->and($places)->toContain(496)->not->toContain(1)->not->toContain(201)
        ->and(AnswerLength::of($answer))->toBeLessThanOrEqual(AnswerLength::MOST);

    $few = mcpRdrAnswer([[ImportOutcome::Skipped, ImportProblem::AlreadyHere, 'Đã có.'], ...array_fill(0, 298, [ImportOutcome::Created]), [ImportOutcome::Skipped, ImportProblem::DraftDeleted, 'Đã xoá.']]);
    expect(array_column($few['items'], 'position'))->toContain(300)->toContain(2)->not->toContain(1);
});

it('names some that would be created in a trial of what was looked up, however many failed', function (): void {
    $results = [...array_fill(0, 480, [ImportOutcome::Failed, ImportProblem::FieldsInvalid, str_repeat('Dài ', 150)]), ...array_fill(0, 20, [ImportOutcome::Created])];
    $created = static fn (array $answer): int => count(array_keys(array_column($answer['items'], 'outcome'), 'created', true));

    expect($created(mcpRdrAnswer($results, trial: true)))->toBe(RedirectRound::NAMED)->and($created(mcpRdrAnswer($results)))->toBe(0)
        ->and($created(mcpRdrAnswer($results, trial: true, found: false)))->toBe(0);
});

it('stays within the length of an answer with 500 of the longest addresses', function (string $from): void {
    foreach ([[ImportOutcome::Created], [ImportOutcome::Failed, ImportProblem::FieldsInvalid, str_repeat('"', 2000)]] as $result) {
        $answer = mcpRdrAnswer(array_fill(0, 500, $result), trial: true, from: $from);
        expect(AnswerLength::of($answer))->toBeLessThanOrEqual(AnswerLength::MOST)->and(count($answer['items']))->toBeGreaterThan(5)
            ->and(count($answer['items']) + $answer['more_items'])->toBe(500)->and(mb_strlen($answer['items'][0]['old']['from']))->toBeLessThanOrEqual(300);
    }
})->with(['letters' => ['/'.str_repeat('ạ', 680)], 'signs that are written as two' => ['/'.str_repeat('"\\', 1000)]]);

it('names as many short rows as there is room for', function (): void {
    $answer = mcpRdrAnswer(array_fill(0, 500, [ImportOutcome::Created]));

    expect(count($answer['items']))->toBeLessThan(intdiv(AnswerLength::MOST, 100))
        ->and(AnswerLength::of($answer) + AnswerLength::of($answer['items'][0]) + 10)->toBeGreaterThan(AnswerLength::MOST);
});

it('gives addresses only under old, without an e-mail address, and cleans every sentence', function (): void {
    $row = mcpRdrAnswer([[ImportOutcome::Failed, ImportProblem::FieldsInvalid, "Vòng: /a\u{202E} → thu@cu.example"]], from: '/cu?email=thu@cu.example&n=')['items'][0];

    expect(array_keys($row))->toBe(['position', 'outcome', 'code', 'problem', 'next', 'old'])->and($row['old'])->toBe(['from' => '/cu?email=[…]&n=0', 'to' => '/moi-0'])
        ->and($row['problem'])->toBe('Vòng: /a → […]');
});

it('counts as tried what the import looked at', function (): void {
    $round = new RedirectRound([], true);
    $items = array_map(static fn (ImportOutcome $outcome): ImportItemResult => new ImportItemResult(1, 'x', $outcome), ImportOutcome::cases());

    expect($round->tried())->toBe(0)->and($round->reported(new ImportReport(false, 'RUN', $items))->tried())->toBe(3);
    foreach ([ImportProblem::Forbidden, ImportProblem::Fault, ImportProblem::ConnectionLost] as $lost) {
        expect($round->reported(new ImportReport(false, 'RUN', [new ImportItemResult(1, 'x', ImportOutcome::Failed, 'y', code: $lost)]))->tried())->toBe(0);
    }
});

it('has a next step for every problem a redirect can have, and its own where a draft\'s would not work', function (): void {
    $possible = [ImportProblem::AlreadyHere, ImportProblem::SourceChanged, ImportProblem::DraftDeleted, ImportProblem::LanguageOff, ImportProblem::FieldsInvalid,
        ImportProblem::Forbidden, ImportProblem::WebsiteClosed, ImportProblem::NotReached, ImportProblem::ConnectionLost, ImportProblem::Fault];
    foreach ($possible as $code) {
        expect(RedirectRound::next($code))->toBeString()->not->toContain('compare_texts')->not->toContain('excerpt')->not->toContain('parent page')->not->toContain('html');
    }
    expect(RedirectRound::next(ImportProblem::DraftDeleted))->toBe(DraftRound::next(ImportProblem::DraftDeleted))
        ->and(RedirectRound::next(ImportProblem::NotReached))->toContain('the same cursor')->and(RedirectRound::next(ImportProblem::Fault))->toContain('the same cursor');
});

it('tells the application to show a trial first and never to allow it always', function (): void {
    $said = (new ReflectionProperty(ImportRedirects::class, 'description'))->getDefaultValue();

    expect($said)->toContain('trial true first')->toContain('Visitors see the result at once')->toContain('until it is null')->and(strtolower($said))->not->toContain('always allow');
});
