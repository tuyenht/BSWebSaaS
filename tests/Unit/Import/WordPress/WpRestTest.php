<?php

use App\Modules\Import\Enums\WpReadProblem;
use App\Modules\Import\Exceptions\WpReadRefused;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\TranslationGroups;
use App\Modules\Import\WordPress\WpRest;
use App\Modules\Import\WordPress\WpSlug;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Tenancy\Context\CurrentSite;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

/*
 * Reading an old WordPress website over its public REST. DNS is answered by the test and every request by
 * Http::fake: nothing leaves this process.
 */

const WP_REST_IP = '93.184.216.34';

beforeEach(function (): void {
    $app = new Container;
    $app->instance('config', new Repository(['tenancy' => ['primary_base' => 'web.example']]));
    $app->instance(Factory::class, new Factory);
    Container::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    Http::preventStrayRequests();
});
afterEach(function (): void {
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
    Container::setInstance(null);
});

/** @param list<string> $ips */
function wpRest(array $ips = [WP_REST_IP], int $requests = 4, float $seconds = 20.0, int $openTransactions = 0, ?CurrentSite $site = null, ?SafeHttp $http = null): WpRest
{
    $connection = new class($openTransactions) extends Connection
    {
        public function __construct(private readonly int $open)
        {
            parent::__construct(static fn (): never => throw new LogicException('No database here.'));
        }

        public function transactionLevel(): int
        {
            return $this->open;
        }
    };
    $db = new ConnectionResolver(['test' => $connection]);
    $db->setDefaultConnection('test');

    return new WpRest($http ?? new SafeHttp(static fn (string $host): array => $ips), $site ?? new CurrentSite, $db, SourceHost::of('cu.example', ['moi.example']), $requests, $seconds);
}

/**
 * An answer, made anew for each request: a body can be read once.
 *
 * @param  array<string, string>  $headers
 */
function wpJson(mixed $body, int $status = 200, array $headers = []): Closure
{
    return static fn (): PromiseInterface => Http::response(is_string($body) ? $body : (string) json_encode($body), $status, ['Content-Type' => 'application/json; charset=UTF-8', ...$headers]);
}

/**
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function wpEntry(int $id, array $with = []): array
{
    return [
        'id' => $id, 'type' => 'page', 'link' => "https://cu.example/trang-{$id}/", 'slug' => "trang-{$id}",
        'title' => ['rendered' => "Trang {$id}"], 'parent' => 0, 'content' => ['rendered' => "<p>Văn bản {$id}</p>", 'protected' => false],
        ...$with,
    ];
}

function wpRefusal(Closure $read): WpReadRefused
{
    try {
        $read();
    } catch (WpReadRefused $e) {
        return $e;
    }
    throw new LogicException('Nothing was refused.');
}

/** A request that fails as cURL reports it. */
function wpFailure(int $error, float $connectTime, int $verify = 0): Closure
{
    return static fn (Request $request): PromiseInterface => Create::rejectionFor(new ConnectException(
        "cURL error {$error} for {$request->url()}", $request->toPsrRequest(), null, ['errno' => $error, 'connect_time' => $connectTime, 'ssl_verify_result' => $verify],
    ));
}

/** @return list<string> */
function wpSent(): array
{
    return Http::recorded()->map(static fn (array $pair): string => rawurldecode($pair[0]->url()))->all();
}

it('lists one page of a type without texts, and asks for nothing personal', function (): void {
    Http::fake(['*' => wpJson([wpEntry(12, ['parent' => 3, 'lang' => 'vi', 'translations' => ['vi' => 12, 'en' => 15]]), wpEntry(9)], headers: ['X-WP-Total' => '40'])]);

    $list = wpRest()->page('page', 2, 'vi');

    expect($list->total)->toBe(40)
        ->and($list->problems)->toBe([])
        ->and(array_column($list->items, 'id'))->toBe([12, 9])
        ->and($list->items[0]->link)->toBe('https://cu.example/trang-12/')
        ->and($list->items[0]->title)->toBe('Trang 12')
        ->and($list->items[0]->parentId)->toBe(3)
        ->and($list->items[0]->language)->toBe('vi')
        ->and($list->items[0]->translations)->toBe(['vi' => 12, 'en' => 15])
        ->and($list->items[1]->language)->toBeNull()
        ->and($list->items[1]->translations)->toBe([])
        ->and(wpSent())->toBe(['https://cu.example/wp-json/wp/v2/pages?page=2&per_page=25&orderby=id&_fields=id,type,link,slug,title,parent,lang,translations&lang=vi']);
});

