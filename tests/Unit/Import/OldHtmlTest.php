<?php

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\Support\OldHtmlScan;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Import\Text\TextComparer;
use App\Modules\Import\WordPress\WpHtml;

/*
 * The door to the HTML parser: a text that would cost it too much is refused before it is parsed, with the
 * limit it passes, and an ordinary text, slips included, is never near one.
 */

/** @param Closure(int): string $piece */
function oldHtmlPieces(int $times, Closure $piece): string
{
    return implode('', array_map($piece, range(1, $times)));
}

/** @return array{?OldHtmlLimit, float} the limit, and the seconds it took to say so */
function oldHtmlRefusal(string $html): array
{
    $from = hrtime(true);
    $limit = OldHtmlScan::limit($html);

    return [$limit, (hrtime(true) - $from) / 1e9];
}

it('refuses a text that would cost the parser too much, at once and in both readers', function (Closure $text, OldHtmlLimit $limit): void {
    $html = $text();
    $from = hrtime(true);

    $compared = TextComparer::compare($html, $html);
    $cleaned = WpHtml::of($html, []);

    expect($compared->notRead)->toBe($limit)
        ->and($compared->same)->toBeFalse()
        ->and($compared->differences)->toBe([])
        ->and(TextComparer::compare('', $html)->notRead)->toBe($limit)
        ->and($cleaned->notRead)->toBe($limit)
        ->and($cleaned->html)->toBe('')
        ->and((hrtime(true) - $from) / 1e9)->toBeLessThan(3.0);
})->with([
    'more bytes than are read' => [fn (): string => str_repeat('a', OldHtmlScan::MAX_BYTES + 1), OldHtmlLimit::Bytes],
    'formatting left open before many paragraphs' => [fn (): string => '<p>'.oldHtmlPieces(450, fn (int $i): string => "<b a=$i>").'</p>'.str_repeat('<p>x</p>', 1000), OldHtmlLimit::Copied],
    'one long attribute left open before many paragraphs' => [fn (): string => '<p><b a="'.str_repeat('a', 100_000).'"></p>'.str_repeat('<p>x</p>', 1000), OldHtmlLimit::Copied],
    'one long attribute whose signs are written longer than they are read' => [fn (): string => '<p><b class="'.str_repeat('&', 10_000).'">'.str_repeat('<p>a', 3600), OldHtmlLimit::Copied],
    'elements inside each other' => [fn (): string => str_repeat('<div>', 40_000), OldHtmlLimit::Open],
    'attributes of one tag' => [fn (): string => '<p'.oldHtmlPieces(40_000, fn (int $i): string => " a$i").'>x</p>', OldHtmlLimit::Attributes],
    'attributes spread over many body tags' => [fn (): string => oldHtmlPieces(40_000, fn (int $i): string => "<body a$i>"), OldHtmlLimit::Attributes],
    'a new attribute name in every place' => [fn (): string => oldHtmlPieces(600, fn (int $i): string => '<br'.oldHtmlPieces(190, fn (int $k): string => " a$i-$k").'>'), OldHtmlLimit::Attributes],
    'a new tag name in every place' => [fn (): string => oldHtmlPieces(40_000, fn (int $i): string => "</a$i>"), OldHtmlLimit::Pieces],
    'formatting ended out of order' => [fn (): string => '<p><b a="'.str_repeat('a', 10_000).'">'.str_repeat('</i>', 900), OldHtmlLimit::Copied],
    'elements after a comment with an odd end' => [fn (): string => '<!--x--!>'.str_repeat('<div>', 501), OldHtmlLimit::Open],
    'a script whose end depends on a comment in it' => [fn (): string => '<script><!--<script></script><div>--></script>', OldHtmlLimit::Unclear],
    'more tags than are read' => [fn (): string => str_repeat('<br>', 100_000), OldHtmlLimit::Pieces],
    'comments' => [fn (): string => str_repeat('<!-->', 100_000), OldHtmlLimit::Pieces],
    'signs out of place in a tag' => [fn (): string => '<a '.str_repeat('"', 500_000).'>', OldHtmlLimit::Pieces],
    'slashes in a tag' => [fn (): string => '<a '.str_repeat('/', 500_000).'>', OldHtmlLimit::Pieces],
]);

it('refuses a text that is longer than it may be once it is written out', function (): void {
    $html = '<p>'.str_repeat('& ', 200_000).'</p>';

    expect(WpHtml::of($html, [])->notRead)->toBe(OldHtmlLimit::Bytes)->and(WpHtml::of($html, [])->html)->toBe('')
        ->and(WpHtml::of('<p>'.str_repeat('& ', 100_000).'</p>', [])->notRead)->toBeNull();
});

