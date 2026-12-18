<?php

use App\Modules\Media\Actions\UploadMedia;

// The media Worker serves a key only when its extension is in deploy/media-worker/src/keys.js, with
// the type listed there. A type the library starts to accept but the Worker does not list would be
// stored fine and then answer 404 on the public host, so the two lists are checked together here.
// keys.js is read as text: every entry of the TYPES map (and any `.set(` call) must parse as a pair
// of string literals, whatever the quotes, or the test fails instead of silently skipping it. A write
// the reader cannot parse also fails: `.set (`, bracket access such as TYPES['set'](…), and a
// `...spread` inside the Map. Each helper takes the keys.js text as an optional argument so a
// mutated copy can be fed to it.

/** @return array{source: string, map: string} keys.js, and the text inside its `new Map([ … ])` for TYPES */
function mediaWorkerKeysJs(?string $text = null): array
{
    $source = $text ?? (string) file_get_contents(base_path('deploy/media-worker/src/keys.js'));
    expect(preg_match('/const\s+TYPES\s*=\s*new\s+Map\(\[(.*?)\]\);/s', $source, $map))
        ->toBe(1, 'keys.js no longer builds TYPES as `const TYPES = new Map([ … ]);`');

    expect(str_contains($map[1], '...'))->toBeFalse('keys.js spreads another list into TYPES; list each type as a plain pair');

    return ['source' => $source, 'map' => $map[1]];
}

/** @return array<string, string> extension => Content-Type, as the Worker lists them */
function mediaWorkerTypes(?string $text = null): array
{
    ['source' => $source, 'map' => $map] = mediaWorkerKeysJs($text);
    // Two string literals in any of the three JS quotes (no escapes, no ${…}); groups 2 and 4 hold them.
    $pair = '\s*([\'"`])([^\'"`\\\\$]+)\1\s*,\s*([\'"`])([^\'"`\\\\$]+)\3\s*';
    preg_match_all('/\['.$pair.'\]/', $map, $entries, PREG_SET_ORDER);
    preg_match_all('/\.\s*set\s*\('.$pair.'\)/', $source, $sets, PREG_SET_ORDER);

    // Every way to write into the map outside its literal: `.set` (any spacing) and any bracket access.
    $outside = str_replace($map, '', $source);
    $written = substr_count($map, '[')
        + preg_match_all('/(?:\.\s*|\[\s*[\'"`]\s*)set\b/', $outside)
        + preg_match_all('/\bTYPES\s*\[/', $outside);
    $read = count($entries) + count($sets);
    expect($read)->toBe($written, "keys.js writes {$written} type entries but only {$read} read as two plain strings");

    $types = [];
    foreach ([...$entries, ...$sets] as $match) {
        $types[$match[2]] = $match[4];
    }

    return $types;
}

it('serves every file type the media library accepts, under the same type', function (): void {
    $types = mediaWorkerTypes();

    expect($types)->not->toBeEmpty();
    foreach (UploadMedia::MIME_EXT as $mime => $ext) {
        expect($types)->toHaveKey($ext);
        expect($types[$ext])->toBe($mime);
    }
});

// One exception, decided for channel icons: svg is listed, and only as image/svg+xml. The Worker sends
// every answer with nosniff and a sandbox CSP that allows no script (deploy/media-worker/test/worker.test.js
// checks the svg answers: 200, 206, 304, HEAD, with a width, the internal path and the legacy 301), and the app accepts an svg only after its own refuse-only check.
it('never lists a type a browser could run as a page or a script', function (): void {
    foreach (mediaWorkerTypes() as $ext => $type) {
        if ($ext === 'svg') {
            expect($type)->toBe('image/svg+xml');

            continue;
        }
        expect($type)->not->toContain('html')
            ->and($type)->not->toContain('xml')
            ->and($type)->not->toContain('xsl')
            ->and($type)->not->toContain('javascript')
            ->and($ext)->not->toBeIn(['html', 'htm', 'svg', 'xml', 'xsl', 'xslt', 'js', 'mjs']);
    }
});

it('never mentions html, xml or script in the type list, nor svg beyond its one entry, however it is quoted', function (): void {
    ['source' => $source, 'map' => $map] = mediaWorkerKeysJs();
    preg_match_all('/(?:\.\s*set|\[\s*[\'"`]\s*set\s*[\'"`]\s*\])\s*\([^)]*\)/', $source, $sets);

    // The one allowed pair is taken out first, at most once and only in its exact form; any other
    // mention of svg (another extension, a second type, a `.set(` call) still fails.
    $listed = preg_replace('/\[\s*([\'"`])svg\1\s*,\s*([\'"`])image\/svg\+xml\2\s*\]/', '', $map, 1);

    expect($listed."\n".implode("\n", $sets[0]))
        ->not->toMatch('/svg|html?\b|xml|xsl|xhtml|javascript|ecmascript|\bm?js\b/i');
});
