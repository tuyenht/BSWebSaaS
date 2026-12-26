<?php

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Shared\Ai\AiWords;

/* The one count of AI words: the book and the editor of texts give the same number for the same texts. */

it('counts a list of texts, and the word book counts it alike', function (array $texts, int $words): void {
    expect(AiWords::count($texts))->toBe($words)->and(AiWordQuota::words($texts))->toBe($words);
})->with([
    'Chinese: one word a character, the full stop none' => [['产品价格。'], 4],
    'Japanese: kana and kanji one each, the comma none' => [['こんにちは、世界'], 7],
    'Latin inside Chinese' => [['iPhone的价格'], 4],
    'Thai: four letters a word, a part rounded up' => [['สวัสดีครับ'], 3],
    'fullwidth letters and digits' => [['ＡＢＣ１２'], 5],
    'a lone dash or bullet is not a word' => [['Hello — world • ok'], 3],
    'a text of symbols alone still counts one' => [['★★★', '&mdash;', '   '], 2],
    'words joined by commas' => [[str_repeat('word,', 500)], 157],
    'letters with no space at all' => [[str_repeat('a', 20000)], 1250],
    'words joined by a word joiner' => [[str_repeat("word\u{2060}", 500)], 500],
    'emoji in one run' => [[str_repeat('😀', 30)], 2],
    'Tai Viet, four letters a word' => [[implode('', array_map(mb_chr(...), range(0xAA80, 0xAA87)))], 2],
    'Yi, one word a character' => [[implode('', array_map(mb_chr(...), range(0xA000, 0xA009)))], 10],
    'text inside markup counts by its length' => [['<a title="'.str_repeat('x ', 200).'">ok</a>'], 27],
    'invalid UTF-8 still counts' => [["\xff\xfe abc"], 1],
    'an ordinary sentence is unchanged' => [['Chúng tôi trả lời trong ngày'], 6],
    'a Vietnamese sentence whose marks stand apart from their letters' => [[(string) Normalizer::normalize('Đã nhận câu hỏi, chúng tôi trả lời trong một ngày', Normalizer::FORM_D)], 11],
    'an English sentence counts its words' => [['We answer every request within one business day, including holidays.'], 10],
    'a long German word in a sentence is one' => [['Wir bieten Unternehmensberatung für kleine Firmen'], 6],
    'a German business sentence counts its words' => [['Die Datenschutzerklärung beschreibt die Verarbeitung personenbezogener Daten.'], 7],
    'a link counts by its length' => [['Xem https://example.com/'.str_repeat('a', 46)], 5],
    'formatted text without its markup' => [['Xin chào bạn', '<p>Một <strong>hai</strong>&nbsp;ba</p>', '   '], 6],
    'a sign before a number is text' => [['Dung sai <5 mm cho mọi chi tiết'], 8],
    'the sign alone before tags' => [['Dung sai <5 mm cho <strong>mọi</strong> chi tiết'], 8],
    'smaller or equal, and an arrow' => [['dày <= 10 mm <- xem bảng'], 5],
    'a sign with a letter after it and no tag' => [['a <b nghĩa là a nhỏ hơn b'], 8],
    'a comment is markup' => [['Một <!-- ghi chú < 5 --> hai'], 2],
    'nothing' => [[], 0],
    'a long part among short words' => [[str_repeat('a ', 20).str_repeat('b', 240)], 30],
    'Vietnamese joined by commas' => [[rtrim(str_repeat('thép,', 4000), ',')], 1250],
    'a long address' => [['https://example.com/'.str_repeat('a', 2000)], 127],
    'mostly markup' => [[str_repeat('<strong>a</strong> ', 300)], 357],
    'prose' => [[str_repeat('Trục máy chịu tải trong suốt thời gian máy chạy. ', 20)], 200],
]);
