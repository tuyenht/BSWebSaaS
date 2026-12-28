<?php

use Illuminate\Support\Facades\File;

/*
 * A checkbox or a radio the admin shows is the browser's own control in one size and one colour, both
 * kept by `tick-box` (resources/css/app.css). Without it a screen gets the browser's 13px box and its
 * default blue, or picks a size of its own beside its neighbours'. A control hidden behind a drawn card
 * (`sr-only`) has no box to show. The sign-in pages and the public price page keep their own stylesheets.
 */

/** @return list<string> the ticks of a view that show the browser's box without the shared look, or beside a size or colour of their own */
function adminTicksOffTheSharedLook(string $view): array
{
    // a tag ends at the first `>` that is neither inside a quoted value nor part of `->` / `=>`
    // (a comment may hold a lone apostrophe, a directive a comparison: `@checked($q > 0)`)
    $view = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $view);
    preg_match_all('/<input\b(?:"[^"]*"|\'[^\']*\'|(\((?:[^()"\']++|"[^"]*"|\'[^\']*\'|(?1))*\))|(?<=[-=])>|[^>"\'()])*>/', $view, $inputs);

    return array_values(array_filter($inputs[0], function (string $input): bool {
        if (preg_match('/\stype=(["\'])(?:(?!\1).)*\b(?:checkbox|radio)\b/s', $input) !== 1) {
            return false;
        }
        $class = preg_match('/(?<![:\w-])class=(["\'])(.*?)\1/s', $input, $m) === 1 ? preg_split('/\s+/', trim($m[2])) : [];
        if (in_array('sr-only', $class, true)) {
            return false;
        }

        return ! in_array('tick-box', $class, true)
            || preg_grep('/(?:^|:)!?(?:size|h|w|accent)-/', $class) !== [];
    }));
}

it('draws every checkbox and radio of the admin with the one shared look', function (): void {
    $root = app_path('Modules/Admin/resources/views');
    $own = ['partials/step-two.blade.php', 'price-page.blade.php'];
    $seen = 0;
    $off = [];
    foreach (File::allFiles($root) as $file) {
        $path = str_replace('\\', '/', $file->getRelativePathname());
        if (in_array($path, $own, true)) {
            continue;
        }
        $view = $file->getContents();
        $seen += substr_count($view, 'tick-box');
        foreach (adminTicksOffTheSharedLook($view) as $input) {
            $off[] = $path.': '.substr((string) preg_replace('/\s+/', ' ', $input), 0, 140);
        }
    }

    expect($off)->toBe([])->and($seen)->toBeGreaterThan(40);
});

it('finds a tick without the shared look, also after an arrow or on several lines', function (string $input, int $found): void {
    expect(adminTicksOffTheSharedLook($input))->toHaveCount($found);
})->with([
    'the browser default' => ['<input type="checkbox" wire:model="a">', 1],
    'an own size' => ['<input type="radio" class="tick-box size-5">', 1],
    'an own colour, after an arrow' => ["<input type=\"radio\" value=\"{{ \$t->id }}\"\n @checked(\$a === \$b) class=\"accent-primary\">", 1],
    'a type chosen while drawing' => ["<input type=\"{{ \$many ? 'checkbox' : 'radio' }}\" class=\"size-4.5\">", 1],
    'a comparison before the type' => ['<input x-bind:disabled="n > 0" type="checkbox">', 1],
    'single quotes' => ["<input type='checkbox'>", 1],
    'an own size on one screen width' => ['<input type="radio" class="tick-box sm:size-5">', 1],
    'a comment with an apostrophe inside the tag' => ["<input {{-- the row's own --}} type=\"checkbox\"><input type=\"radio\">", 2],
    'a comparison in a directive before the type' => ['<input @checked($q > 0) type="checkbox">', 1],
    'the shared look' => ['<input type="radio" value="{{ $t->id }}" class="tick-box mt-0.5">', 0],
    'a card in front of it' => ['<input type="radio" class="peer sr-only">', 0],
    'a text field' => ['<input type="text" class="h-control w-full">', 0],
]);
