<?php

declare(strict_types=1);

use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Import\Actions\ImportEntryDrafts;
use App\Modules\Import\Data\ImportedEntry;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Support\ImportedTexts;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpHtml;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Import\WordPress\WpItems;
use App\Modules\Import\WordPress\WpPicture;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Server\Tools\CompareTexts;
use App\Modules\Mcp\Server\Tools\ImportDrafts;
use App\Modules\Mcp\Support\AnswerLength;
use App\Modules\Mcp\Support\DraftRequest;
use App\Modules\Mcp\Support\DraftRound;
use App\Modules\Mcp\Support\PictureRound;
use App\Modules\Mcp\Support\TextPictures;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Shared\Support\RichTextSanitizer;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

require_once __DIR__.'/worker-time.php';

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
 * @param  array<string, 'here'|'trash'|'failed'>|null  $leaveOut  null: not told to leave pictures out; else what import_images knows, by address
 * @param  array<string, array<string, array<string, string>>>  $outcomes
 */
function mcpDraftRound(array $asked, array $olds, array $links = [], array $here = [], ?array $leaveOut = null, array $outcomes = [], ?WpItems $items = null): DraftRound
{
    $asked = array_map(static fn (array $one): array => isset($one['old_url']) ? $one : $one + ['locale' => 'vi'], $asked);
    $round = DraftRound::of(mcpDraftAsk($asked) ?? throw new LogicException('Not a list of items.'), 'page', $items ?? new WpItems($olds), $links)
        ->mapped(mcpDraftHost(), 'vi')->known($outcomes, 'vi');
    $states = [];
    foreach ($leaveOut ?? [] as $address => $state) {
        $states[(string) WpPicture::address($address)?->key] = $state;
    }
    $missing = $leaveOut === null ? [] : array_map(WpPicture::of(...), array_diff_key($round->wanted(mcpDraftHost()), $here));

    return $round->pictured($here, PictureRound::lost($missing, $states), 'vi');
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
    'typed as its own parent' => [[['old_url' => 'https://cu.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x', 'parent_url' => 'http://www.cu.example/a/']]],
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

it('sends the application to the first language when that one was refused in the same call', function (): void {
    $round = mcpDraftRound([['old_id' => 1], ['old_id' => 2, 'locale' => 'en', 'translation_of' => 1], ['old_id' => 3, 'locale' => 'en', 'translation_of' => 60]], [mcpDraftOld(1), mcpDraftOld(2), mcpDraftOld(3)], [60 => 'https://cu.example/goc/']);
    $refused = static fn (int $at, ImportProblem $why): ImportItemResult => new ImportItemResult($at, 'x', ImportOutcome::Failed, 'Câu', code: $why);
    $rows = $round->reported(new ImportReport(true, null, [$refused(1, ImportProblem::FieldsInvalid), $refused(2, ImportProblem::TranslationMissing), $refused(3, ImportProblem::TranslationMissing)]))->answer(true, 'vi')['items'];

    expect($rows[1]['next'])->toContain('is in this call and was not made')
        ->and($rows[2]['next'])->toBe('import the item named by translation_of or translation_of_url first, then this one.');
});

it('sends the application to the first language that was held back before anything was sent', function (): void {
    $rows = mcpDraftRound([['old_id' => 1], ['old_id' => 2, 'locale' => 'en', 'translation_of' => 1]], [mcpDraftOld(1, ['parentId' => 51]), mcpDraftOld(2)])
        ->reported(new ImportReport(true, null, [new ImportItemResult(1, 'x', ImportOutcome::Failed, 'Câu', code: ImportProblem::TranslationMissing)]))->answer(true, 'vi')['items'];

    expect($rows[0]['code'])->toBe('parent_missing')
        ->and($rows[1]['next'])->toContain('is in this call and was not made');
});

it('sends the application to the first language of a typed item too, and only when that one was refused', function (ImportOutcome $first, ImportProblem $why, string $next): void {
    $typed = ['kind' => 'page', 'title' => 'A', 'html' => 'x'];
    $round = mcpDraftRound([['old_url' => 'https://cu.example/a', 'locale' => 'vi'] + $typed, ['old_url' => 'https://cu.example/en/a', 'locale' => 'en', 'translation_of_url' => 'http://www.cu.example/a/'] + $typed], []);
    $results = [new ImportItemResult(1, 'x', $first, 'Câu', code: $why), new ImportItemResult(2, 'x', ImportOutcome::Failed, 'Câu', code: ImportProblem::TranslationMissing)];

    expect($round->reported(new ImportReport(true, null, $results))->answer(true, 'vi')['items'][1]['next'])->toContain($next);
})->with([
    'refused' => [ImportOutcome::Failed, ImportProblem::FieldsInvalid, 'is in this call and was not made'],
    'here from before' => [ImportOutcome::Skipped, ImportProblem::AlreadyHere, 'import the item named by'],
]);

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
    [$entry] = $round->pictured(['0.0' => 'https://anh.example/a?b&c', '0.1' => 'https://ta.example/x', '0.cover' => 'https://anh.example/bia'], [], 'vi')->batch();
    expect($entry->html)->toBe('<p>/f/a.png</p><img src="https://anh.example/a?b&amp;c" alt="Bếp"><img src="https://ta.example/x">')->and($entry->coverUrl)->toBe('https://anh.example/bia');
});

