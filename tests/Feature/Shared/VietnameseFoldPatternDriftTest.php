<?php

use App\Modules\Shared\Support\VietnameseFold;
use Illuminate\Support\Facades\DB;

/*
 * VietnameseFold::pattern() builds its letter brackets from PHP's case tables, while the predicate it
 * stands in for folds titles with PostgreSQL's lower() (VietnameseFold::sql()). The two tables agree
 * today; a PHP, PCRE2 or glibc upgrade can make them drift (Unicode 16 letters are already lowered by
 * mbstring and not by glibc 2.36). This test compares the brackets with the database itself, so such
 * an upgrade fails here instead of silently changing what the admin list search finds.
 */

/**
 * @return array<string, string> character => what sql() folds it to, for every character it changes into one
 *                               character a needle can be (text() keeps it as it is: lower case and NFC; the
 *                               needle is always normalized, so U+1FBB, which lower() turns into the non-NFC
 *                               U+1F71, was never found by any needle, before or after)
 */
function driftFoldedByDatabase(): array
{
    $rows = DB::select(
        'select c, '.VietnameseFold::sql('c').' as f from (select chr(i) as c from generate_series(128, 131071) as i'
        .' where i < 55296 or i > 57343) as t where '.VietnameseFold::sql('c').' <> c',
    );

    $folded = [];
    foreach ($rows as $row) {
        if (mb_strlen($row->f) === 1 && VietnameseFold::text($row->f) === $row->f) {
            $folded[$row->c] = $row->f;
        }
    }

    return $folded;
}

/** @return list<string> the characters inside the single bracket pattern() builds for $letter */
function driftBracket(string $letter): array
{
    $pattern = VietnameseFold::pattern($letter);

    return str_starts_with($pattern, '[') ? mb_str_split(mb_substr($pattern, 1, -1)) : [$pattern];
}

it('brackets every character the database folds to the needle letter', function (): void {
    $missed = [];
    foreach (driftFoldedByDatabase() as $char => $folded) {
        if (! in_array($char, driftBracket($folded), true)) {
            $missed[] = sprintf('U+%04X → %s', mb_ord($char), $folded);
        }
    }

    expect($missed)->toBe([]);
});

it('brackets nothing the database would not fold to the needle letter', function (): void {
    // the needle letters of both sides: what the database folds to, and what PHP lowers to (a letter only
    // PHP lowers, such as U+A7CB under glibc 2.36, would otherwise never be looked at)
    $letters = array_merge(range('a', 'z'), array_values(array_unique(driftFoldedByDatabase())));
    for ($code = 0x80; $code <= 0x1FFFF; $code++) {
        if ($code < 0xD800 || $code > 0xDFFF) {
            $lower = mb_strtolower(mb_chr($code, 'UTF-8'));
            if (mb_strlen($lower) === 1 && VietnameseFold::text($lower) === $lower) {
                $letters[] = $lower;
            }
        }
    }

    $pairs = [];
    foreach (array_unique($letters) as $letter) {
        foreach (driftBracket($letter) as $char) {
            $pairs[] = [$char, VietnameseFold::text($letter)];
        }
    }

    $chars = array_values(array_unique(array_column($pairs, 0)));
    $rows = DB::select('select c, '.VietnameseFold::sql('c').' as f from unnest(?::text[]) as t(c)', [
        '{'.implode(',', array_map(fn (string $c): string => '"'.addcslashes($c, '"\\').'"', $chars)).'}',
    ]);
    $database = [];
    foreach ($rows as $row) {
        $database[$row->c] = $row->f;
    }

    $extra = [];
    foreach ($pairs as [$char, $needle]) {
        if (($database[$char] ?? null) !== $needle) {
            $extra[] = sprintf('U+%04X in [%s] folds to %s', mb_ord($char), $needle, $database[$char] ?? '?');
        }
    }

    expect($extra)->toBe([]);
});
