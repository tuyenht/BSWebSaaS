<?php

/*
 * The public pages load neither app.css nor the admin's styles, so a variable only those define is
 * undefined there: the browser drops the whole declaration (a button without its border).
 * A variable that one storefront file defines counts as defined for all of them.
 */

it('uses no variable in the storefront styles that only the admin defines', function (): void {
    $css = fn (string $file): string => (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($file));
    $defined = function (array $files) use ($css): array {
        preg_match_all('/(?<![\w-])(--[\w-]+)\s*:/', implode("\n", array_map($css, $files)), $m);

        return array_unique($m[1]);
    };
    $storefront = [...(array) glob(resource_path('css/sf-*.css')), resource_path('css/storefront.css'), resource_path('css/fonts.css')];
    $admin = [...(array) glob(resource_path('css/admin-*.css')), resource_path('css/app.css')];
    // what the theme prints on the page (`color-text` → `--color-text`)
    $theme = (string) file_get_contents(app_path('Modules/Theme/Theming/ThemeResolver.php'));
    $adminOnly = array_filter(
        array_diff($defined($admin), $defined($storefront)),
        fn (string $name): bool => ! str_contains($theme, "'".substr($name, 2)."'"),
    );
    expect($adminOnly)->toContain('--color-border-input')->toContain('--color-danger');

    $undefined = [];
    foreach ($storefront as $file) {
        // a use with a fallback of its own is drawn either way
        preg_match_all('/var\(\s*(--[\w-]+)\s*\)/', $css($file), $m);
        foreach (array_intersect(array_unique($m[1]), $adminOnly) as $name) {
            $undefined[] = basename($file).': '.$name;
        }
    }

    expect($undefined)->toBe([]);
});
