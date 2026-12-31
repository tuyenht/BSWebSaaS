<?php

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

/*
 * Blade does not compile directives inside a component tag's attributes: in
 * <x-bs-admin::button x-on:click="go(@js($key))"> the text "@js($key)" reaches the browser as is,
 * the click handler is a JavaScript syntax error and the button silently does nothing. Inside a
 * component tag write {{ \Illuminate\Support\Js::from($key) }} instead (what @js compiles to).
 * Compiling every view and finding "@js(" left over catches it at test time, not on a screen.
 */

function uncompiledBladeViews(Closure $broken): array
{
    $violations = [];
    foreach (['app', 'resources', 'themes'] as $dir) {
        if (! File::isDirectory(base_path($dir))) {
            continue;
        }
        foreach (File::allFiles(base_path($dir)) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php') && $broken(Blade::compileString(File::get($file->getPathname())))) {
                $violations[] = $dir.'/'.$file->getRelativePathname();
            }
        }
    }

    return $violations;
}

it('leaves no @js directive uncompiled in any Blade view', function (): void {
    expect(uncompiledBladeViews(fn (string $compiled): bool => str_contains($compiled, '@js(')))->toBe([]);
});

/*
 * A component tag (<x-…>) written as a string inside {{ }} in an HTML attribute is compiled as a tag of its own: the
 * echo is cut in two, its PHP reaches the browser as text and the button or box around it breaks. Draw the icon in a
 * @php block and echo the variable. A compiled view holds no echo, so one left anywhere
 * in it (in the HTML, or in a string of the outer tag's attributes) is this fault.
 */
it('leaves no PHP written inside {{ }} in the text of any compiled Blade view', function (): void {
    expect(uncompiledBladeViews(fn (string $compiled): bool => preg_match('~\{\{\s*(?:\$|\x5C|[A-Z]\w*::)~', $compiled) === 1))->toBe([]);
});
