<?php

use App\Modules\Shared\Support\ScriptSigns;
use Symfony\Component\Finder\Finder;

/* Scripts written without spaces are named in many patterns; none of them may take in the loose marks of Vietnamese letters. */

it('keeps the loose marks of Vietnamese letters and the dot between words out of every script named in a pattern', function (string $script): void {
    foreach (['·', "\u{0300}", "\u{0301}", "\u{0302}", "\u{0303}", "\u{0306}", "\u{0309}", "\u{031B}", "\u{0323}"] as $mark) {
        expect(preg_match('/['.$script.']/u', $mark))->toBe(0, sprintf('U+%04X', mb_ord($mark)));
    }
})->with([
    ScriptSigns::HAN, ScriptSigns::KATAKANA, '\p{sc:Thai}', '\p{Hiragana}', '\p{Hangul}', '\p{Yi}', '\p{Lao}', '\p{Khmer}', '\p{Myanmar}',
    '\p{Tibetan}', '\p{Javanese}', '\p{Balinese}', '\p{Tai_Viet}', '\p{Tai_Tham}',
]);

it('takes the signs Japanese is written with for Katakana', function (): void {
    foreach (mb_str_split('アンヴヶヾー・、。「」『』ｱｰﾞ゛') as $sign) {
        expect(preg_match('/['.ScriptSigns::KATAKANA.']/u', $sign))->toBe(1, $sign);
    }
    expect(preg_match('/['.ScriptSigns::KATAKANA.']/u', 'あ漢aộ1 .-'))->toBe(0);
});

it('takes the signs Chinese is written with for Han', function (): void {
    foreach (mb_str_split('漢字々〇〆、。「」《》・〡㈠㊀') as $sign) {
        expect(preg_match('/['.ScriptSigns::HAN.']/u', $sign))->toBe(1, $sign);
    }
    expect(preg_match('/['.ScriptSigns::HAN.']/u', 'あアー한aộ1 .-·'))->toBe(0);
});

it('names Han, Katakana and Thai nowhere by the plain name', function (): void {
    $plain = [];
    foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app')->name('*.php')->contains('/\\\\p\{\^?(?:\w+:)?(?<!sc:)(?:Han|Hani|Katakana|Kana|Thai)\}/i') as $file) {
        foreach (explode("\n", $file->getContents()) as $line => $text) {
            if (preg_match('/^\s*\*/', $text) !== 1 && preg_match('/\\\\p\{\^?(?:\w+:)?(?<!sc:)(?:Han|Hani|Katakana|Kana|Thai)\}/i', $text) === 1) {
                $plain[] = $file->getRelativePathname().':'.($line + 1);
            }
        }
    }
    expect($plain)->toBe([]);
});
