<?php

use Illuminate\Support\Facades\Blade;
use Symfony\Component\Finder\Finder;

/*
 * Icon sizes that grow with the member's text size come from one set of tokens (`size-ic-sm`,
 * `size-ic`, `size-ic-lg`, `size-ic-xl` in app.css), not from a calc() written out on each icon.
 * The notifications page draws every one of its icons with them.
 */

it('defines the icon sizes once, each growing with the member’s text size', function (): void {
    $css = (string) file_get_contents(resource_path('css/app.css'));

    foreach (['ic-sm' => '0.875rem', 'ic' => '1rem', 'ic-lg' => '1.1875rem', 'ic-xl' => '2rem'] as $name => $base) {
        expect($css)->toContain("--spacing-{$name}: calc({$base} + var(--user-text-boost));");
    }
});

it('draws the notifications page’s icons with the shared sizes, none written out by hand', function (): void {
    $view = (string) file_get_contents(base_path('app/Modules/Admin/resources/views/livewire/notifications.blade.php'));

    expect($view)->not->toContain('size-[calc(')
        ->and(substr_count($view, 'size-ic'))->toBe(10); // «Tùy chọn thông báo» added the tenth
});

it('draws an icon at the size its caller names, and at 20px only when none is named', function (string $class, string $expected): void {
    $svg = Blade::render('<x-bs-admin::icon name="ri-error-warning" :class="$c" />', ['c' => $class]);

    preg_match('/<svg class="([^"]*)"/', $svg, $m);
    $classes = preg_split('/\s+/', trim($m[1] ?? '')) ?: [];
    // two single-class size rules on one icon: the later one in the built CSS wins, whatever the caller asked
    expect(array_values(array_filter($classes, fn (string $c): bool => str_starts_with($c, 'size-'))))->toBe([$expected]);
})->with([
    'no class at all' => ['', 'size-5'],
    'no size named' => ['shrink-0', 'size-5'],
    'an important size, which wins over the default anyway' => ['!size-4', 'size-5'],
    'a smaller size' => ['mt-0.5 size-4 shrink-0', 'size-4'],
    'the text-size token' => ['size-ic-sm', 'size-ic-sm'],
    'a size in em' => ['size-[1.15em] shrink-0', 'size-[1.15em]'],
]);

it('draws an icon for every name the admin writes out, not the sheet of paper an unknown name falls back to', function (): void {
    preg_match_all("/^\s*'([a-z0-9-]+)'\s*=>/m", (string) file_get_contents(app_path('Modules/Admin/resources/views/components/icon.blade.php')), $known);
    expect($known[1])->toContain('ri-mail-send', 'ri-fire', 'doc');
    $unknown = [];
    foreach (Finder::create()->files()->in(app_path('Modules'))->name('*.php') as $file) {
        // a name given to the icon itself, wherever the view is
        preg_match_all('/<x-bs-admin::icon\s[^>]*?(?<![:\w])name="([^"{]+)"/', $file->getContents(), $drawn);
        // and in the admin any name written out: handed to a menu row, a button or a list. One that ends in a dash is finished by the code
        preg_match_all('/[\'"](ri-[a-z0-9-]*[a-z0-9])[\'"]/', str_starts_with($file->getRelativePathname(), 'Admin/') ? $file->getContents() : '', $written);
        foreach (array_diff(array_unique([...$drawn[1], ...$written[1]]), $known[1]) as $name) {
            $unknown[] = $file->getRelativePathname().': '.$name;
        }
    }
    expect($unknown)->toBe([]);
});