it('holds an item back for its missing pictures, names ten at most without their query, or leaves out those that cannot come in when told', function (): void {
    $many = implode('', array_map(static fn (int $n): string => "<img src=\"/f/{$n}.png?khoa=bimat\">", range(1, 12)));
    $olds = [mcpDraftOld(7, ['html' => '<p>Lời</p><img src="data:image/png;base64,AAAA">'.$many, 'coverUrl' => 'https://cu.example/f/thu@mail.example.png']), mcpDraftOld(8)];
    $held = mcpDraftRound([['old_id' => 7], ['old_id' => 8]], $olds);
    [$row, $other] = $held->answer(true, 'vi')['items'];

    expect([$row['code'], $row['entry'], count($row['old']['pictures'])])->toBe(['pictures_missing', null, 10])
        ->and($row['old']['pictures'][1])->toBe('data:image/png')->and($row['old']['pictures'][2])->toBe('/f/1.png')
        ->and((string) json_encode($row))->not->toContain('bimat')->not->toContain('mail.example')
        ->and($other['code'])->toBe('not_reached')->and($held->batch())->toHaveCount(1);

    $left = mcpDraftRound([['old_id' => 7], ['old_id' => 8]], $olds, here: ['0.3' => 'https://anh.example/3'], leaveOut: $tried = array_fill_keys(['https://cu.example/f/thu@mail.example.png', ...array_map(static fn (int $n): string => "https://cu.example/f/{$n}.png?khoa=bimat", [1, 2, ...range(4, 12)])], 'failed'));
    $report = new ImportReport(false, 'run', array_map(static fn (int $n): ImportItemResult => new ImportItemResult($n, 'x', ImportOutcome::Created, entryUlid: 'E'.$n), [1, 2]));
    $rows = $left->reported($report)->answer(false, 'vi')['items'];
    expect($left->batch()[0]->html)->toBe('<p>Lời</p><img src="https://anh.example/3">')->and($left->batch()[0]->coverUrl)->toBe('')
        ->and($rows[0]['pictures_left_out'])->toBe(13)->and($rows[1])->not->toHaveKey('pictures_left_out');

    // one it never tried stays missing, and is the only one named
    $untried = mcpDraftRound([['old_id' => 7], ['old_id' => 8]], $olds, here: ['0.3' => 'https://anh.example/3'], leaveOut: array_slice($tried, 0, -1));
    expect($untried->batch())->toHaveCount(1)->and($untried->answer(true, 'vi')['items'][0])->toMatchArray(['code' => 'pictures_missing', 'old' => ['pictures' => ['/f/12.png']]])->not->toHaveKey('pictures_left_out');
});

it('leaves out, when told, only a picture import_images does not bring in', function (string $src, array $states, bool $left): void {
    foreach (['a text' => ['html' => '<p>Lời</p><img src="'.$src.'">'], 'a cover' => ['coverUrl' => $src]] as $where => $old) {
        $round = mcpDraftRound([['old_id' => 7]], [mcpDraftOld(7, $old)], leaveOut: $states);

        expect(mcpDraftCodes($round))->toBe([$left ? 'not_reached' : 'pictures_missing'], $where)->and($round->batch())->toHaveCount($left ? 1 : 0)
            ->and(mcpDraftCodes(mcpDraftRound([['old_id' => 7]], [mcpDraftOld(7, $old)])))->toBe(['pictures_missing'], $where);
    }
})->with([
    'never tried' => ['/f/a.png', [], false],
    'another one failed' => ['/f/a.png', ['https://cu.example/f/b.png' => 'failed'], false],
    'on another host' => ['https://khac.example/a.png', [], false],
    'failed' => ['/f/a.png', ['https://cu.example/f/a.png' => 'failed'], true],
    'failed as the original of this size' => ['/f/a-300x200.png', ['https://cu.example/f/a.png' => 'failed'], true],
    'in the Trash' => ['/f/a.png', ['https://cu.example/f/a.png' => 'trash'], true],
    'here for one who may not see that it is not' => ['/f/a.png', ['https://cu.example/f/a.png' => 'here'], true],
    'written into the text' => ['data:image/png;base64,AA', [], true],
    'from the folder of its page' => ['f/a.png', [], true],
]);