it('reads items by id in the order asked for, with their text as it is', function (): void {
    $full = wpEntry(7, [
        'slug' => '%e4%bc%9a%e7%a4%be', 'title' => ['rendered' => 'Ống  &lt;10mm <b>&#8211;</b> <10mm&nbsp;Hoa&#768;'],
        'content' => ['rendered' => "<p>Một</p>\n<script>x</script>", 'protected' => false],
        'excerpt' => ['rendered' => "<p>Tóm tắt</p>\n<p>hai</p>", 'protected' => false],
        'date_gmt' => '2019-05-06T07:08:09', 'modified_gmt' => '2024-01-02T03:04:05', 'featured_media' => 88,
        'yoast_head_json' => ['title' => 'Tiêu đề &amp; tên', 'description' => 'Mô tả'],
    ]);
    Http::fake([
        '*/wp/v2/pages*' => wpJson([wpEntry(5, ['content' => ['rendered' => '', 'protected' => false]]), $full]),
        '*/wp/v2/media*' => wpJson([['id' => 88, 'source_url' => 'https://anh-cu.example/a.jpg']]),
    ]);

    $read = wpRest()->items('page', [7, 5, 6]);
    $item = $read->items[0];

    expect(array_column($read->items, 'id'))->toBe([7, 5])
        ->and($read->missing)->toBe([6])
        ->and($read->problems)->toBe([])
        ->and($read->withoutCover)->toBe([])
        ->and($item->title)->toBe('Ống <10mm – <10mm Hoà')
        ->and($item->html)->toBe("<p>Một</p>\n<script>x</script>")
        ->and($item->excerpt)->toBe('Tóm tắt hai')
        ->and($item->seoTitle)->toBe('Tiêu đề & tên')
        ->and($item->seoDescription)->toBe('Mô tả')
        ->and($item->publishedAt?->format(DATE_ATOM))->toBe('2019-05-06T07:08:09+00:00')
        ->and($item->modifiedAt?->format(DATE_ATOM))->toBe('2024-01-02T03:04:05+00:00')
        ->and($item->coverUrl)->toBe('https://anh-cu.example/a.jpg')
        ->and($item->slug)->toBe('%e4%bc%9a%e7%a4%be')
        ->and(WpSlug::of($item->slug))->toBe('')
        // an almost empty text is an answer, not a fault
        ->and($read->items[1]->html)->toBe('')
        ->and($read->items[1]->coverUrl)->toBeNull()
        ->and(wpSent()[0])->toContain('/wp-json/wp/v2/pages?include=7,5,6&per_page=3&orderby=id&_fields=')
        ->and(wpSent()[0])->toEndWith('yoast_head_json.title,yoast_head_json.description')
        ->and(implode(' ', wpSent()))->not->toContain('author')
        ->and(wpSent()[1])->toBe('https://cu.example/wp-json/wp/v2/media?include=88&per_page=1&orderby=id&_fields=id,source_url');
});

it('names the items whose cover could not be read', function (Closure $media): void {
    Http::fake(['*/wp/v2/pages*' => wpJson([wpEntry(1, ['featured_media' => 88]), wpEntry(2)]), '*/wp/v2/media*' => $media]);

    $read = wpRest()->items('page', [1, 2]);

    expect(array_column($read->items, 'id'))->toBe([1, 2])->and($read->withoutCover)->toBe([1]);
})->with([
    'pictures are closed' => fn () => wpJson(['code' => 'rest_forbidden'], 401),
    'the list of pictures is on another website' => fn () => Http::response('', 302, ['Location' => 'https://khac.example/anh']),
    'the list of pictures goes round in a circle' => fn () => fn (Request $request) => Http::response('', 302, ['Location' => $request->url()]),
    'an address on another port' => fn () => wpJson([['id' => 88, 'source_url' => 'https://cu.example:22/a.jpg']]),
    'the list of pictures is broken' => fn () => wpJson([], 500),
    'the list of pictures is no data' => fn () => wpJson('[{"id":88'),
    'the list of pictures is far too long' => fn () => wpJson(str_repeat(' ', WpRest::MAX_BYTES + 1)),
    'the picture is gone' => fn () => wpJson([]),
    'another picture' => fn () => wpJson([['id' => 89, 'source_url' => 'https://cu.example/a.jpg']]),
    'no address' => fn () => wpJson([['id' => 88, 'source_url' => 'javascript:x']]),
    'not text' => fn () => wpJson([['id' => 88, 'source_url' => ['https://cu.example/a.jpg']]]),
    'an address from the folder of a page' => fn () => wpJson([['id' => 88, 'source_url' => '../a.jpg']]),
    'an address a browser takes for another host' => fn () => wpJson([['id' => 88, 'source_url' => '/\\khac.example/a.jpg']]),
    'another host on another port, without a scheme' => fn () => wpJson([['id' => 88, 'source_url' => '//anh-cu.example:22/a.jpg']]),
]);

