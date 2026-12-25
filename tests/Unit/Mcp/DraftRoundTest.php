<?php

declare(strict_types=1);

use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Import\Data\ImportedEntry;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Support\ImportedTexts;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Import\WordPress\WpItems;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Server\Tools\CompareTexts;
use App\Modules\Mcp\Server\Tools\ImportDrafts;
use App\Modules\Mcp\Support\AnswerLength;
use App\Modules\Mcp\Support\DraftRequest;
use App\Modules\Mcp\Support\DraftRound;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/*
 * What import_drafts makes of its items before and after the import itself: the form of the list, the page or post
 * of each, its pictures, and the answer.
 */

beforeEach(function (): void {
    $app = new Container;
    $app->instance('config', new Repository(['tenancy' => ['primary_base' => 'web.example']]));
    $app->instance('translator', new Translator(new FileLoader(new Filesystem, dirname(__DIR__, 3).'/lang'), 'vi'));
    Container::setInstance($app);
});
afterEach(function (): void {
    Container::setInstance(null);
});

const MCP_DRAFT_LOCALE = '/\A(?=.{2,12}\z)[a-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*\z/';

function mcpDraftHost(): SourceHost
{
    return SourceHost::of('cu.example', ['moi.example']);
}

/** @return non-empty-list<DraftRequest>|null */
function mcpDraftAsk(mixed $items): ?array
{
    return DraftRequest::of($items, ['page', 'post'], MCP_DRAFT_LOCALE, 999);
}

/** @param  array<string, mixed>  $more */
function mcpDraftOld(int $id, array $more = []): WpItem
{
    return new WpItem(...[...['id' => $id, 'type' => 'page', 'link' => "https://cu.example/trang-{$id}/", 'slug' => "trang-{$id}", 'title' => "Trang {$id}", 'html' => "<p>Lời {$id}</p>"], ...$more]);
}

/**
 * @param  list<array<string, mixed>>  $asked
 * @param  list<WpItem>  $olds
 * @param  array<int, string>  $links
 * @param  array<string, string>  $here
 * @param  array<string, array<string, array<string, string>>>  $outcomes
 */
function mcpDraftRound(array $asked, array $olds, array $links = [], array $here = [], bool $leaveOut = false, array $outcomes = [], ?WpItems $items = null): DraftRound
{
    $asked = array_map(static fn (array $one): array => isset($one['old_url']) ? $one : $one + ['locale' => 'vi'], $asked);

    return DraftRound::of(mcpDraftAsk($asked) ?? throw new LogicException('Not a list of items.'), 'page', $items ?? new WpItems($olds), $links)
        ->mapped(mcpDraftHost(), 'vi')->known($outcomes, 'vi')->pictured($here, $leaveOut, 'vi');
}

/** @return list<string|null> the code of each row, by position */
function mcpDraftCodes(DraftRound $round): array
{
    return array_column($round->answer(true, 'vi')['items'], 'code');
}

it('takes a list of items of one kind, each once in a language', function (array $items): void {
    expect(mcpDraftAsk($items))->toHaveCount(count($items));
})->with([
    'by number' => [[['old_id' => 7, 'locale' => 'vi', 'category' => 'x', 'slug' => '', 'title' => 'A', 'html' => '', 'excerpt' => '', 'seo_title' => '', 'seo_description' => '']]],
    'two languages' => [[['old_id' => 7, 'locale' => 'vi'], ['old_id' => 7, 'locale' => 'en'], ['old_id' => 8, 'locale' => 'en', 'translation_of' => 7]]],
    'typed' => [[['old_url' => 'https://cu.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x', 'parent_url' => 'https://cu.example/', 'translation_of_url' => 'https://cu.example/b']]],
    'the most text' => [array_map(static fn (int $id): array => ['old_id' => $id, 'locale' => 'vi', 'html' => str_repeat('ă', 100_000)], [1, 2, 3])],
]);

