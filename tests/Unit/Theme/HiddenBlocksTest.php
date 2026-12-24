<?php

use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Support\EntryFormPlacements;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Shared\Support\BuilderPreview;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Rendering\BlockRenderer;
use Illuminate\Http\Request;

/*
 * A block hidden from visitors carries `disabled: true` and nothing else ever: what a visitor gets is
 * the list without it, the first heading and the first picture chosen from what is left.
 */

function hbCta(string $heading, array $more = []): array
{
    return ['type' => 'cta', 'props' => ['heading' => $heading]] + $more;
}

it('takes only `true` as hidden, and calls any other value of the key malformed', function (mixed $value, bool $is, bool $malformed): void {
    $block = hbCta('A', ['disabled' => $value]);
    expect(HiddenBlocks::is($block))->toBe($is)
        ->and(HiddenBlocks::malformed($block))->toBe($malformed)
        ->and(HiddenBlocks::keyOf($block))->toBe($is ? ['disabled' => true] : []);
})->with([
    'true' => [true, true, false],
    'false' => [false, false, true],
    'null' => [null, false, true],
    'one' => [1, false, true],
    'the word' => ['true', false, true],
    'a list' => [[true], false, true],
]);

it('reads a block without the key, or something that is no block, as shown', function (): void {
    expect(HiddenBlocks::is(hbCta('A')))->toBeFalse()
        ->and(HiddenBlocks::malformed(hbCta('A')))->toBeFalse()
        ->and(HiddenBlocks::is('disabled'))->toBeFalse()
        ->and(HiddenBlocks::any('disabled'))->toBeFalse()
        ->and(HiddenBlocks::any([hbCta('A')]))->toBeFalse()
        ->and(HiddenBlocks::any([hbCta('A'), hbCta('B', ['disabled' => true])]))->toBeTrue();
});

it('leaves the hidden blocks out and the rest a list; a body with nothing hidden is the same body', function (): void {
    $body = ['blocks' => [hbCta('A', ['disabled' => true]), hbCta('B'), hbCta('C', ['disabled' => true]), hbCta('D')], 'note' => 'x'];
    expect(HiddenBlocks::visible($body['blocks']))->toBe([hbCta('B'), hbCta('D')])
        ->and(HiddenBlocks::body($body))->toBe(['blocks' => [hbCta('B'), hbCta('D')], 'note' => 'x'])
        ->and(HiddenBlocks::body(['blocks' => [hbCta('B')]]))->toBe(['blocks' => [hbCta('B')]])
        ->and(HiddenBlocks::body([]))->toBe([])
        ->and(HiddenBlocks::unmarked($body['blocks']))->toBe([hbCta('A'), hbCta('B'), hbCta('C'), hbCta('D')]);
});

it('draws no hidden block on a page that is not the builder’s frame, even one holding the frame’s place', function (): void {
    app()->instance('request', Request::create('/gioi-thieu'));
    $shown = hbCta('C', [BuilderPreview::INDEX => 1]);

    expect(HiddenBlocks::drawn(['blocks' => [hbCta('A', ['disabled' => true, BuilderPreview::INDEX => 0]), $shown]]))->toBe(['blocks' => [$shown]]);
    app()->forgetInstance('request');
});

it('keeps the key right after the block’s ids, only while hidden', function (): void {
    expect(array_keys(BlockIds::keysOf(hbCta('A', ['disabled' => true, 'id' => 'b_0123456789']))))->toContain('disabled')
        ->and(BlockIds::keysOf(hbCta('A', ['disabled' => false])))->not->toHaveKey('disabled');
});

it('never reads a hidden block as written text, which could not say so', function (): void {
    $text = ['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ</p>']];
    expect(EntryProseBody::held([$text]))->not->toBeNull()
        ->and(EntryProseBody::held([$text + ['disabled' => true]]))->toBeNull()
        ->and(EntryProseBody::held([$text, $text + ['disabled' => true]]))->toBeNull();
});

it('names no form a hidden block holds', function (): void {
    $form = static fn (string $key, array $more = []): array => ['type' => 'form', 'props' => ['form_key' => $key]] + $more;
    expect(EntryFormPlacements::keysIn(['blocks' => [$form('bao-gia'), $form('tuyen-dung', ['disabled' => true])]]))->toBe(['bao-gia']);
});

it('marks a hidden block’s element for the builder’s frame', function (): void {
    expect(BlockRenderer::marked('<section class="x">a</section>', 2, true))->toBe('<section data-pb-i="2" data-pb-hidden class="x">a</section>')
        ->and(BlockRenderer::marked('<section class="x">a</section>', 2))->toBe('<section data-pb-i="2" class="x">a</section>');
});