it('gives a cover that leaves its host out as it was written', function (string $written): void {
    Http::fake(['*/wp/v2/pages*' => wpJson([wpEntry(1, ['featured_media' => 88])]), '*/wp/v2/media*' => wpJson([['id' => 88, 'source_url' => " {$written} "]])]);
    $read = wpRest()->items('page', [1]);

    expect($read->items[0]->coverUrl)->toBe($written)->and($read->withoutCover)->toBe([]);
})->with(['/wp-content/uploads/a.jpg', '//anh-cu.example/a.jpg']);

it('does not give an item without its cover when the cover may be read a little later', function (Closure $media, WpReadProblem $problem): void {
    Http::fake(['*/wp/v2/pages*' => wpJson([wpEntry(1, ['featured_media' => 88])]), '*/wp/v2/media*' => $media]);

    expect(wpRefusal(fn () => wpRest()->items('page', [1]))->problem)->toBe($problem);
})->with([
    'busy' => [fn () => wpJson([], 503), WpReadProblem::Busy],
    'no connection' => [fn () => wpFailure(CURLE_COULDNT_CONNECT, 0.0), WpReadProblem::Unreachable],
    'too slow' => [fn () => wpFailure(CURLE_OPERATION_TIMEOUTED, 0.02), WpReadProblem::OutOfTime],
]);

it('pairs four languages, though one item lists only some of them', function (): void {
    $all = ['vi' => 1, 'ja' => 2, 'en' => 3, 'zh' => 4];
    Http::fake(['*' => wpJson([
        wpEntry(4, ['lang' => 'zh', 'translations' => $all]), wpEntry(3, ['lang' => 'en', 'translations' => ['vi' => 1, 'ja' => 2, 'en' => 3]]),
        wpEntry(2, ['lang' => 'ja', 'translations' => $all]), wpEntry(1, ['lang' => 'vi', 'translations' => $all]),
    ])]);

    $groups = TranslationGroups::of(wpRest()->page('page')->items);
    $group = $groups->groups[0];
    ksort($group);

    expect($groups->mismatched)->toBe([])->and($groups->groups)->toHaveCount(1)->and($group)->toBe(['en' => 3, 'ja' => 2, 'vi' => 1, 'zh' => 4]);
});

it('leaves out an entry that is not what WordPress gives, names the field, and reads the others', function (mixed $entry, string $field, ?int $id = 8): void {
    Http::fake(['*' => wpJson([$entry, wpEntry(1)])]);

    $list = wpRest()->page('page');

    expect($list->problems)->toBe([['id' => $id, 'field' => $field]])->and(array_column($list->items, 'id'))->toBe([1]);
})->with([
    'not an entry' => ['x', 'id', null],
    'no id' => [['type' => 'page'], 'id', null],
    'id 0' => [wpEntry(0), 'id', null],
    'a negative id' => [wpEntry(-8), 'id', null],
    'a huge id' => [['id' => 1e30] + wpEntry(8), 'id', null],
    'a huge id in digits' => [['id' => '99999999999999999999'] + wpEntry(8), 'id', null],
    'id is a list' => [['id' => [8]] + wpEntry(8), 'id', null],
    'another type' => [wpEntry(8, ['type' => 'product']), 'type'],
    'no link' => [wpEntry(8, ['link' => null]), 'link'],
    'a link elsewhere' => [wpEntry(8, ['link' => 'https://khac.example/x']), 'link'],
    'a link that is a script' => [wpEntry(8, ['link' => 'javascript:alert(1)']), 'link'],
    'a link with a user name' => [wpEntry(8, ['link' => 'https://cu.example@khac.example/']), 'link'],
    'a link with a port' => [wpEntry(8, ['link' => 'https://cu.example:8080/x']), 'link'],
    'a very long link' => [wpEntry(8, ['link' => 'https://cu.example/'.str_repeat('a', 3000)]), 'link'],
    'slug is a number' => [wpEntry(8, ['slug' => 8]), 'slug'],
    'a very long slug' => [wpEntry(8, ['slug' => str_repeat('a', 2001)]), 'slug'],
    'title is bare text' => [wpEntry(8, ['title' => 'Trang']), 'title'],
    'title without its text' => [wpEntry(8, ['title' => ['raw' => 'x']]), 'title'],
    'a very long title' => [wpEntry(8, ['title' => ['rendered' => str_repeat('a', 4001)]]), 'title'],
    'a negative parent' => [wpEntry(8, ['parent' => -1]), 'parent'],
    'lang is a list' => [wpEntry(8, ['lang' => ['vi']]), 'lang'],
    'lang is no code' => [wpEntry(8, ['lang' => 'tiếng Việt']), 'lang'],
    'translations is text' => [wpEntry(8, ['translations' => 'en']), 'translations'],
    'translations without codes' => [wpEntry(8, ['translations' => [15, 16]]), 'translations'],
    'a translation that is no id' => [wpEntry(8, ['translations' => ['en' => 'x']]), 'translations'],
    'a negative translation' => [wpEntry(8, ['translations' => ['en' => -5]]), 'translations'],
    'behind a password' => [wpEntry(8, ['content' => ['rendered' => '', 'protected' => true]]), 'protected'],
    'a cover that is no id' => [wpEntry(8, ['featured_media' => 'a.jpg']), 'featured_media'],
    'a date that is not one' => [wpEntry(8, ['date_gmt' => '06/05/2019']), 'date_gmt'],
    'a day that does not exist' => [wpEntry(8, ['modified_gmt' => '2019-02-31T00:00:00']), 'modified_gmt'],
    'SEO title is a list' => [wpEntry(8, ['yoast_head_json' => ['title' => []]]), 'yoast_head_json'],
]);

