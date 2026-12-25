<?php

use App\Modules\Shared\Support\ScriptSigns;
use Symfony\Component\Finder\Finder;

/* Patterns name scripts by their own characters and a fixed list of shared signs, so that no version of the library changes what they find. */

/** @return list<int> the code points a part of a character class matches */
function scriptSignsMatched(string $part, int $below = 0x20000): array
{
    $found = [];
    for ($point = 0; $point < $below; $point++) {
        $sign = mb_chr($point, 'UTF-8');
        if (is_string($sign) && preg_match('/['.$part.']/u', $sign) === 1) {
            $found[] = $point;
        }
    }

    return $found;
}

it('holds exactly the shared signs it was given', function (string $constant, string $script, int $signs, string $list): void {
    [$own, $shared] = explode('}', $constant, 2);
    $found = scriptSignsMatched($shared);

    expect($own)->toBe('\p{sc:'.$script)->and($found)->toHaveCount($signs)->and(md5(implode(',', $found)))->toBe($list);
})->with([
    'Han' => [ScriptSigns::HAN, 'Han', 288, '2ffb60659f207d36b48c731ab60a1fd8'],
    'Katakana' => [ScriptSigns::KATAKANA, 'Katakana', 52, 'fabe0a5d8cd3747cc749a40326ed11eb'],
    'Hangul' => [ScriptSigns::HANGUL, 'Hangul', 36, 'f44e4e7dd7d857b9835bfb82849af4e3'],
]);

it('finds what the plain name finds in a library with Unicode 15', function (string $constant, string $script): void {
    expect(scriptSignsMatched($constant, 0x110000))->toBe(scriptSignsMatched('\p{'.$script.'}', 0x110000));
})->with([[ScriptSigns::HAN, 'Han'], [ScriptSigns::KATAKANA, 'Katakana'], [ScriptSigns::HANGUL, 'Hangul']])
    ->skip(preg_match('/^10\.4[34]\b/', PCRE_VERSION) !== 1, 'The library has another version of Unicode.');

it('names every script by its own characters', function (): void {
    // Latin stands beside letters only; the other short names are kinds of signs, not scripts
    $plain = '/\\\\p\s*\{\s*\^?\s*(?!(?:sc|script)\s*[:=]|Latin\s*\}|DI\s*\}|[CLMNPSZ][a-z&]?\s*\})[^}]*\}/i';
    $found = [];
    foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app')->name('*.php')->contains($plain) as $file) {
        foreach (explode("\n", $file->getContents()) as $line => $text) {
            if (preg_match('/^\s*(?:\*|\/\/|\/\*)/', $text) !== 1 && preg_match($plain, $text) === 1) {
                $found[] = $file->getRelativePathname().':'.($line + 1);
            }
        }
    }
    expect($found)->toBe([]);
});
