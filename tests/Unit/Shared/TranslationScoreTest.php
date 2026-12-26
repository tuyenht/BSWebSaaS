<?php

use App\Modules\Shared\Ai\TranslationScore;

/*
 * TranslationScore — the quality score `ai:eval translate` prints (chrF over the text without markup,
 * 0–100): a translation equal to the reference scores 100, a close one in between, and one that broke
 * the source's markup or lost a number scores 0 however fluent it reads.
 */

it('scores a translation equal to its reference 100 and nothing 0', function (): void {
    expect(TranslationScore::of('Liên hệ', 'Contact', 'Contact'))->toBe(100.0)
        ->and(TranslationScore::of('Liên hệ', '  contact ', 'Contact'))->toBe(100.0)
        ->and(TranslationScore::of('Liên hệ', null, 'Contact'))->toBe(0.0)
        ->and(TranslationScore::of('Liên hệ', '', 'Contact'))->toBe(0.0);
});

it('scores a close translation between a wrong one and the reference, in scripts without spaces too', function (): void {
    $close = TranslationScore::of('Gia công Phay-Tiện CNC', 'CNC milling and turning', 'CNC Milling & Turning');
    $wrong = TranslationScore::of('Gia công Phay-Tiện CNC', 'Welding services', 'CNC Milling & Turning');
    $ja = TranslationScore::of('Gia công Phay-Tiện CNC', 'CNCフライス加工', 'CNCフライス・旋盤加工');

    expect($close)->toBeGreaterThan($wrong)->toBeLessThan(100.0)
        ->and($ja)->toBeGreaterThan(0.0)->toBeLessThan(100.0);
});

it('scores 0 a translation that changed the markup or lost a number of its source', function (): void {
    $source = '<p>Độ chính xác <strong>±0,005 mm</strong></p>';

    expect(TranslationScore::of($source, '<p>Accuracy <strong>±0.005 mm</strong></p>', '<p>Accuracy <strong>±0.005 mm</strong></p>'))->toBe(100.0)
        ->and(TranslationScore::of($source, '<p>Accuracy ±0.005 mm</p>', '<p>Accuracy <strong>±0.005 mm</strong></p>'))->toBe(0.0)
        ->and(TranslationScore::of($source, '<p>Accuracy <strong>±0.05 mm</strong></p>', '<p>Accuracy <strong>±0.005 mm</strong></p>'))->toBe(0.0);
});

it('reads the numbers that follow a sign smaller than', function (): void {
    $source = 'Dung sai <5 mm, dày 20 mm';

    expect(TranslationScore::of($source, 'Tolerance <5 mm, 20 mm thick', 'Tolerance <5 mm, 20 mm thick'))->toBe(100.0)
        ->and(TranslationScore::of($source, 'Tolerance <5 mm, 30 mm thick', 'Tolerance <5 mm, 20 mm thick'))->toBe(0.0);
});