it('refuses an item whose text did not come', function (): void {
    Http::fake(['*' => wpJson([array_diff_key(wpEntry(8), ['content' => 1])])]);

    expect(wpRest()->items('page', [8]))->items->toBe([])->problems->toBe([['id' => 8, 'field' => 'content']]);
});

it('takes what plugins and old imports really give', function (): void {
    Http::fake(['*' => wpJson([
        ['id' => '8'] + wpEntry(8, ['parent' => '3', 'lang' => 'zh-Hant', 'translations' => ['vi' => '5', 'en' => 0, 'ja' => null], 'date_gmt' => '0000-00-00T00:00:00', 'featured_media' => 0]),
        wpEntry(9, ['lang' => false, 'translations' => [], 'yoast_head_json' => null]),
        wpEntry(9, ['title' => ['rendered' => 'Lần hai']]),
    ])]);

    $list = wpRest()->page('page');

    expect($list->problems)->toBe([])
        ->and(array_column($list->items, 'id'))->toBe([8, 9])
        ->and($list->items[0])->parentId->toBe(3)->language->toBe('zh-Hant')->translations->toBe(['vi' => 5])->publishedAt->toBeNull()
        ->and($list->items[1])->language->toBeNull()->title->toBe('Trang 9');
});

it('drops entries nobody asked for, and the second of two with one id', function (): void {
    Http::fake(['*' => wpJson([wpEntry(99), wpEntry(5), wpEntry(5, ['title' => ['rendered' => 'Khác']]), ['id' => 'x']])]);

    $read = wpRest()->items('page', [5, 5]);

    expect($read->items)->toHaveCount(1)->and($read->items[0]->title)->toBe('Trang 5')->and($read->problems)->toBe([])->and($read->missing)->toBe([]);
});

it('takes no more entries than one page has', function (): void {
    Http::fake(['*' => wpJson(array_map(wpEntry(...), range(1, 60)))]);

    expect(wpRest()->page('page', perPage: 10)->items)->toHaveCount(10);
});

it('gives the addresses of parents, and leaves out what is not shown', function (): void {
    Http::fake(['*' => wpJson([['id' => 3, 'type' => 'page', 'link' => 'https://cu.example/cha/'], ['id' => 4, 'type' => 'page', 'link' => 'https://khac.example/'], ['id' => 5, 'type' => 'post', 'link' => 'https://cu.example/b/']])]);

    expect(wpRest()->addresses('page', [3, 4, 5, 6]))->toBe([3 => 'https://cu.example/cha/']);
});

it('names the types of content, and which of them give items', function (): void {
    Http::fake(['*' => wpJson([
        'post' => ['slug' => 'post', 'rest_base' => 'posts'], 'page' => ['rest_base' => 'pages'], 'product' => ['rest_base' => 'product'],
        'nav_menu_item' => ['rest_base' => 'menu-items'], 'wp_block' => ['rest_base' => 'blocks'],
        'xau' => ['rest_base' => '../users'], 'users' => ['rest_base' => 'users?x'], 'trong' => 'x', 'khong' => [],
        'nguoi' => ['rest_base' => 'users'], 'loi' => ['rest_base' => 'comments'], 7 => ['rest_base' => 'bay'],
    ])]);

    expect(wpRest()->types())->toBe([
        ['type' => 'post', 'base' => 'posts', 'readable' => true],
        ['type' => 'page', 'base' => 'pages', 'readable' => true],
        ['type' => 'product', 'base' => 'product', 'readable' => false],
    ])->and(wpSent())->toBe(['https://cu.example/wp-json/wp/v2/types']);
});

