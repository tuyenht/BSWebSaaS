<?php

use Dom\Element;
use Dom\HTMLDocument;

/*
 * The filter buttons of the one-row toolbar: their order, what «Lọc thêm» is called, the on/off filter, and
 * which choices a section offers. Which buttons fit is measured in the browser (tests/js/admin-list-tools.test.mjs).
 */

function fprDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

/** @return list<string> */
function fprAll(HTMLDocument $dom, string $selector, string $attribute): array
{
    return array_map(fn (Element $el): string => (string) $el->getAttribute($attribute), array_values(iterator_to_array($dom->querySelectorAll($selector))));
}

/** @return array<string, mixed> */
function fprSection(string $key, array $more = []): array
{
    return $more + ['key' => $key, 'label' => ucfirst($key), 'model' => $key, 'multiple' => true, 'options' => [
        ['value' => 'x', 'label' => 'X', 'count' => 2], ['value' => 'y', 'label' => 'Y', 'count' => 0],
    ]];
}

it('puts the buttons on the row by rank and keeps the given order in the sheet', function (): void {
    $dom = fprDom((string) $this->blade('<x-bs-admin::filter-panel :sections="$sections" />', ['sections' => [
        fprSection('lang', ['rank' => 5]), fprSection('cat', ['rank' => 1]), fprSection('when', ['rank' => 3]),
    ]]));

    expect(fprAll($dom, '[data-lf-sec] > button', 'data-fsec'))->toBe(['cat', 'when', 'lang'])
        ->and(fprAll($dom, '[data-fsheet]', 'data-fsheet'))->toBe(['lang', 'cat', 'when']);
});

it('carries both names of the one button, with the count', function (): void {
    $one = fprDom((string) $this->blade('<x-bs-admin::filter-panel :sections="$sections" :active="2" />', ['sections' => [fprSection('cat')]]))->querySelector('button[data-lf]');

    expect($one?->getAttribute('data-more'))->toBe(__('admin.list.filter_more'))
        ->and($one?->getAttribute('data-more-on'))->toBe(__('admin.list.filter_more_active'))->toContain(':n')
        ->and($one?->querySelector('[data-lf-t="more"]')?->textContent)->toBe(__('admin.list.filter_more'))
        ->and($one?->querySelector('[data-lf-n]')?->textContent)->toBe('2');
});

it('offers no choice without results, except a chosen one and the status groups', function (): void {
    $values = fn (array $more): array => fprAll(fprDom((string) $this->blade('<x-bs-admin::filter-panel :sections="$sections" />', ['sections' => [fprSection('cat', $more)]])), '[data-fsheet] input', 'value');

    expect($values([]))->toBe(['x'])
        ->and($values(['value' => ['y']]))->toBe(['x', 'y'])
        ->and($values(['options' => [['value' => 'x', 'label' => 'X', 'count' => 0], ['value' => 'y', 'label' => 'Y', 'count' => 0]]]))->toBe(['x', 'y'])
        ->and($values(['sheet' => true]))->toBe(['x', 'y'])
        ->and($values(['keep_empty' => true]))->toBe(['x', 'y']);
});

it('draws an on/off filter as a pressed button on the row and a checkbox in the sheet', function (): void {
    $dom = fprDom((string) $this->blade('<x-bs-admin::filter-panel :sections="$sections" />', ['sections' => [
        ['key' => 'support', 'label' => 'Hỗ trợ', 'model' => 'support', 'toggle' => ['call' => "\$toggle('support')", 'on' => true, 'label' => 'Chỉ hỗ trợ']],
    ]]));
    $button = $dom->querySelector('[data-lf-sec] > button');
    $box = $dom->querySelector('[data-fsheet="support"] input[type="checkbox"]');

    expect($button?->getAttribute('aria-pressed'))->toBe('true')
        ->and($button?->getAttribute('wire:click'))->toBe("\$toggle('support')")
        ->and($box?->getAttribute('wire:click'))->toBe("\$toggle('support')")
        ->and($box?->hasAttribute('checked'))->toBeTrue();
});