it('looks an address up once, however many blocks the link stands in', function (): void {
    $host = implode(array_map(mb_chr(...), range(0x4E00, 0x4E00 + 679)));
    foreach ([$host, mb_substr($host, 0, 250)] as $name) {
        $html = '<p><a href="//'.$name.'">'.str_repeat('<p>a', 14_000);
        $from = hrtime(true);
        // looked up first, then refused for its length
        expect(WpHtml::of($html, ['cu.example'])->notRead)->toBe(OldHtmlLimit::Bytes)->and((hrtime(true) - $from) / 1e9)->toBeLessThan(2.0);

        $from = hrtime(true);
        $compared = TextComparer::compare($html, $html, ['cu.example']);
        expect($compared->tooLong)->toBeTrue()->and($compared->factsMissing)->toBe([])->and((hrtime(true) - $from) / 1e9)->toBeLessThan(4.0);
    }
    // a longer one is not looked up at all, whatever would be left of it
    expect(SourceAddress::host('cu'.str_repeat("\u{AD}", 100).'.example'))->toBe('cu.example')
        ->and(SourceAddress::host('cu'.str_repeat("\u{AD}", 300).'.example'))->toBeNull();
});

it('is not fooled by tags that only look closed', function (string $unit): void {
    [$limit, $seconds] = oldHtmlRefusal(str_repeat($unit, 2000));

    expect($limit)->not->toBeNull()->and($seconds)->toBeLessThan(2.0);
})->with([
    'the end tag in a comment' => ['<div><!--</div>-->'],
    'the end tag in an attribute' => ['<div><img alt="</div>">'],
    'the end tag in a title' => ['<div><title></div></title>'],
    'the end tag out of reach in an object' => ['<div><object></div></object>'],
    'a form whose end is spent before' => ['<form><object></form></object></form>'],
    'an end tag of a row that is in no table' => ['<tr><option></tr>'],
    'a self-closing tag that is no drawing' => ['<div/>'],
    'a self-closing tag after the drawing has ended' => ['<svg><p><g/>'],
    'an empty tag that is not empty in a drawing' => ['<svg><input>'],
    'a second page start in a drawing' => ['<math><html></div>'],
    'a button in a drawing' => ['<svg><button><span></button></svg>'],
    'a list item that ends the block around it' => ['<li><div><li><ul></div>'],
    'a cell in no table, for a second table ended the first' => ['<table><tr><table></table><td><b></td></table>'],
    'formatting in a table but in no cell' => ['<table><b></table>'],
    'formatting around a table, ended in a cell' => ['<b><table><tr><td></b></td></tr></table>'],
    'a cell in no table, ended by nothing' => ['<i><td></p>'],
    'formatting crossed by a block' => ['<b><div></b></div>'],
    'a tag that is text in one reading only' => ['<svg><title><b></title></svg>'],
]);

it('reads up to each limit', function (): void {
    expect(OldHtml::body(str_repeat('a', OldHtmlScan::MAX_BYTES)))->not->toBeInstanceOf(OldHtmlLimit::class)
        ->and(OldHtmlScan::limit(str_repeat('<div>', 500)))->toBeNull()
        ->and(OldHtmlScan::limit(str_repeat('<div>', 501)))->toBe(OldHtmlLimit::Open)
        ->and(OldHtmlScan::limit('<p'.str_repeat(' a', 200).'>'))->toBeNull()
        ->and(OldHtmlScan::limit('<p'.str_repeat(' a', 201).'>'))->toBe(OldHtmlLimit::Attributes)
        ->and(OldHtmlScan::limit(oldHtmlPieces(2000, fn (int $i): string => "<br a$i><BR A$i>")))->toBeNull()
        ->and(OldHtmlScan::limit(oldHtmlPieces(2001, fn (int $i): string => "<br a$i>")))->toBe(OldHtmlLimit::Attributes)
        ->and(OldHtmlScan::limit(oldHtmlPieces(2000, fn (int $i): string => "</a$i></A$i>")))->toBeNull()
        ->and(OldHtmlScan::limit(oldHtmlPieces(2001, fn (int $i): string => "</a$i>")))->toBe(OldHtmlLimit::Pieces)
        ->and(OldHtmlScan::limit(str_repeat('<br>', 50_000)))->toBeNull()
        ->and(OldHtmlScan::limit(str_repeat('<br>', 50_001)))->toBe(OldHtmlLimit::Pieces);
});

it('counts a heading as open while formatting is, for the parser puts the next heading inside', function (): void {
    expect(OldHtmlScan::limit(str_repeat('<div>', 497).'<p><b></p><h2>a<h3>b'))->toBe(OldHtmlLimit::Open)
        ->and(OldHtmlScan::limit(str_repeat('<div>', 497).'<p></p><h2>a<h3>b'))->toBeNull();
});