it('refuses a list that is not right', function (mixed $items): void {
    expect(mcpDraftAsk($items))->toBeNull();
})->with([
    'nothing' => [[]],
    'no list' => [['a' => ['old_id' => 7, 'locale' => 'vi']]],
    'no item' => [['x']],
    'no language' => [[['old_id' => 7]]],
    'another field' => [[['old_id' => 7, 'locale' => 'vi', 'status' => 'published']]],
    'an empty value' => [[['old_id' => 7, 'locale' => 'vi', 'title' => null]]],
    'an empty other language' => [[['old_id' => 7, 'locale' => 'vi', 'translation_of' => null]]],
    'a number as text' => [[['old_id' => '7', 'locale' => 'vi']]],
    'a number too large' => [[['old_id' => 1000, 'locale' => 'vi']]],
    'the other language of itself' => [[['old_id' => 7, 'locale' => 'vi', 'translation_of' => 7]]],
    'twice' => [[['old_id' => 7, 'locale' => 'vi'], ['old_id' => 7, 'locale' => 'vi']]],
    'both kinds' => [[['old_id' => 7, 'locale' => 'vi'], ['old_url' => 'https://cu.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x']]],
    'both in one' => [[['old_id' => 7, 'old_url' => 'https://cu.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x']]],
    'typed without a text' => [[['old_url' => 'https://cu.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A']]],
    'typed as a product' => [[['old_url' => 'https://cu.example/a', 'kind' => 'product', 'locale' => 'vi', 'title' => 'A', 'html' => 'x']]],
    'typed without a scheme' => [[['old_url' => '//cu.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x']]],
    'typed with a user name' => [[['old_url' => 'https://cu.example@khac.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x']]],
    'typed twice in two spellings' => [[['old_url' => 'https://cu.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x'], ['old_url' => 'http://www.cu.example/a/', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x']]],
    'a text too long' => [[['old_id' => 7, 'locale' => 'vi', 'html' => str_repeat('ă', 100_001)]]],
    'texts too long together' => [[...array_map(static fn (int $id): array => ['old_id' => $id, 'locale' => 'vi', 'html' => str_repeat('a', 100_000)], [1, 2, 3]), ['old_id' => 4, 'locale' => 'vi', 'html' => 'a']]],
    'a field far too long' => [[['old_id' => 7, 'locale' => 'vi', 'title' => str_repeat('a', 2001)]]],
]);

it('takes typed addresses only on the old website', function (string $field, string $url, bool $on): void {
    $item = [...['old_url' => 'https://cu.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x'], $field => $url];

    expect(DraftRequest::areOn('cu.example', mcpDraftAsk([$item]) ?? throw new LogicException('Not a list of items.')))->toBe($on);
})->with([
    ['old_url', 'http://www.cu.example/x', true], ['old_url', 'https://khac.example/x', false],
    ['parent_url', 'https://cu.example/x', true], ['parent_url', 'https://cu.example.khac.example/x', false],
    ['translation_of_url', 'https://cu.example/x', true], ['translation_of_url', 'https://khac.example/cu.example/x', false],
]);

it('copies an old item whole, with an e-mail address in its text, and takes what is sent instead, an empty text too', function (): void {
    $old = mcpDraftOld(7, ['html' => '<p>Viết cho thu@mail.example</p>', 'excerpt' => 'Tóm', 'seoTitle' => 'Tiêu đề Google', 'seoDescription' => 'Mô tả', 'publishedAt' => new DateTimeImmutable('2020-01-02')]);
    [$copied] = mcpDraftRound([['old_id' => 7]], [$old])->batch();
    [$sent] = mcpDraftRound([['old_id' => 7, 'title' => 'Mới', 'html' => '<p>Khác</p>', 'excerpt' => '', 'seo_title' => '', 'seo_description' => 'M', 'slug' => 'khac', 'category' => 'C']], [$old])->batch();

    expect([$copied->title, $copied->html, $copied->excerpt, $copied->seoTitle, $copied->seoDescription, $copied->slug, $copied->sourceUrl, $copied->sourcePublishedAt?->format('Y-m-d')])
        ->toBe(['Trang 7', '<p>Viết cho thu@mail.example</p>', 'Tóm', 'Tiêu đề Google', 'Mô tả', 'trang-7', 'https://cu.example/trang-7/', '2020-01-02'])
        ->and([$sent->title, $sent->html, $sent->excerpt, $sent->seoTitle, $sent->seoDescription, $sent->slug, $sent->categoryUlid])->toBe(['Mới', '<p>Khác</p>', '', '', 'M', 'khac', 'C'])
        ->and($sent->sourceHash)->toBe($copied->sourceHash);
});

it('knows an item by the very hash compare_texts looks for, whatever text is sent and whatever pictures it has', function (array $more): void {
    $old = mcpDraftOld(7, ['html' => '<p>Lời <a href="https://cu.example/b">b</a></p><script>x</script><img src="/f/a.png">', 'excerpt' => 'Tóm', 'seoDescription' => 'Mô tả']);
    [$entry] = mcpDraftRound([['old_id' => 7, ...$more]], [$old], here: ['0.0' => 'https://anh.example/a'])->batch();
    $texts = new ImportedTexts((new ReflectionClass(EntryPassages::class))->newInstanceWithoutConstructor());
    $compared = static fn (WpItem $now): array => (new ReflectionMethod(CompareTexts::class, 'compared'))
        ->invoke(new CompareTexts($texts), $now, ['entry' => '01JZZZZZZZZZZZZZZZZZZZZZZE', 'blocks' => [], 'hash' => $entry->sourceHash], mcpDraftHost());

    expect($compared($old)['source_changed'])->toBeFalse()
        ->and($compared(mcpDraftOld(7, ['html' => $old->html.'<p>thêm</p>', 'excerpt' => 'Tóm', 'seoDescription' => 'Mô tả']))['source_changed'])->toBeTrue();
})->with([[[]], [['title' => 'Mới', 'html' => '<img src="/f/a.png">', 'excerpt' => 'x', 'seo_description' => 'y']]]);

it('names the parent page by its address, and holds back what has none', function (): void {
    $round = mcpDraftRound([['old_id' => 1], ['old_id' => 2], ['old_id' => 3], ['old_id' => 4], ['old_id' => 5], ['old_id' => 6]], [
        mcpDraftOld(1, ['parentId' => 2]), mcpDraftOld(2, ['parentId' => 50]), mcpDraftOld(3, ['parentId' => 51]), mcpDraftOld(4, ['parentId' => 5]), mcpDraftOld(5, ['parentId' => 4]), mcpDraftOld(6),
    ], [50 => 'https://cu.example/cha/']);

    expect(array_map(static fn (ImportedEntry $one): ?string => $one->parentSourceUrl, $round->batch()))->toBe(['https://cu.example/trang-2/', 'https://cu.example/cha/', null])
        ->and(mcpDraftCodes($round))->toBe(['not_reached', 'not_reached', 'parent_missing', 'parent_missing', 'parent_missing', 'not_reached']);
});

it('makes one more language of an item named in the call or not, without its cover and its parent', function (): void {
    $round = mcpDraftRound([['old_id' => 2, 'locale' => 'en', 'translation_of' => 1], ['old_id' => 1], ['old_id' => 3, 'locale' => 'en', 'translation_of' => 60], ['old_id' => 4, 'locale' => 'en', 'translation_of' => 61]], [
        mcpDraftOld(1), mcpDraftOld(2, ['parentId' => 90, 'coverUrl' => 'https://cu.example/f/a.png']), mcpDraftOld(3), mcpDraftOld(4),
    ], [60 => 'https://cu.example/goc/']);

    expect(array_map(static fn (ImportedEntry $one): array => [$one->translationOf, $one->parentSourceUrl, $one->coverUrl], $round->batch()))->toBe([['https://cu.example/trang-1/', null, ''], [null, null, ''], ['https://cu.example/goc/', null, '']])
        ->and(mcpDraftCodes($round)[3])->toBe('translation_missing');
});

it('asks only for the addresses the call does not hold', function (): void {
    $items = new WpItems([mcpDraftOld(1, ['parentId' => 2]), mcpDraftOld(2, ['parentId' => 9]), mcpDraftOld(3, ['parentId' => 9]), mcpDraftOld(4, ['parentId' => 10])]);
    $requests = mcpDraftAsk([['old_id' => 1, 'locale' => 'vi'], ['old_id' => 2, 'locale' => 'vi'], ['old_id' => 3, 'locale' => 'vi'], ['old_id' => 4, 'locale' => 'en', 'translation_of' => 8], ['old_id' => 5, 'locale' => 'en', 'translation_of' => 11]]);

    expect(DraftRound::others($requests ?? [], 'page', $items))->toBe([9, 8])->and(DraftRound::others($requests ?? [], 'post', $items))->toBe([8]);
});

it('takes the language the old website gives by its first part', function (?string $old, string $locale, bool $right): void {
    expect(mcpDraftCodes(mcpDraftRound([['old_id' => 7, 'locale' => $locale]], [mcpDraftOld(7, ['language' => $old])])))->toBe([$right ? 'not_reached' : 'language_mismatch']);
})->with([['ja', 'ja-JP', true], ['ja_JP', 'ja', true], ['vi', 'en', false], [null, 'en', true], ['', 'en', true], ['fil', 'fi', false]]);

it('says of an item that was not read why', function (): void {
    $items = new WpItems([mcpDraftOld(1, ['html' => str_repeat('<div>', 600).'x']), mcpDraftOld(2, ['html' => str_repeat('<div>', 600).'x'])], [['id' => 3, 'field' => 'protected'], ['id' => 4, 'field' => 'title']], [5]);
    $round = mcpDraftRound([['old_id' => 1], ['old_id' => 2, 'html' => '<p>Gửi</p>'], ['old_id' => 3], ['old_id' => 4], ['old_id' => 5]], [], items: $items);

    expect(mcpDraftCodes($round))->toBe(['answer_unreadable', 'not_reached', 'old_item_gone', 'answer_unreadable', 'old_item_gone'])->and($round->batch())->toHaveCount(1);
});

it('keeps the link of the home page for it', function (array $asked, string $slug, string $title, ?string $link): void {
    $round = mcpDraftRound([['old_id' => 7, ...$asked]], [mcpDraftOld(7, ['slug' => $slug, 'title' => $title])]);

    expect(($round->batch()[0] ?? null)?->slug)->toBe($link)->and(mcpDraftCodes($round))->toBe([$link === null ? 'fields_invalid' : 'not_reached']);
})->with([
    'an old one' => [[], 'home', 'Trang đầu', ''],
    'an old one with its title' => [[], 'home', 'Home', 'home-page'],
    'sent' => [['slug' => ' Home '], 'x', 'Trang đầu', null],
    'sent empty' => [['slug' => ''], 'x', 'Trang đầu', ''],
    'one our rules refuse' => [[], '%e4%bc%9a%e7%a4%be', '会社', ''],
]);

it('puts the library\'s addresses in the elements, never in the words, and keeps nothing else that names a picture', function (): void {
    $html = '<p>/f/a.png</p><!-- <img src="/f/c.png"> --><img src="/f/a.png" srcset="/f/a-2.png 2x" alt="Bếp" data-media-id="5"><img><img src="https://ta.example/x">';
    $round = DraftRound::of(mcpDraftAsk([['old_id' => 7, 'locale' => 'vi']]) ?? [], 'page', new WpItems([mcpDraftOld(7, ['html' => $html, 'coverUrl' => '/f/bia.png'])]))->mapped(mcpDraftHost(), 'vi')->known([], 'vi');

    expect($round->wanted(mcpDraftHost()))->toBe(['0.0' => 'https://cu.example/f/a.png', '0.1' => 'https://ta.example/x', '0.cover' => 'https://cu.example/f/bia.png']);
    [$entry] = $round->pictured(['0.0' => 'https://anh.example/a?b&c', '0.1' => 'https://ta.example/x', '0.cover' => 'https://anh.example/bia'], false, 'vi')->batch();
    expect($entry->html)->toBe('<p>/f/a.png</p><img src="https://anh.example/a?b&amp;c" alt="Bếp"><img src="https://ta.example/x">')->and($entry->coverUrl)->toBe('https://anh.example/bia');
});

it('holds an item back for its missing pictures, names ten at most without their query, or leaves them out when told', function (): void {
    $many = implode('', array_map(static fn (int $n): string => "<img src=\"/f/{$n}.png?khoa=bimat\">", range(1, 12)));
    $olds = [mcpDraftOld(7, ['html' => '<p>Lời</p><img src="data:image/png;base64,AAAA">'.$many, 'coverUrl' => 'https://cu.example/f/thu@mail.example.png']), mcpDraftOld(8)];
    $held = mcpDraftRound([['old_id' => 7], ['old_id' => 8]], $olds);
    [$row, $other] = $held->answer(true, 'vi')['items'];

    expect([$row['code'], $row['entry'], count($row['old']['pictures'])])->toBe(['pictures_missing', null, 10])
        ->and($row['old']['pictures'][1])->toBe('data:image/png')->and($row['old']['pictures'][2])->toBe('/f/1.png')
        ->and((string) json_encode($row))->not->toContain('bimat')->not->toContain('mail.example')
        ->and($other['code'])->toBe('not_reached')->and($held->batch())->toHaveCount(1);

    $left = mcpDraftRound([['old_id' => 7], ['old_id' => 8]], $olds, here: ['0.3' => 'https://anh.example/3'], leaveOut: true);
    $report = new ImportReport(false, 'run', array_map(static fn (int $n): ImportItemResult => new ImportItemResult($n, 'x', ImportOutcome::Created, entryUlid: 'E'.$n), [1, 2]));
    $rows = $left->reported($report)->answer(false, 'vi')['items'];
    expect($left->batch()[0]->html)->toBe('<p>Lời</p><img src="https://anh.example/3">')->and($left->batch()[0]->coverUrl)->toBe('')
        ->and($rows[0]['pictures_left_out'])->toBe(13)->and($rows[1])->not->toHaveKey('pictures_left_out');
});

it('leaves an item that was imported before to the import, whatever it lacks now', function (): void {
    $known = static fn (string $locale): array => ['page' => [(string) SourceAddress::of('https://cu.example/trang-7')?->key => [$locale => 'created']]];
    $old = mcpDraftOld(7, ['html' => '<img src="/f/a.png">', 'parentId' => 9]);

    expect(mcpDraftRound([['old_id' => 7]], [$old], outcomes: $known('vi'))->batch())->toHaveCount(1)
        ->and(mcpDraftRound([['old_id' => 7]], [$old], outcomes: $known('en'))->batch())->toBe([])
        ->and(mcpDraftCodes(mcpDraftRound([['old_id' => 7]], [$old])))->toBe(['parent_missing']);
});

it('refuses a text with more pictures than can be brought in, and one that cannot be read', function (string $html): void {
    expect(mcpDraftCodes(mcpDraftRound([['old_id' => 7, 'html' => $html]], [mcpDraftOld(7)])))->toBe(['fields_invalid']);
})->with(['pictures' => str_repeat('<img src="/a">', 501), 'nesting' => str_repeat('<div>', 600).'x']);

it('knows a typed item by the text as it was sent', function (): void {
    $typed = ['old_url' => 'https://cu.example/a', 'kind' => 'post', 'locale' => 'vi', 'title' => 'A', 'html' => '<img src="f/a.png">'];
    [$with] = mcpDraftRound([$typed], [], here: ['0.0' => 'https://anh.example/a'])->batch();
    [$without] = mcpDraftRound([$typed], [], leaveOut: true)->batch();

    expect($with->html)->not->toBe($without->html)->and($with->sourceHash)->toBe($without->sourceHash)->not->toBeNull()
        ->and(mcpDraftRound([$typed], [])->answer(true, 'vi')['items'][0]['old'])->toBe(['url' => 'https://cu.example/a', 'pictures' => ['f/a.png']]);
});

it('counts every item once, in the caller\'s places, and says why the import ended', function (): void {
    $round = mcpDraftRound(array_map(static fn (int $id): array => ['old_id' => $id], range(1, 5)), [mcpDraftOld(1), mcpDraftOld(3), mcpDraftOld(4), mcpDraftOld(5)], items: new WpItems([mcpDraftOld(1), mcpDraftOld(3), mcpDraftOld(4), mcpDraftOld(5)], missing: [2], withoutCover: [1]))
        ->reported(new ImportReport(false, 'RUN', [
            new ImportItemResult(1, 'x', ImportOutcome::Created, entryUlid: 'E'),
            new ImportItemResult(2, 'x', ImportOutcome::Skipped, 'Có rồi', entryUlid: 'F', code: ImportProblem::AlreadyHere),
            new ImportItemResult(3, 'x', ImportOutcome::Failed, 'Mất nối', code: ImportProblem::ConnectionLost),
            new ImportItemResult(4, 'x', ImportOutcome::NotReached, 'Chưa tới', code: ImportProblem::NotReached),
        ]));
    $answer = $round->answer(false, 'vi');

    expect(array_diff_key($answer, ['items' => 0]))->toBe(['trial' => false, 'run' => 'RUN', 'created' => 1, 'skipped' => 1, 'failed' => 2, 'not_reached' => 1, 'ended' => 'connection_lost', 'rows_cut' => []])
        ->and(array_column($answer['items'], 'code', 'position'))->toBe([1 => null, 2 => 'old_item_gone', 3 => 'already_here', 4 => 'connection_lost', 5 => 'not_reached'])
        ->and(array_column($answer['items'], 'cover_not_read', 'position'))->toBe([1 => true])
        ->and($round->tried())->toBe(2);
});

it('says a language the website does not have in its own words, and cleans every sentence', function (): void {
    $row = static fn (ImportProblem $code, string $said): array => mcpDraftRound([['old_id' => 7]], [mcpDraftOld(7)])->reported(new ImportReport(true, null, [new ImportItemResult(1, 'x', ImportOutcome::Failed, $said, code: $code)]))->answer(true, 'vi')['items'][0];

    expect($row(ImportProblem::LanguageOff, 'thay đổi')['problem'])->toBe('Website này chưa có ngôn ngữ đó, hoặc đang tắt ngôn ngữ đó.')
        ->and($row(ImportProblem::LeftoverCodes, "[mã_\u{202E}thu@mail.example]")['problem'])->not->toContain('mail.example')->not->toContain("\u{202E}");
});

it('tells of two items the old website pairs, unless one is sent as the language of the other', function (): void {
    $olds = [mcpDraftOld(1, ['language' => 'vi', 'translations' => ['en' => 2, 'ja' => 3]]), mcpDraftOld(2, ['language' => 'en', 'translations' => ['vi' => 1]])];
    $next = static fn (array $more): ?string => mcpDraftRound([['old_id' => 1], ['old_id' => 2, 'locale' => 'en', ...$more]], $olds)
        ->reported(new ImportReport(true, null, array_map(static fn (int $n): ImportItemResult => new ImportItemResult($n, 'x', ImportOutcome::Created), [1, 2])))->answer(true, 'vi')['items'][0]['next'];

    expect($next([]))->toContain('old_id 2')->and($next(['translation_of' => 1]))->toBeNull();
});

it('has a next step for every problem a page or post can have', function (): void {
    $files = [ImportProblem::FileInTrash, ImportProblem::TypeRefused, ImportProblem::TooLarge, ImportProblem::NotFound, ImportProblem::FetchFailed, ImportProblem::StorageFull];
    foreach ([...ImportProblem::cases(), ToolProblem::OldItemGone, ToolProblem::AnswerUnreadable] as $code) {
        expect(DraftRound::next($code) === null)->toBe(in_array($code, $files, true), $code->value);
    }
});

it('keeps what was written and what ended the call when the rows do not fit, and names the others', function (): void {
    $typed = array_map(static fn (int $n): array => ['old_url' => 'https://cu.example/'.str_repeat('đ', 280).$n, 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x'], range(1, 25));
    $long = str_repeat('Câu dài. ', 60);
    $results = array_map(static fn (int $n): ImportItemResult => match (true) {
        $n > 20 && $n < 25 => new ImportItemResult($n, 'x', ImportOutcome::Created, entryUlid: 'E'.$n),
        $n === 25 => new ImportItemResult($n, 'x', ImportOutcome::NotReached, $long, code: ImportProblem::WebsiteClosed),
        default => new ImportItemResult($n, 'x', ImportOutcome::Failed, $long, code: ImportProblem::FieldsInvalid),
    }, range(1, 25));
    $answer = mcpDraftRound($typed, [])->reported(new ImportReport(false, 'RUN', $results))->answer(false, 'vi');
    $places = array_column($answer['items'], 'position');

    expect(AnswerLength::of($answer))->toBeLessThanOrEqual(AnswerLength::MOST)
        ->and($answer['ended'])->toBe('website_closed')->and([$answer['created'], $answer['failed'], $answer['not_reached']])->toBe([4, 20, 1])
        ->and(array_diff(range(21, 25), $places))->toBe([])->and($answer['rows_cut'])->not->toBe([])
        ->and(collect([...$places, ...$answer['rows_cut']])->sort()->values()->all())->toBe(range(1, 25));
});

it('leaves the last item and the answer as long as the others together', function (): void {
    preg_match("/'max_execution_time' => (\\d+)/", (string) file_get_contents(dirname(__DIR__, 3).'/config/octane.php'), $limit);

    expect((int) ($limit[1] ?? 0) - ImportDrafts::SECONDS)->toBe(15);
});
