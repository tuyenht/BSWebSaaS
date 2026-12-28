<?php

declare(strict_types=1);

use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Mcp\Support\OldItemText;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

beforeEach(function (): void {
    $app = new Container;
    $app->instance('config', new Repository(['tenancy' => ['primary_base' => 'web.example']]));
    Container::setInstance($app);
});
afterEach(function (): void {
    Container::setInstance(null);
});

/** The hash the text $html of one old page is known by. */
function oldItemTextHash(string $html): string
{
    return OldItemText::of(new WpItem(id: 7, type: 'page', link: 'https://cu.example/a/', title: 'A', html: $html), SourceHost::of('cu.example', []))->hash;
}

const OLD_ITEM_TEXT_PAGE = '<section class="section" id="section_548481851"><div id="col-18549" class="col"><h2>Liên hệ</h2><p>Gọi <a href="/goi">số này</a></p><img src="https://cu.example/a.jpg" alt="Nhà"><p><a href="#section_548481851">Lên đầu</a></p><!-- made in 0.21 s --><iframe src="about:blank" data-lazy-src="https://video.example/a"></iframe><table><tbody><tr><td colspan="2">Giá</td></tr></tbody></table></div></section>';

it('knows a page nobody touched, although its theme numbers the blocks anew at every reading', function (string $read): void {
    expect(oldItemTextHash($read))->toBe(oldItemTextHash(OLD_ITEM_TEXT_PAGE));
})->with([
    'numbers of blocks, and links to them' => [strtr(OLD_ITEM_TEXT_PAGE, ['548481851' => '1401751440', 'col-18549' => 'col-91'])],
    'classes, styles and data for scripts' => [strtr(OLD_ITEM_TEXT_PAGE, ['class="col"' => 'class="col c-9f2" style="opacity:1" data-t="1798226"'])],
    'a comment' => [strtr(OLD_ITEM_TEXT_PAGE, ['0.21 s' => '0.34 s'])],
]);

it('tells a page as changed when its words, its order or an address in it changed', function (string $read): void {
    expect(oldItemTextHash($read))->not->toBe(oldItemTextHash(OLD_ITEM_TEXT_PAGE));
})->with([
    'a word' => [strtr(OLD_ITEM_TEXT_PAGE, ['Gọi' => 'Nhắn'])],
    'a heading that became a paragraph' => [strtr(OLD_ITEM_TEXT_PAGE, ['h2>' => 'p>'])],
    'two parts that changed places' => [strtr(OLD_ITEM_TEXT_PAGE, ['<h2>Liên hệ</h2>' => '', '</p><img' => '</p><h2>Liên hệ</h2><img'])],
    'a video that loads late' => [strtr(OLD_ITEM_TEXT_PAGE, ['video.example/a' => 'video.example/b'])],
    'how wide a cell is' => [strtr(OLD_ITEM_TEXT_PAGE, ['colspan="2"' => 'colspan="3"'])],
    'where a link leads' => [strtr(OLD_ITEM_TEXT_PAGE, ['"/goi"' => '"/nhan"'])],
    'a picture' => [strtr(OLD_ITEM_TEXT_PAGE, ['a.jpg' => 'b.jpg'])],
    'what a picture is said to show' => [strtr(OLD_ITEM_TEXT_PAGE, ['Nhà' => 'Kho'])],
]);
