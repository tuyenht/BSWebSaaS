<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Entries\EntrySeoSource;

it('sends a title and a summary without their tags, a sign smaller than and what follows it kept', function (): void {
    $source = app(EntrySeoSource::class)->read('post', 'Dung sai <5 mm', '<p>Dung sai <5 mm cho <b>mọi</b> chi tiết</p>', []);
    $unseen = app(EntrySeoSource::class)->read('post', "<i>Khuôn</i> <\x02b>dập<\x02/b>", '', []);

    expect($source->title)->toBe('Dung sai <5 mm')
        ->and($unseen->title)->toBe('Khuôn dập')
        ->and($source->excerpt)->toBe('Dung sai <5 mm cho mọi chi tiết');
});