it('says how a picture is left out, in the tool and in the next step', function (): void {
    expect((new ReflectionProperty(ImportDrafts::class, 'description'))->getDefaultValue())->toContain('while one it can still fetch and has not tried stays pictures_missing')
        ->and(DraftRound::next(ImportProblem::PicturesMissing))->toContain('for pictures it tried and could not bring in, or cannot fetch (data:, or a path that does not begin with /), ask the person before you send leave_out_pictures')->toContain('a picture of an item typed out, of an old page that cannot be read, or one the old page does not have is never tried, so take it out of the html you send')
        ->and((new ReflectionProperty(ImportDrafts::class, 'description'))->getDefaultValue())->toContain('take a picture out of html you send when the old page does not have it or cannot be read, or the item is typed out');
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
    [$without] = mcpDraftRound([$typed], [], leaveOut: [])->batch();

    expect($with->html)->not->toBe($without->html)->and($with->sourceHash)->toBe($without->sourceHash)->not->toBeNull()
        ->and(mcpDraftRound([$typed], [])->answer(true, 'vi')['items'][0]['old'])->toBe(['url' => 'https://cu.example/a', 'pictures' => ['f/a.png']]);
});

it('counts every item once, in the caller\'s places, and says why the import ended', function (): void {
    $round = mcpDraftRound(array_map(static fn (int $id): array => ['old_id' => $id], range(1, 5)), [mcpDraftOld(1), mcpDraftOld(3), mcpDraftOld(4), mcpDraftOld(5)], items: new WpItems([mcpDraftOld(1), mcpDraftOld(3), mcpDraftOld(4), mcpDraftOld(5)], missing: [2], withoutCover: [1]))
        ->reported(new ImportReport(false, 'RUN', [
            new ImportItemResult(1, 'x', ImportOutcome::Created, entryUlid: 'E'),
            new ImportItemResult(2, 'x', ImportOutcome::Skipped, 'Có rồi', entryUlid: 'F', code: ImportProblem::AlreadyHere),
            new ImportItemResult(3, 'x', ImportOutcome::Failed, 'Mất nối', code: ImportProblem::ConnectionLost),
            new ImportItemResult(4, 'x', ImportOutcome::NotReached, 'Chưa tới', code: ImportProblem::ConnectionLost),
        ]));
    $answer = $round->answer(false, 'vi');

    expect(array_diff_key($answer, ['items' => 0]))->toBe(['trial' => false, 'run' => 'RUN', 'created' => 1, 'skipped' => 1, 'failed' => 2, 'not_reached' => 1, 'ended' => 'connection_lost', 'rows_cut' => []])
        ->and(array_column($answer['items'], 'code', 'position'))->toBe([1 => null, 2 => 'old_item_gone', 3 => 'already_here', 4 => 'connection_lost', 5 => 'connection_lost'])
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

it('tells a trial that ran out of time not to come again with the same items', function (): void {
    $next = static fn (bool $trial): string => mcpDraftRound([['old_id' => 7]], [mcpDraftOld(7)])->reported(new ImportReport($trial, null, [new ImportItemResult(1, 'x', ImportOutcome::NotReached, 'Chưa tới', code: ImportProblem::NotReached)]))->answer($trial, 'vi')['items'][0]['next'];
    $said = (new ReflectionProperty(ImportDrafts::class, 'description'))->getDefaultValue();

    expect($next(true))->toContain('send only the items not reached')->toContain('parent page or first language')->not->toContain('send the same call')
        ->and($said)->toContain('A trial keeps nothing: after one whose time was up, send only the items not reached, each together with its parent page or first language.')
        ->toContain('when it is null and items were not reached, do what their next says.')
        ->toContain('in a trial again with their parent page or first language');
});

it('sends the same call again only after it made an item, and else fewer items', function (): void {
    $next = static fn (?ImportOutcome $first, bool $trial = false): string => mcpDraftRound([['old_id' => 7], ['old_id' => 8]], [mcpDraftOld(7), mcpDraftOld(8)])->reported(new ImportReport($trial, null, [
        $first === null ? new ImportItemResult(1, 'x', ImportOutcome::NotReached, 'Chưa tới', code: ImportProblem::NotReached) : new ImportItemResult(1, 'x', $first, code: $first === ImportOutcome::Skipped ? ImportProblem::AlreadyHere : null),
        new ImportItemResult(2, 'x', ImportOutcome::NotReached, 'Chưa tới', code: ImportProblem::NotReached),
    ]))->answer($trial, 'vi')['items'][1]['next'];

    expect($next(ImportOutcome::Created))->toBe('send the same call again.');
    foreach ([$next(null), $next(ImportOutcome::Skipped), $next(null, true)] as $said) {
        expect($said)->toContain('fewer')->toContain('do not send the same')->toContain('parent page or first language');
    }
    expect((new ReflectionProperty(ImportDrafts::class, 'description'))->getDefaultValue())->toContain('if created is above 0, send the same call again')->toContain('if created is 0, send fewer items in one call.');
});

it('sends the same call again later when the connection was lost, in a trial too', function (bool $trial): void {
    $items = mcpDraftRound([['old_id' => 7], ['old_id' => 8]], [mcpDraftOld(7), mcpDraftOld(8)])->reported(new ImportReport($trial, null, [
        new ImportItemResult(1, 'x', ImportOutcome::Failed, 'Mất nối', code: ImportProblem::ConnectionLost),
        new ImportItemResult(2, 'x', ImportOutcome::NotReached, 'Chưa tới', code: ImportProblem::ConnectionLost),
    ]))->answer($trial, 'vi')['items'];

    expect(array_column($items, 'next'))->toBe(array_fill(0, 2, 'send the same call again later; after three times, stop and tell the person.'));
})->with(['an import' => false, 'a trial' => true]);

it('refuses an old item without a word or a picture until its text is sent, an empty one on purpose too', function (string $html): void {
    $old = mcpDraftOld(7, ['html' => $html]);
    $row = mcpDraftRound([['old_id' => 7]], [$old])->answer(true, 'vi')['items'][0];

    expect([$row['outcome'], $row['code'], $row['problem']])->toBe(['failed', 'no_old_text', 'Website cũ không gửi chữ hay ảnh nào của trang hoặc bài viết này.'])
        ->and($row['next'])->toContain('send it as html for the same old_id')->toContain('html ""')
        ->and(array_map(static fn (string $sent): array => mcpDraftRound([['old_id' => 7, 'html' => $sent]], [$old])->batch(), ['', '<p>Lời</p>']))->each->toHaveCount(1)
        ->and(mcpDraftRound([['old_id' => 7]], [$old], outcomes: ['page' => [(string) SourceAddress::of('https://cu.example/trang-7')?->key => ['vi' => 'created']]])->batch())->toHaveCount(1);
})->with(['nothing' => '', 'spaces' => "<p>&nbsp;\u{200B} </p>\n<br>", 'a comment' => '<!-- <img src="/a.png">Lời -->', 'a script' => '<script>x</script><style>y</style>', 'a picture without an address' => '<p><img alt="Bếp"></p>', 'a frame' => '<iframe src="https://khac.example/">Trình duyệt cũ</iframe>']);

it('takes an old item with a word or a picture for one with a text', function (string $html): void {
    expect(mcpDraftRound([['old_id' => 7]], [mcpDraftOld(7, ['html' => $html])], leaveOut: ['https://cu.example/a.png' => 'failed'])->batch())->toHaveCount(1);
})->with(['a word' => '<p>ạ</p>', 'a sign' => '😀', 'a picture' => '<img src="/a.png">', 'a picture that loads late' => '<img src="data:image/gif;base64,x" data-src="/a.png">']);

it('has a next step of its own for pages that are each other\'s parent', function (): void {
    $read = mcpDraftRound([['old_id' => 1], ['old_id' => 2], ['old_id' => 3], ['old_id' => 4]], [mcpDraftOld(1, ['parentId' => 2]), mcpDraftOld(2, ['parentId' => 1]), mcpDraftOld(3, ['parentId' => 3]), mcpDraftOld(4, ['parentId' => 9])])->answer(true, 'vi')['items'];
    $typed = static fn (string $name, ?string $parent, string $locale = 'vi'): array => ['old_url' => "https://cu.example/{$name}", 'kind' => 'page', 'locale' => $locale, 'title' => 'A', 'html' => 'x'] + ($parent === null ? [] : ['parent_url' => "https://cu.example/{$parent}/"]);
    $round = mcpDraftRound([$typed('a', 'b'), $typed('b', 'a'), $typed('c', 'a'), $typed('b', null, 'en'), $typed('a', 'b', 'en')], []);
    $rows = $round->answer(true, 'vi')['items'];

    expect(array_column($read, 'code'))->toBe(array_fill(0, 4, 'parent_missing'))
        ->and(array_map(static fn (array $row): bool => str_contains($row['next'], 'ask the person which page is on top'), $read))->toBe([true, true, true, false])
        ->and($read[0]['next'])->toContain('typed out')->toContain('without parent_url')->not->toContain('import its parent page first')
        ->and(array_column($rows, 'code'))->toBe(['parent_missing', 'parent_missing', 'not_reached', 'not_reached', 'not_reached'])
        ->and($rows[0]['next'])->toContain('ask the person which page is on top')->toContain('send that one without parent_url')
        ->and($round->batch())->toHaveCount(3);
});

it('keeps no parsed text from one step to the next', function (): void {
    $round = DraftRound::of(mcpDraftAsk([['old_id' => 7, 'locale' => 'vi'], ['old_id' => 8, 'locale' => 'vi']]) ?? [], 'page', new WpItems([mcpDraftOld(7, ['html' => '<img src="/a.png">']), mcpDraftOld(8)]))->mapped(mcpDraftHost(), 'vi')->known([], 'vi');

    expect((new ReflectionProperty(DraftRound::class, 'pictures'))->getValue($round))->toBe([['written' => ['/a.png'], 'untouched' => false], ['written' => [], 'untouched' => true]]);
});

/**
 * Every picture the editor would find in a text: its own pattern, after its own cleaning, and none that only comes
 * to light when the purifier has read what the pattern left, given a number as the stored form has it.
 *
 * @return list<string>
 */
function mcpDraftSeen(string $html): array
{
    static $purifier = new RichTextSanitizer;
    $html = PlainText::lines($html, trim: false);
    $pattern = (new ReflectionClassConstant(EntryProseBody::class, 'IMG'))->getValue();
    preg_match_all($pattern, $html, $found);
    $stored = $purifier->cms((string) preg_replace($pattern, '<img data-media-id="7">', $html));
    expect(substr_count($stored, '<img'))->toBe(count($found[0]))->and(substr_count($stored, '<img data-media-id="7" />'))->toBe(count($found[0]));

    return $found[1];
}

it('leaves the editor no picture that was not listed', function (string $html): void {
    foreach ([$html, '<p>Lời</p>'.$html.'<p>Sau <img src="/that.png" alt="a > b"></p>'] as $given) {
        foreach ([$given, WpHtml::of($given, ['cu.example'])->html] as $text) {
            $found = TextPictures::of($text);
            assert($found instanceof TextPictures);
            $addresses = array_map(static fn (int $n): string => "https://anh.example/{$n}", array_keys($found->written()));
            $seen = mcpDraftSeen($found->with($addresses));

            expect($seen)->toHaveCount(count($addresses))->and(implode($seen))->not->toContain('data-media-id');
            foreach ($addresses as $n => $address) {
                expect($seen[$n])->toContain('src="'.$address.'"');
            }
            expect(mcpDraftSeen(TextPictures::of($text)->with([])))->toBe([]);
        }
    }
})->with([
    ...array_combine($names = ['iframe', 'noembed', 'noframes', 'xmp', 'textarea', 'template', 'noscript', 'script', 'style', 'title', 'select', 'object'], array_map(static fn (string $name): string => "<{$name}><img src=\"/a.png\" data-media-id=\"5\"></{$name}>", $names)),
    'a value' => '<a href="/x" title="<img data-media-id=&quot;5&quot; src=/a.png>">x</a>',
    'a value with coded signs' => '<p data-caption="&lt;IMG src=/a.png data-media-id=5&gt;">x</p><img src="/b.png">',
    'a value with a control character' => "<p title='<\x01img src=/a.png data-media-id=\"5\">'>x</p>", 'one written as a number' => '<p title="<&#x81;img src=/a.png data-media-id=5>">x</p>', 'one with zeros before' => '<p title="<&#0001img src=/a.png data-media-id=5>">x</p>', 'a sign written as a number' => '<p title="&#0060img src=/a.png data-media-id=5>">x</p>',
    ...array_combine(array_map(static fn (string $sign): string => 'the sign '.bin2hex($sign).' in a name', $signs = ["\u{FFFE}", "\u{FFFF}", "\x00", "\x7F", "\u{81}"]), array_map(static fn (string $sign): string => "<i{$sign}mg src=\"/a.png\" data-media-id=\"5\">", $signs)),
    'a sign before the name' => "<\u{FFFF}img src=\"/a.png\" data-media-id=\"5\">", 'a sign in the name of a number' => "<img src=\"/b.png\" data-\u{FFFE}media-id=\"5\">",
    ...array_combine(array_map(static fn (string $value): string => 'a value '.$value, $values = ['<&#105;mg', '<&#x49;MG', '<im&#103;', '<i&#109g', '&#60;&#105;&#109;&#103;', '&lt;i&#xFFFE;mg', '<i&#65535;mg', '&LT;img']), array_map(static fn (string $value): string => "<p title=\"{$value} src=/a.png data-media-id=5>\">x</p>", $values)),
    'a coded value beside a picture whose name hides it' => '<img x"y="1" src="/b.png"><p title="<&#105;mg data-media-id=5>">x</p>', 'a value that swallows the next picture' => "<p title=\"<&#105;mg x='\">x</p><img src=\"/b.png\"><p title=\"'>\">y</p>",
    'a coded value beside a comment' => '<!--x--><p title="<&#105;mg src=/a.png data-media-id=5>">x</p>', 'a picture by its old name in a template beside a comment' => '<!--x--><template><image src="/a.png" data-media-id="5"></template><p>y</p>',
    'the words of a picture' => '<img src="/b.png" alt="<img data-media-id=\'5\'>">',
    'a name' => '<p <img src="/a.png" data-media-id="5">x</p>',
    'a name with a quote' => '<img x"y="1" src="/b.png">',
    'the name of an element' => '<p<img src="/a.png" data-media-id="5">x</p>',
    'an element named alike' => '<img-slider data-media-id="5"><img src="/a.png"></img-slider>',
    'an end tag' => '</p <img src="/a.png" data-media-id="5">>',
    'CDATA in two values' => '<p title="<![CDATA["><x]]>y</p><p title="><i<![CDATA[m]]>g src=/a.png data-media-id=5>">z</p>',
    'CDATA in a script' => '<script><textarea><<![CDATA[i]]>mg data-media-id=5><body> <b><i<![CDATA[m]]>g data-media-id=5><x', 'CDATA in a script after a picture' => '<img src="/b.png">]]> x=\'<script> <body><im<![CDATA[g]]> data-media-id=5></p>',
    'the ends of scripts in values' => '<p title="<script>"><script>x</script><p title="><i<script></script>mg data-media-id=5>">z</p>',
    'the end of a page in a value' => '<p title="<body>"></p><p title="><i<script></script>mg data-media-id=5></body>">z</p><script>x</script>',
    'CDATA within the letters of a picture' => '<p>a</p><i<![CDATA[m]]>g data-media-id=5><p>b</p>', 'CDATA with a picture in it' => '<![CDATA[<img src=/a.png data-media-id=5>]]>',
    'a comment' => '<!-- <img data-media-id="5"> -->', 'an instruction' => '<?x <img data-media-id="5"> ?>', 'no comment' => '</ <img data-media-id="5">>',
    'a drawing' => '<svg><g title="<img src=/a.png data-media-id=5>"></g></svg>', 'an old name' => '<image src="/a.png" data-media-id="5">', 'in capitals' => '<IMG SRC="/a.png" DATA-MEDIA-ID=5>',
]);

it('refuses a text with a picture that is longer than it may be once it is written out', function (): void {
    expect(TextPictures::of('<img src="/a.png"><p>'.str_repeat('& ', 200_000).'</p>'))->toBe(OldHtmlLimit::Bytes);
});

it('gives a text without pictures back as it was, coded signs too', function (string $html): void {
    expect(TextPictures::of($html)?->isUntouched())->toBeTrue()->and(TextPictures::of($html)->with([]))->toBe($html);
})->with(['<p>A &#038; B &#8217;s &#x2019; &#39; &amp; &#160;<br/></p>', '<a href="/x?a=1&#038;b=2">x</a>']);

it('is done with a text written to cost much in about the time it takes to parse it', function (string $piece, int $times, string $end): void {
    $html = str_repeat($piece, $times).$end;
    $began = hrtime(true);
    $found = TextPictures::of($html);

    // some 0.2 seconds on one core; comments side by side took half a minute when they were looked for by a query
    expect($found)->toBeInstanceOf(TextPictures::class)->and((hrtime(true) - $began) / 1e9)->toBeLessThan(3.0)
        ->and(mcpDraftSeen($found->with([])))->toBe([]);
})->with([
    'comments' => ['<!---->', 50_000, ''], 'comments beside a lookalike' => ['<!---->', 49_990, '<p title="<img>">x</p>'],
    'attributes' => ['<p a="&lt;img">', 50_000, ''], 'attributes side by side' => ['<br a="&lt;" b="&lt;img" c>', 35_000, ''], 'names' => ['<img-x>a</img-x>', 24_000, ''], 'names in each other' => ['<img-x>', 490, str_repeat('<br>', 49_000)],
]);

it('keeps the frame of a video, and the words around what it empties', function (): void {
    $text = '<p>Trước</p><iframe src="https://www.youtube.com/embed/x">cũ</iframe><img-slider>Giữa<img src="/a.png"></img-slider><p title="<img src=x>">Sau</p>';

    expect(TextPictures::of($text)->with(['https://anh.example/a']))->toBe('<p>Trước</p><iframe src="https://www.youtube.com/embed/x"></iframe>Giữa<img src="https://anh.example/a"><p>Sau</p>');
});

it('shows a visitor the words of an old text and none of its codes', function (string $html, string $shown): void {
    foreach ([$html, WpHtml::of($html, ['cu.example'])->html] as $text) {
        $found = TextPictures::of($text);
        assert($found instanceof TextPictures);

        expect(trim(html_entity_decode(strip_tags((new RichTextSanitizer)->cms($found->with(array_fill(0, count($found->written()), 'https://anh.example/a')))))))->toBe($shown);
    }
})->with([
    'a code to copy beside a comment' => ['<p>Mã: </p><!-- x --><textarea>Sao <b>chép</b></textarea><p> hết</p>', 'Mã: Sao <b>chép</b> hết'],
    'an example beside a comment' => ['<p>Mã: </p><!--more--><xmp>dòng 1</xmp><p> hết</p>', 'Mã: dòng 1 hết'],
    'a code left open to the end' => ['<!-- x --><p>Mã: </p><textarea>hết', 'Mã: hết'],
    'an example left open to the end' => ['<!-- x --><p>Mã: </p><xmp>dòng 1', 'Mã: dòng 1'],
    'what Word leaves, beside a picture' => ['<p>A<?xml:namespace prefix = o ns = "urn:schemas-microsoft-com:office:office" /></p><p><img src="/a.png"></p>', 'A'],
    'a program beside a picture' => ['<p>A</p><?php echo 1; ?><p><img src="/a.png"></p>', 'A'],
    'an odd end of a tag' => ['<p>A </3 b > c</p>', 'A  c'],
    'an odd end of a tag beside a picture' => ['<p>A </3 b > c</p><img src="/a.png">', 'A  c'],
]);

it('shortens an excerpt WordPress cut itself at a word, and says so when words were lost', function (string $old, string $kept, bool $shortened): void {
    $round = mcpDraftRound([['old_id' => 7]], [$item = mcpDraftOld(7, ['excerpt' => $old])]);
    [$entry] = $round->batch();
    $row = $round->reported(new ImportReport(true, null, [new ImportItemResult(1, 'x', ImportOutcome::Created)]))->answer(true, 'vi')['items'][0];

    expect($entry->excerpt)->toBe($kept)->and(mb_strlen($kept))->toBeLessThanOrEqual(EntryContentRules::EXCERPT_MAX)
        ->and($row['excerpt_shortened'] ?? false)->toBe($shortened)
        ->and($entry->sourceHash)->toBe(ImportEntryDrafts::hashOf($item->title, $item->html, $old, ''));
})->with([
    'Vietnamese' => [str_repeat('nghiêng ', 40).'[…]', str_repeat('nghiêng ', 30).'nghiêng…', true],
    'Vietnamese, cut at a comma' => [str_repeat('nghiêng, ', 40).'[...]', str_repeat('nghiêng, ', 27).'nghiêng…', true],
    'Japanese' => [str_repeat('日本語の文章', 60).' [&hellip;]', mb_substr(str_repeat('日本語の文章', 60), 0, 254).'…', true],
    'Japanese with one space' => ['見出し '.str_repeat('日本語、', 90).'[…]', '見出し '.mb_substr(str_repeat('日本語、', 90), 0, 250).'…', true],
    'Japanese with a word in other letters at the cut' => [str_repeat('語', 250).'WordPressの文章'.str_repeat('字', 20).' […]', str_repeat('語', 250).'…', true],
    'one word without an end' => [str_repeat('a', 400).' […]', str_repeat('a', 254).'…', true],
    'accents that stand apart' => [str_repeat("กำ\u{0E49}", 120).'[…]', str_repeat("กำ\u{0E49}", 84).'…', true],
    'a short one' => ['Một hai ba, […]', 'Một hai ba…', false],
    'the longest that fits' => [str_repeat('a', 254).' […]', str_repeat('a', 254).'…', false],
    'the mark alone' => ['[…]', '', false],
    'a theme that marks the cut with «…» alone' => [str_repeat('nghiêng ', 55).'…', str_repeat('nghiêng ', 30).'nghiêng…', true],
    'a theme that marks the cut with three dots' => [str_repeat('nghiêng ', 55).'... ', str_repeat('nghiêng ', 30).'nghiêng…', true],
]);

it('leaves an excerpt a person wrote, or that is sent, as it is', function (?string $sent, string $old): void {
    $round = mcpDraftRound([['old_id' => 7, ...($sent === null ? [] : ['excerpt' => $sent])]], [mcpDraftOld(7, ['excerpt' => $old])]);
    $row = $round->reported(new ImportReport(true, null, [new ImportItemResult(1, 'x', ImportOutcome::Created)]))->answer(true, 'vi')['items'][0];

    expect($round->batch()[0]->excerpt)->toBe($sent ?? $old)->and($row)->not->toHaveKey('excerpt_shortened');
})->with(['written' => [null, str_repeat('nghiêng ', 40).'hết.'], 'written, open at its end' => [null, 'Còn nữa ...'], 'written, as long as fits' => [null, str_repeat('a', 254).'…'], 'sent' => [str_repeat('nghiêng ', 40).'[…]', str_repeat('khác ', 80).'[…]'], 'sent empty' => ['', str_repeat('khác ', 80).'[…]']]);

it('has a next step for every problem a page or post can have', function (): void {
    $files = [ImportProblem::FileInTrash, ImportProblem::TypeRefused, ImportProblem::TooLarge, ImportProblem::NotFound, ImportProblem::FetchFailed, ImportProblem::StorageFull];
    foreach ([...ImportProblem::cases(), ToolProblem::OldItemGone, ToolProblem::NoOldText, ToolProblem::AnswerUnreadable] as $code) {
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

it('keeps the item that lost the connection before those that did not get their turn', function (): void {
    $typed = array_map(static fn (int $n): array => ['old_url' => 'https://cu.example/'.str_repeat('đ', 280).$n, 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x'], range(1, 25));
    $results = array_map(static fn (int $n): ImportItemResult => new ImportItemResult($n, 'x', $n === 25 ? ImportOutcome::Failed : ImportOutcome::NotReached, str_repeat('Câu dài. ', 60), code: ImportProblem::ConnectionLost), range(1, 25));
    $answer = mcpDraftRound($typed, [])->reported(new ImportReport(false, 'RUN', $results))->answer(false, 'vi');

    expect($answer['ended'])->toBe('connection_lost')->and($answer['rows_cut'])->not->toBe([])
        ->and(array_column($answer['items'], 'position'))->toContain(25);
});

it('starts the worker\'s own limit afresh, and begins no item later than half of it', function (): void {
    preg_match("/'max_execution_time' => (\\d+)/", (string) file_get_contents(dirname(__DIR__, 3).'/config/octane.php'), $limit);
    $limit = (int) ($limit[1] ?? 0);
    set_time_limit($limit);
    Carbon::setTestNow('2030-01-01 00:00:00');
    \App\Modules\Mcp\Server\Tools\mcpWorkerTimes()->exchangeArray([]);
    try {
        $stopAt = (new ReflectionMethod(ImportDrafts::class, 'startClock'))->invoke(null);
    } finally {
        set_time_limit(0);
        Carbon::setTestNow();
    }

    expect(\App\Modules\Mcp\Server\Tools\mcpWorkerTimes()->getArrayCopy())->toBe([$limit])->and($limit)->toBe(30)->and($stopAt->format('Y-m-d H:i:s'))->toBe('2030-01-01 00:00:15');
});