it('takes a total only when it is a number', function (?string $header, ?int $total): void {
    Http::fake(['*' => wpJson([['id' => 1]], headers: $header === null ? [] : ['X-WP-Total' => $header])]);

    expect(wpRest()->total('product'))->toBe($total);
})->with([['0', 0], ['62', 62], [null, null], ['', null], ['-5', null], ['4e3', null], ['nhiều', null], ['12, 13', null], ['99999999999999999999', null]]);

it('has no total for a type the old website keeps to itself, but tells when it cannot be reached', function (): void {
    Http::fake(['*/kin*' => wpJson(['code' => 'rest_forbidden'], 401), '*' => wpJson([], 500)]);

    expect(wpRest()->total('kin'))->toBeNull()
        ->and(wpRefusal(fn () => wpRest()->total('posts'))->problem)->toBe(WpReadProblem::Unreachable);
});

it('reads a page past the last one as empty', function (): void {
    Http::fake(['*' => wpJson(['code' => 'rest_post_invalid_page_number'], 400)]);

    expect(wpRest()->page('page', 99))->items->toBe([])->total->toBeNull();
});

it('refuses with a code for each way an old website says no', function (int $status, array $headers, WpReadProblem $problem, ?int $wait = null): void {
    Http::fake(['*' => wpJson(['code' => 'x', 'message' => 'bí mật'], $status, $headers)]);

    $refusal = wpRefusal(fn () => wpRest()->page('page'));

    expect($refusal->problem)->toBe($problem)
        ->and($refusal->status)->toBe($status)
        ->and($refusal->retryAfter)->toBe($wait)
        ->and($refusal->getMessage())->toBe($problem->value);
    Http::assertSentCount(1);
})->with([
    '400' => [400, [], WpReadProblem::Refused],
    '401' => [401, [], WpReadProblem::Refused],
    '403' => [403, [], WpReadProblem::Refused],
    '404' => [404, [], WpReadProblem::Refused],
    'a check for robots' => [503, ['cf-mitigated' => 'challenge'], WpReadProblem::Refused],
    'a check for robots that says 200' => [200, ['cf-mitigated' => 'challenge'], WpReadProblem::Refused],
    '429' => [429, ['Retry-After' => '30'], WpReadProblem::Busy, 30],
    '503' => [503, [], WpReadProblem::Busy],
    'a very long wait' => [503, ['Retry-After' => '999999999'], WpReadProblem::Busy, 3600],
    'a wait of nothing' => [429, ['Retry-After' => '0'], WpReadProblem::Busy, 1],
    'a wait until a date long past' => [429, ['Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT'], WpReadProblem::Busy, 1],
    'a wait until a far date' => [429, ['Retry-After' => 'Tue, 01 Jan 2199 00:00:00 GMT'], WpReadProblem::Busy, 3600],
    'a wait that is no number' => [429, ['Retry-After' => 'soon'], WpReadProblem::Busy],
    '500' => [500, [], WpReadProblem::Unreachable],
    '502' => [502, [], WpReadProblem::Unreachable],
]);

it('asks in the form without permalinks when the first one gives a page, and keeps to it', function (int $status): void {
    Http::fake(['*/wp-json/*' => fn () => Http::response('<html>Trang chủ</html>', $status, ['Content-Type' => 'text/html']), '*' => wpJson([wpEntry(1)], headers: ['X-WP-Total' => '1'])]);
    $rest = wpRest();

    expect($rest->page('page')->items)->toHaveCount(1)
        ->and($rest->total('posts'))->toBe(1)
        ->and(wpSent())->toHaveCount(3)
        ->and(wpSent()[1])->toStartWith('https://cu.example/?rest_route=/wp/v2/pages&page=1&')
        ->and(wpSent()[2])->toBe('https://cu.example/?rest_route=/wp/v2/posts&per_page=1&_fields=id');
})->with([200, 404]);

it('refuses a website that gives a page instead of data in both forms', function (): void {
    Http::fake(['*' => Http::response('<html></html>', 200, ['Content-Type' => 'text/html'])]);

    expect(wpRefusal(fn () => wpRest()->types())->problem)->toBe(WpReadProblem::Refused);
    Http::assertSentCount(2);
});

