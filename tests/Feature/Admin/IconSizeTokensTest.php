<?php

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
