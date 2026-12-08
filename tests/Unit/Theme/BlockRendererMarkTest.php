<?php

use App\Modules\Theme\Rendering\BlockRenderer;

/*
 * The builder's frame marks each block's first element with its place (data-pb-i), so the editor
 * can find the block on the page. What a block draws ahead of its first element is passed over
 * whole: a JSON-LD or other script, a style, a template, a noscript, a comment, a link or meta tag.
 * Markup-like text inside a script is never taken for an element.
 */

it('marks the first element of a block', function (): void {
    expect(BlockRenderer::marked('<section class="hero"><h2>Chào</h2></section>', 3))
        ->toBe('<section data-pb-i="3" class="hero"><h2>Chào</h2></section>')
        ->and(BlockRenderer::marked("\n  <div>x</div>", 0))->toBe("\n  <div data-pb-i=\"0\">x</div>")
        ->and(BlockRenderer::marked('<br/><p>x</p>', 1))->toBe('<br data-pb-i="1"/><p>x</p>');
});

it('passes over a leading script, JSON-LD included, without marking what it holds', function (): void {
    $ld = '<script type="application/ld+json">{"name":"<div class=\"x\">","faq":"<p>Hỏi</p>"}</script>';
    expect(BlockRenderer::marked($ld.'<section>FAQ</section>', 2))
        ->toBe($ld.'<section data-pb-i="2">FAQ</section>');

    $js = "<script>document.write('<div>');</script>\n<div class=\"band\">x</div>";
    expect(BlockRenderer::marked($js, 4))->toBe("<script>document.write('<div>');</script>\n<div data-pb-i=\"4\" class=\"band\">x</div>");
});

it('passes over styles, templates, noscript, comments, link and meta tags', function (): void {
    $lead = '<!-- <div>old</div> --><style>.a::before{content:"<b>"}</style><link rel="preload" href="/a.jpg" as="image">'
        .'<meta itemprop="name" content="x"><template><div>t</div></template><noscript><img src="a.jpg"></noscript>';
    expect(BlockRenderer::marked($lead.'<article>x</article>', 5))->toBe($lead.'<article data-pb-i="5">x</article>')
        ->and(BlockRenderer::marked('<SCRIPT>var a = "<p>";</SCRIPT><p>x</p>', 1))->toBe('<SCRIPT>var a = "<p>";</SCRIPT><p data-pb-i="1">x</p>');
});

it('leaves a block that draws nothing, or only what it passes over, as it is', function (): void {
    expect(BlockRenderer::marked('', 0))->toBe('')
        ->and(BlockRenderer::marked('   ', 0))->toBe('   ')
        ->and(BlockRenderer::marked('<script>var a = "<div>";</script>', 0))->toBe('<script>var a = "<div>";</script>')
        ->and(BlockRenderer::marked('a < b and 3<4', 0))->toBe('a < b and 3<4')
        // a script or comment never closed: what follows is its text, not an element
        ->and(BlockRenderer::marked('<script>var a = "<div>";', 0))->toBe('<script>var a = "<div>";')
        ->and(BlockRenderer::marked('<!-- <div>x</div>', 0))->toBe('<!-- <div>x</div>');
});