it('does not go round a closed door by the other form', function (): void {
    Http::fake(['*' => Http::response('<html></html>', 403, ['Content-Type' => 'text/html'])]);

    expect(wpRefusal(fn () => wpRest()->types())->problem)->toBe(WpReadProblem::Refused);
    Http::assertSentCount(1);
});

it('refuses an answer it cannot read', function (string $body): void {
    Http::fake(['*' => wpJson($body)]);

    expect(wpRefusal(fn () => wpRest()->page('page'))->problem)->toBe(WpReadProblem::Unreadable);
})->with([
    'nothing' => [''],
    'cut in the middle' => ['[{"id":1,"title":{"rend'],
    'broken letters' => ["[{\"id\":1,\"slug\":\"a\xFF\"}]"],
    'half a letter pair' => ['[{"id":1,"slug":"\ud800"}]'],
    'too deep' => [str_repeat('[', 65).str_repeat(']', 65)],
    'a number' => ['5'],
    'null' => ['null'],
    'one object where a list belongs' => ['{"id":1}'],
]);

it('stops taking an answer that grows past the limit, though it named no length', function (): void {
    $given = 0;
    $endless = new PumpStream(static function (int $length) use (&$given): string {
        $given += $length;

        return str_repeat('a', $length);
    });
    Http::fake(['*' => fn () => Http::response($endless, 200, ['Content-Type' => 'application/json'])]);

    expect(wpRefusal(fn () => wpRest()->page('page'))->problem)->toBe(WpReadProblem::TooBig)
        ->and($given)->toBeLessThan(WpRest::MAX_BYTES + 200_000);
});

it('does not build an answer of very many small parts', function (string $body): void {
    Http::fake(['*' => wpJson($body)]);
    $before = memory_get_usage();
    memory_reset_peak_usage();

    expect(wpRefusal(fn () => wpRest()->page('page'))->problem)->toBe(WpReadProblem::TooBig)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(20 * 1024 * 1024);
})->with([
    'lists' => fn () => '['.str_repeat('[0],', 1_000_000).'0]',
    'objects' => fn () => '['.str_repeat('{"a":0},', 600_000).'0]',
    'numbers' => fn () => '['.str_repeat('0,', 2_000_000).'0]',
]);

it('does not build an answer of many names, which could be chosen to be slow', function (Closure $body, Closure $read): void {
    Http::fake(['*' => wpJson($body())]);
    $began = hrtime(true);

    expect(wpRefusal(fn () => $read(wpRest()))->problem)->toBe(WpReadProblem::TooBig)
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(2.0);
})->with([
    'names of one object' => [fn () => '{'.implode(',', array_map(static fn (int $i): string => '"'.$i * 262_144 .'":0', range(1, 60_000))).'}', fn (WpRest $rest) => $rest->types()],
    'ids of many entries' => [fn () => '['.implode(',', array_map(static fn (int $i): string => '{"id":'.$i * 65_536 .'}', range(1, 49_000))).']', fn (WpRest $rest) => $rest->items('page', [1])],
]);

it('takes out characters that nobody sees and the database refuses', function (): void {
    Http::fake(['*' => wpJson([wpEntry(1, ['slug' => "gi\0a", 'content' => ['rendered' => "<p\x0Cid=\"x\">a\x02\n\tb\x0Bc</p>\0", 'protected' => false]])])]);

    $item = wpRest()->items('page', [1])->items[0];

    expect($item->slug)->toBe('gia')->and($item->html)->toBe("<p id=\"x\">a\n\tb c</p>");
});

it('is done at once with a large text that is never closed', function (string $end): void {
    Http::fake(['*' => wpJson('["'.str_repeat('\\"', 150_000).$end)]);
    $began = hrtime(true);

    expect(wpRefusal(fn () => wpRest()->page('page'))->problem)->toBe(WpReadProblem::Unreadable)
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(3.0);
})->with(['at a quote' => [''], 'in the middle of one' => ['\\']]);

it('reads a large text whose words look like such parts', function (string $piece, int $times): void {
    $text = str_repeat($piece, $times);
    Http::fake(['*' => wpJson([wpEntry(1, ['content' => ['rendered' => $text, 'protected' => false]])])]);

    expect(wpRest()->items('page', [1])->items[0]->html === $text)->toBeTrue();
})->with(['brackets and commas' => ['[{,', 1_500_000], 'quotes and backslashes' => ['"\\', 1_200_000], 'Vietnamese' => ['ệ, ', 600_000]]);