it('reads ordinary markup however often it stands, end tags left out included', function (string $unit): void {
    expect(OldHtmlScan::limit('<ul>'.str_repeat($unit, 2000).'</ul>'))->toBeNull();
})->with([
    'paragraphs without their end' => ['<p>Máy bơm <b>nước</b>'],
    'list items without their end' => ['<li>Máy bơm<br>'],
    'a list in a block' => ['<div><ul><li>a<li>b</ul></div>'],
    'a table without most of its end tags' => ['<table><tr><td>a<td>b<tr><td>c</table>'],
    'a definition list' => ['<dl><dt>a<dd>b<dt>c</dl>'],
    'a link around a picture' => ['<a href="/a"><img src=a.jpg alt="1 > 0"/></a>'],
    'a drawing' => ['<svg viewBox="0 0 1 1"><title>a</title><desc>b</desc><g><path d="M0 0"/></g></svg>'],
    'HTML inside a drawing' => ['<svg><foreignObject><p>a</p></foreignObject></svg>'],
    'a script that writes tags' => ['<script>if (a<b) { x("<div>"); }</script>'],
    'formatting ended in the other order' => ['<p><b><i>Máy bơm</b></i> nước</p>'],
    'a link ended before what is in it' => ['<p><a href="/a"><strong>Máy</a></strong></p>'],
    'a style ended before what is in it' => ['<p><span style="color:red"><b>Máy</span></b></p>'],
    'formatting crossed in a cell' => ['<table><tr><td><font size=2><b>Máy</font></b></td><td>1</td></tr></table>'],
    'formatting left open in a cell' => ['<table><tr><td><b>Máy</td><td><span><font color=red>1</td></tr></table>'],
    'headings' => ['<h2><strong>a</strong></h2><h3>b</h3>'],
]);

it('reads one long table with formatting left open in every row', function (string $row): void {
    expect(OldHtmlScan::limit('<table>'.str_repeat($row, 2000).'</table>'))->toBeNull();
})->with(['<tr><td><b>Máy</td><td><font color=red>1</td></tr>', '<tr><td><b>Máy<td><i>1', '<tbody><tr><th><a href="/a"><u>Máy</a></tr></tbody>']);

it('reads one drawing of many shapes after its description', function (): void {
    expect(OldHtmlScan::limit('<svg><desc>Created with a tool.</desc><g>'.str_repeat('<path d="M0 0"/>', 2000).'</g></svg>'))->toBeNull();
});

it('keeps a few accents on one letter and cuts a pile of them', function (): void {
    expect(OldHtml::composed("e\u{0302}\u{0323}"))->toBe("\u{1EC7}")
        ->and(OldHtml::withoutPiledMarks('a'.str_repeat("\u{0301}", 8)))->toBe('a'.str_repeat("\u{0301}", 8))
        ->and(OldHtml::withoutPiledMarks('a'.str_repeat("\u{0301}", 9).'b'))->toBe('a'.str_repeat("\u{0301}", 8).'b');
});

it('leaves ordinary text and the newest signs as they are', function (string $text): void {
    expect(OldHtml::withoutPiledMarks($text))->toBe($text);
})->with([
    'Vietnamese, letters and accents apart' => [Normalizer::normalize('Nguyễn Thị Diễm thưởng thức phở, giặt ủi', Normalizer::FORM_D)],
    'Japanese' => ['ガス溶接のご相談は弊社へ。ｶﾞｽ、㎜'],
    'Japanese, letters and marks apart' => [Normalizer::normalize('ガギグゲゴバビブベボパピプペポ', Normalizer::FORM_D)],
    'Chinese, a rare sign included' => ["我们销售水泵和压缩机\u{2EBF0}\u{31350}"],
    'eight emoji newer than most' => [str_repeat("\u{1FAE9}", 8)],
    'emoji joined and coloured' => ['👩🏽‍🔧👨‍👩‍👧‍👦🇻🇳❤️'],
]);

it('reads piles of accents without stalling, typed or written as numbers, in text and in links', function (string $html): void {
    $from = hrtime(true);
    $result = TextComparer::compare($html, $html);
    WpHtml::of($html, ['cu.example']);

    expect($result->same)->toBeTrue()->and((hrtime(true) - $from) / 1e9)->toBeLessThan(3.0);
})->with([
    'typed' => ['<p>a'.str_repeat("\u{0301}\u{0323}", 60_000).'</p>'],
    'accents newer than the patterns know' => ['<p>a'.str_repeat("\u{1E5EE}\u{1E5EF}", 60_000).'</p>'],
    'newer ones in a link' => ['<a href="/a'.str_repeat("\u{1E5EE}\u{1E5EF}", 60_000).'">x</a>'],
    'as numbers' => ['<p>a'.str_repeat('&#769;&#803;', 24_000).'</p>'],
    'in a link' => ['<a href="/a'.str_repeat('%CC%81%CC%A3', 60_000).'">x</a>'],
    'in the host of a link' => ['<a href="//a'.str_repeat("\u{0301}\u{0323}", 60_000).'">x</a>'],
]);

it('is the only way to the HTML parser in the module', function (): void {
    $callers = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/app/Modules/Import', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        assert($file instanceof SplFileInfo);
        $code = (string) file_get_contents($file->getPathname());
        if (preg_match('/createFrom(?:String|File)|(?:HTML|XML|DOM)Document|loadHTML|innerHTML\s*=(?!=)/', $code) === 1) {
            $callers[] = $file->getFilename();
        }
    }

    expect($callers)->toBe(['OldHtml.php']);
});
