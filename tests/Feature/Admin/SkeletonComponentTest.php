<?php

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Blade;

/*
 * <x-bs-admin::skeleton> is the admin's one loading block. The caller gives the size; the corner and
 * the ground are replaced, never stacked on the default.
 */

function skeletonBlock(string $blade): Element
{
    $dom = HTMLDocument::createFromString('<!DOCTYPE html><body>'.Blade::render($blade), LIBXML_NOERROR);
    $spans = $dom->querySelectorAll('span');
    expect($spans->length)->toBe(1);

    return $spans->item(0);
}

/** @return list<string> */
function skeletonClasses(string $blade): array
{
    $classes = preg_split('/\s+/', trim((string) skeletonBlock($blade)->getAttribute('class'))) ?: [];
    sort($classes);

    return $classes;
}

it('draws a pulsing block that holds still under reduced motion, hidden from a screen reader', function (): void {
    $block = skeletonBlock('<x-bs-admin::skeleton />');

    expect($block->getAttribute('aria-hidden'))->toBe('true')
        ->and($block->textContent)->toBe('')
        ->and(skeletonClasses('<x-bs-admin::skeleton />'))
        ->toBe(['animate-pulse', 'bg-surface-hover', 'block', 'motion-reduce:animate-none', 'rounded']);
});

it('takes the size from the caller', function (): void {
    expect(skeletonClasses('<x-bs-admin::skeleton class="h-8 w-[84px]" />'))
        ->toBe(['animate-pulse', 'bg-surface-hover', 'block', 'h-8', 'motion-reduce:animate-none', 'rounded', 'w-[84px]']);
});

it('replaces the corner and the ground instead of adding a second class', function (): void {
    expect(skeletonClasses('<x-bs-admin::skeleton radius="rounded-full" />'))
        ->toBe(['animate-pulse', 'bg-surface-hover', 'block', 'motion-reduce:animate-none', 'rounded-full'])
        ->and(skeletonClasses('<x-bs-admin::skeleton ground="bg-surface-muted" />'))
        ->toBe(['animate-pulse', 'bg-surface-muted', 'block', 'motion-reduce:animate-none', 'rounded']);
});

it('passes other attributes through and stays hidden from a screen reader', function (): void {
    $block = skeletonBlock('<x-bs-admin::skeleton aria-hidden="false" data-row="2" style="width: 40%" />');

    // The parser keeps only the first of two equal attributes, so the printed markup is counted too.
    expect(substr_count(Blade::render('<x-bs-admin::skeleton aria-hidden="false" />'), 'aria-hidden='))->toBe(1)
        ->and($block->getAttribute('aria-hidden'))->toBe('true')
        ->and($block->getAttribute('data-row'))->toBe('2')
        ->and($block->getAttribute('style'))->toContain('width: 40%');
});