it('never reaches a private address, whatever the name says', function (string ...$ips): void {
    expect(wpRefusal(fn () => wpRest($ips)->types())->problem)->toBe(WpReadProblem::Unreachable);
    Http::assertNothingSent();
})->with([['127.0.0.1'], ['10.0.0.5'], ['169.254.169.254'], ['::ffff:10.0.0.5'], [WP_REST_IP, '192.168.1.1'], []]);

it('does not follow a move to another place, and names the host only when it can be read instead', function (string $to, ?string $host): void {
    Http::fake(['https://cu.example/wp-json/*' => Http::response('', 301, ['Location' => $to]), '*' => wpJson([])]);

    $refusal = wpRefusal(fn () => wpRest()->types());

    expect($refusal->problem)->toBe(WpReadProblem::Moved)->and($refusal->host)->toBe($host);
    Http::assertSentCount(1);
})->with([
    'to www' => ['https://www.cu.example/wp-json/wp/v2/types', 'www.cu.example'],
    'to another name' => ['https://khac.example/', 'khac.example'],
    'to a private address' => ['http://169.254.169.254/latest', null],
    'to this machine' => ['http://localhost/', null],
    'to the platform' => ['https://khach.web.example/', null],
    'to this website' => ['https://moi.example/', null],
    'to another port' => ['https://cu.example:8080/wp-json/', null],
    'down to http' => ['http://cu.example/wp-json/', null],
]);

it('follows a move on the same host', function (): void {
    Http::fake(['https://cu.example/wp-json/*' => Http::response('', 301, ['Location' => '/vi/wp-json/']), 'https://cu.example/vi/*' => wpJson([wpEntry(1)])]);

    expect(wpRest()->page('page')->items)->toHaveCount(1);
});

it('uses http only when no connection for https can be made, and keeps to it', function (int $error): void {
    Http::fake(['https://*' => wpFailure($error, 0.0), 'http://*' => wpJson([wpEntry(1)], headers: ['X-WP-Total' => '1'])]);
    $rest = wpRest();

    expect($rest->page('page')->items)->toHaveCount(1)->and($rest->total('posts'))->toBe(1);
    Http::assertSentCount(3);
})->with(['refused' => [CURLE_COULDNT_CONNECT], 'no answer to the connection' => [CURLE_OPERATION_TIMEOUTED]]);

it('stays with https when a connection was made', function (int $error, WpReadProblem $problem, float $connectTime = 0.02, int $verify = 0): void {
    Http::fake(['https://*' => wpFailure($error, $connectTime, $verify), 'http://*' => wpJson([])]);

    $refusal = wpRefusal(fn () => wpRest()->types());

    expect($refusal->problem)->toBe($problem)->and($refusal->getPrevious())->toBeNull()->and((string) $refusal->getMessage())->not->toContain('cu.example');
    Http::assertSentCount(1);
})->with([
    'a bad certificate' => [60, WpReadProblem::Unreachable],
    'no TLS there' => [CURLE_SSL_CONNECT_ERROR, WpReadProblem::Unreachable],
    'an answer cut in the middle' => [18, WpReadProblem::Unreachable],
    'too slow' => [CURLE_OPERATION_TIMEOUTED, WpReadProblem::OutOfTime],
    'too slow to agree on TLS' => [CURLE_OPERATION_TIMEOUTED, WpReadProblem::OutOfTime, 0.0, 1],
]);

it('tells a connection that was not made from one that was, over real connections on this machine', function (string $port, WpReadProblem $problem, array $schemes): void {
    Http::allowStrayRequests();
    $listen = static fn (int $waiting) => stream_socket_server('tcp://127.0.0.1:0', $error, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => $waiting]]));
    $number = static fn ($server): int => (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    $closed = $listen(1);
    $free = $number($closed);
    fclose($closed);
    // nobody accepts: with room in its line the connection is made and TLS gets no answer, with none it is not made
    $server = $listen(1);
    $full = [];
    for ($i = 0; $port === 'full' && $i < 4; $i++) {
        $full[] = @stream_socket_client('tcp://127.0.0.1:'.$number($server), $error, $message, 0.2, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
    }
    // the made connection gets longer: a slow machine must not make it look like one that was not made
    $http = new class(['https' => $port === 'closed' ? $free : $number($server), 'http' => $free], $port === 'silent' ? 2.0 : 0.4) extends SafeHttp
    {
        /** @var list<string> */
        public array $asked = [];

        /** @param array<string, int> $ports */
        public function __construct(private readonly array $ports, private readonly float $wait)
        {
            parent::__construct(static fn (string $host): array => ['127.0.0.1']);
        }

        public function get(string $url, array $headers = [], float $timeout = 10, float $connectTimeout = 5, bool $sameHost = false, ?float $budget = null, int $maxBytes = self::MAX_BYTES, bool $plain = false): array
        {
            $this->asked[] = $scheme = explode(':', $url)[0];

            return parent::get(str_replace('cu.example', 'cu.example:'.$this->ports[$scheme], $url), $headers, $timeout, $this->wait, $sameHost, $budget, $maxBytes, $plain);
        }

        protected function allowsIp(string $ip): bool
        {
            return true;
        }
    };

    expect(wpRefusal(fn () => wpRest(http: $http)->types())->problem)->toBe($problem)->and($http->asked)->toBe($schemes);
})->with([
    'nothing listens for https' => ['closed', WpReadProblem::Unreachable, ['https', 'http']],
    'no answer to the connection' => ['full', WpReadProblem::Unreachable, ['https', 'http']],
    'connected, then silence' => ['silent', WpReadProblem::OutOfTime, ['https']],
]);

