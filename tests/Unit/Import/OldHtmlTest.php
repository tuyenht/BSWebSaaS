<?php

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\Support\OldHtmlScan;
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
    'elements inside each other' => [fn (): string => str_repeat('<div>', 40_000), OldHtmlLimit::Open],
    'attributes of one tag' => [fn (): string => '<p'.oldHtmlPieces(40_000, fn (int $i): string => " a$i").'>x</p>', OldHtmlLimit::Attributes],
    'attributes spread over many body tags' => [fn (): string => oldHtmlPieces(40_000, fn (int $i): string => "<body a$i>"), OldHtmlLimit::Attributes],
    'more tags than are read' => [fn (): string => str_repeat('<br>', 100_000), OldHtmlLimit::Pieces],
    'comments' => [fn (): string => str_repeat('<!-->', 100_000), OldHtmlLimit::Pieces],
    'signs out of place in a tag' => [fn (): string => '<a '.str_repeat('"', 500_000).'>', OldHtmlLimit::Pieces],
    'slashes in a tag' => [fn (): string => '<a '.str_repeat('/', 500_000).'>', OldHtmlLimit::Pieces],
]);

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
    'a tag that is text in one reading only' => ['<svg><title><b></title></svg>'],
]);

it('reads up to each limit', function (): void {
    expect(OldHtml::body(str_repeat('a', OldHtmlScan::MAX_BYTES)))->not->toBeInstanceOf(OldHtmlLimit::class)
        ->and(OldHtmlScan::limit(str_repeat('<div>', 500)))->toBeNull()
        ->and(OldHtmlScan::limit(str_repeat('<div>', 501)))->toBe(OldHtmlLimit::Open)
        ->and(OldHtmlScan::limit('<p'.str_repeat(' a', 200).'>'))->toBeNull()
        ->and(OldHtmlScan::limit('<p'.str_repeat(' a', 201).'>'))->toBe(OldHtmlLimit::Attributes)
        ->and(OldHtmlScan::limit(str_repeat('<br>', 50_000)))->toBeNull()
        ->and(OldHtmlScan::limit(str_repeat('<br>', 50_001)))->toBe(OldHtmlLimit::Pieces);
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
    'headings' => ['<h2><strong>a</strong></h2><h3>b</h3>'],
]);

it('reads one drawing of many shapes after its description', function (): void {
    expect(OldHtmlScan::limit('<svg><desc>Created with a tool.</desc><g>'.str_repeat('<path d="M0 0"/>', 2000).'</g></svg>'))->toBeNull();
});

it('keeps a few accents on one letter and cuts a pile of them', function (): void {
    expect(OldHtml::composed("e\u{0302}\u{0323}"))->toBe("\u{1EC7}")
        ->and(OldHtml::withoutPiledMarks('a'.str_repeat("\u{0301}", 8)))->toBe('a'.str_repeat("\u{0301}", 8))
        ->and(OldHtml::withoutPiledMarks('a'.str_repeat("\u{0301}", 9).'b'))->toBe('a'.str_repeat("\u{0301}", 8).'b');
});

it('reads piles of accents without stalling, typed or written as numbers, in text and in links', function (string $html): void {
    $from = hrtime(true);
    $result = TextComparer::compare($html, $html);
    WpHtml::of($html, ['cu.example']);

    expect($result->same)->toBeTrue()->and((hrtime(true) - $from) / 1e9)->toBeLessThan(3.0);
})->with([
    'typed' => ['<p>a'.str_repeat("\u{0301}\u{0323}", 60_000).'</p>'],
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
