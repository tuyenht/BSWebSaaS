<?php

use App\Modules\Admin\Support\Promotions\PercentInput;

/* A percent typed by staff becomes basis points digit by digit: never a float, never rounded. */

it('reads a percent exactly', function (string $typed, ?int $bp): void {
    expect(PercentInput::parse($typed))->toBe($bp);
})->with([
    ['60', 6000], [' 60 % ', 6000], ['12,5', 1250], ['12.5', 1250], ['0,01', 1], ['0.29', 29], ['1,1', 110], ['100', 10_000], ['100,01', 10_001], ['0', 0],
    ['', null], ['12,555', null], ['1.000', null], ['-5', null], ['5e1', null], ['năm', null], ["5\n6", null], ['5,', null],
]);

it('shows basis points as they are read back', function (): void {
    expect(PercentInput::show(6000))->toBe('60')
        ->and(PercentInput::show(1250))->toBe('12,5')
        ->and(PercentInput::show(1250, 'en'))->toBe('12.5')
        ->and(PercentInput::show(1))->toBe('0,01');
    foreach (range(1, 10_000) as $bp) {
        if (PercentInput::parse(PercentInput::show($bp)) !== $bp) {
            expect($bp)->toBe('read back');
        }
    }
});