it('stays with https once it has answered', function (): void {
    Http::fake(fn (Request $request): PromiseInterface => $request->url() === 'https://cu.example/wp-json/wp/v2/types'
        ? wpJson([])() : wpFailure(CURLE_COULDNT_CONNECT, 0.0)($request));
    $rest = wpRest();
    $rest->types();

    expect(wpRefusal(fn () => $rest->total('posts'))->problem)->toBe(WpReadProblem::Unreachable);
    Http::assertSentCount(2);
});

it('sends no more requests than it was given, over all its questions', function (): void {
    Http::fake(['*' => wpJson([], headers: ['X-WP-Total' => '1'])]);
    $rest = wpRest(requests: 2);
    $rest->types();
    $rest->total('posts');

    expect(wpRefusal(fn () => $rest->total('pages'))->problem)->toBe(WpReadProblem::OutOfTime);
    Http::assertSentCount(2);
});

it('counts the time over all its questions, and what passes between them', function (): void {
    Http::fake(['*' => wpJson([])]);
    $rest = wpRest(seconds: 0.2);
    $rest->types();
    usleep(210_000);

    expect(wpRefusal(fn () => $rest->total('pages'))->problem)->toBe(WpReadProblem::OutOfTime);
    Http::assertSentCount(1);
});

it('gives each request the smaller of its own limit and the time left', function (float $seconds, float $most): void {
    $timeout = null;
    Http::fake(function (Request $request, array $options) use (&$timeout): PromiseInterface {
        $timeout = $options['timeout'];

        return wpJson([])();
    });
    wpRest(seconds: $seconds)->types();

    expect($timeout)->toBeLessThanOrEqual($most)->toBeGreaterThan($most - 1);
})->with([[20.0, 8.0], [3.0, 3.0]]);

it('is not used while a website or a transaction is open', function (Closure $rest): void {
    expect(fn () => $rest()->types())->toThrow(LogicException::class, 'outside any website context');
    Http::assertNothingSent();
})->with([
    'a transaction' => [fn (): WpRest => wpRest(openTransactions: 1)],
    'a website' => [function (): WpRest {
        $site = new CurrentSite;
        $site->setId(1);

        return wpRest(site: $site);
    }],
]);

it('refuses a question that is not one of ours, before anything is sent', function (Closure $ask): void {
    expect(fn () => $ask(wpRest()))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([
    'items of another type' => [fn (WpRest $rest) => $rest->items('product', [1])],
    'people' => [fn (WpRest $rest) => $rest->page('users')],
    'how many people' => [fn (WpRest $rest) => $rest->total('users')],
    'how many comments' => [fn (WpRest $rest) => $rest->total('comments')],
    'a path as a type' => [fn (WpRest $rest) => $rest->total('../../users')],
    'a query in a type' => [fn (WpRest $rest) => $rest->total('posts?status=draft')],
    'no ids' => [fn (WpRest $rest) => $rest->items('page', [])],
    'a negative id' => [fn (WpRest $rest) => $rest->items('page', [-1])],
    'too many ids' => [fn (WpRest $rest) => $rest->items('page', range(1, 26))],
    'page 0' => [fn (WpRest $rest) => $rest->page('page', 0)],
    'a language with a query' => [fn (WpRest $rest) => $rest->page('page', 1, 'vi&status=draft')],
]);

it('holds the codes a caller answers with', function (): void {
    expect(array_column(WpReadProblem::cases(), 'value'))->toBe([
        'old_site_unreachable', 'old_site_refused', 'source_is_this_website', 'source_host_invalid', 'source_moved',
        'old_site_busy', 'answer_unreadable', 'answer_too_big', 'out_of_time',
    ]);
});
