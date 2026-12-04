<?php

use Illuminate\Support\Facades\File;

/*
 * The media observer refuses to delete a file the website's profile names as a brand image (logo,
 * favicon, share image…), unless the row carries the mark Media::clearAsNotBrandImage() sets: the
 * mark says a caller already looked, for the whole batch at once, and found the row is not one, so
 * the observer skips its own lookup. TrashMedia and PurgeMedia make that batch check before marking;
 * a mark set anywhere else would let a brand image be deleted with no check at all, so it fails here.
 */

/** The files that may mark a row as cleared, with how many calls each makes. */
const BRAND_IMAGE_CLEARANCE_CALLERS = [
    'app/Modules/Media/Actions/TrashMedia.php' => 1,
    'app/Modules/Media/Actions/PurgeMedia.php' => 1,
];

/** How many method calls of clearAsNotBrandImage $code makes (the definition itself is not one). */
function brandImageClearanceCalls(string $code): int
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($code),
        fn (PhpToken $t): bool => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
    ));
    $calls = 0;
    foreach ($tokens as $i => $token) {
        $prev = $tokens[$i - 1] ?? null;
        if ($prev !== null && $token->is(T_STRING) && strtolower($token->text) === 'clearasnotbrandimage'
            && $prev->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
            $calls++;
        }
    }

    return $calls;
}

test('only TrashMedia and PurgeMedia mark a media row as not a brand image', function (): void {
    $found = [];
    foreach (File::allFiles(app_path()) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $calls = brandImageClearanceCalls($file->getContents());
        if ($calls > 0) {
            $found['app/'.str_replace('\\', '/', $file->getRelativePathname())] = $calls;
        }
    }
    ksort($found);
    $expected = BRAND_IMAGE_CLEARANCE_CALLERS;
    ksort($expected);

    expect($found)->toBe($expected);
});

test('the scan counts calls, not the definition or text that only names it', function (string $code, int $expected): void {
    expect(brandImageClearanceCalls("<?php\n".$code))->toBe($expected);
})->with([
    'a call' => ['$media->clearAsNotBrandImage();', 1],
    'a nullsafe call over lines' => ["\$row\n    ?->clearAsNotBrandImage();", 1],
    'calls in a loop body and a closure' => ['foreach ($rows as $m) { $m->clearAsNotBrandImage(); } $f = fn ($m) => $m->clearAsNotBrandImage();', 2],
    'the definition' => ['class M { public function clearAsNotBrandImage(): void {} }', 0],
    'a comment or a string' => ["// \$media->clearAsNotBrandImage();\n\$s = 'clearAsNotBrandImage';", 0],
]);
