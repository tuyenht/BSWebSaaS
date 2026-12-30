<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

// A dropdown's button is the element that says whether its panel is open: a plain box around it cannot
// carry that state (a screen reader leaves it out, and the accessibility scan fails on it).

it('leaves the open state to the button, not to the box around it', function (): void {
    $html = Blade::render(<<<'BLADE'
        <x-bs-admin::dropdown>
            <x-slot:trigger><button type="button" x-bind:aria-expanded="open ? 'true' : 'false'">Mở</button></x-slot:trigger>
            <a href="#">Sửa</a>
        </x-bs-admin::dropdown>
        BLADE);

    expect($html)->not->toMatch('/<div[^>]*aria-(expanded|haspopup)/')
        ->and(html_entity_decode($html))->toContain("open = false; \$el.querySelector('button')?.focus()");
});

it('has every dropdown bind the state on its own button', function (): void {
    $missing = [];
    $seen = 0;

    foreach (File::allFiles(app_path('Modules')) as $file) {
        if (! str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }

        // from each dropdown's opening tag to the next one, so a dropdown whose slot is written another way counts too
        $dropdowns = array_slice((array) preg_split('/<x-bs-admin::dropdown(?=[\s>])/', $file->getContents()), 1);

        foreach ($dropdowns as $dropdown) {
            $seen++;
            if (preg_match('/<(?:x-bs-admin::)?button\b(?:"[^"]*"|[^">])*?\sx-bind:aria-expanded="open \? \'true\' : \'false\'"/', (string) $dropdown) !== 1) {
                $missing[] = $file->getRelativePathname();
            }
        }
    }

    expect($seen)->toBeGreaterThanOrEqual(6)
        ->and($missing)->toBe([]);
});
