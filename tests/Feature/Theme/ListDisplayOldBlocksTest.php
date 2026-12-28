<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;

/*
 * A list block saved before the display group (no `layout` key) draws the element tree it always did.
 * Each expected tree below was checked equal, byte for byte, against the output of the templates as
 * they were before the group existed; the tree is what stays locked here. The golden files hold the
 * full rendered bytes, captured from the templates before the group existed. Since then a card without a
 * photo draws its frame tinted with a picture mark (the empty-photo state of the storefront board); that
 * mark is the only difference taken into the trees and the golden files.
 */

/** The element tree of some HTML: one line per element, indented by depth, tag and classes only. */
function oldBlockTree(string $html): string
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>');
    $lines = [];
    $walk = function (DOMNode $node, int $depth) use (&$walk, &$lines): void {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $lines[] = str_repeat(' ', $depth).$child->tagName.($child->getAttribute('class') !== '' ? '.'.str_replace(' ', '.', $child->getAttribute('class')) : '');
                $walk($child, $depth + 1);
            }
        }
    };
    $walk($dom->getElementsByTagName('body')->item(0), 0);

    return implode("\n", $lines);
}

/** @return list<array<string, string>> */
function oldBlockCards(): array
{
    return array_map(fn (int $i): array => ['title' => "Bài {$i}", 'url' => "/b-{$i}", 'image' => '', 'srcset' => null, 'icon' => '', 'excerpt' => 'x', 'date' => '', 'datetime' => '', 'label' => '', 'sector' => 'ng', 'short_outcome' => 'kq'], [1, 2, 3]);
}

/** @return array<string, array{0: string, 1: array<string, mixed>}> */
function oldBlockCases(): array
{
    $cases = [
        'partners' => ['partners', ['props' => ['heading' => 'H', 'logos' => [['image_url' => 'https://f/1.webp', 'name' => 'A', 'url' => '/a'], ['image_url' => 'https://f/2.webp', 'name' => 'B']]], 'items' => [], 'variant' => 'list', 'display' => null]],
        'testimonial' => ['testimonial', ['props' => ['heading' => 'H', 'items' => [['quote' => 'q1', 'name' => 'n1'], ['quote' => 'q2', 'role' => 'r']]], 'items' => [], 'variant' => 'list', 'display' => null]],
        'team' => ['team', ['props' => ['heading' => 'H', 'members' => [['name' => 'm1', 'role' => 'r'], ['name' => 'm2']]], 'items' => [], 'variant' => 'list', 'display' => null]],
    ];
    foreach (['icon-cards', 'project-cards', 'news-cards', 'overlay', 'list', 'grid'] as $variant) {
        $cases['entry '.$variant] = ['entry_grid', ['props' => ['heading' => 'H', 'view_all_label' => 'Tất cả', 'view_all_url' => '/tat-ca', 'limit' => 3], 'items' => oldBlockCards(), 'variant' => $variant, 'display' => null]];
    }

    return $cases;
}

/** @return array<string, string> */
function oldBlockTrees(): array
{
    return [
        'partners' => <<<'TREE'
section.partners
 div.sf-section-head
  h2.sf-section-head__title
  span.sf-section-head__rule
 ul.partners__list
  li.partners__item
   a.partners__link
    img.partners__logo
  li.partners__item
   img.partners__logo
TREE,
        'testimonial' => <<<'TREE'
section.sf-band.sf-band--none.sf-quotes
 div.sf-container
  div.sf-section-head
   h2.sf-section-head__title
   span.sf-section-head__rule
  ul.sf-quotes__list.sf-quotes__list--grid-2.sf-quotes__list--n2
   li
    figure.sf-quote
     span.sf-quote__mark
      svg.sf-icon
       path
     blockquote.sf-quote__text
      p
     figcaption.sf-quote__by
      span.sf-quote__avatar.sf-quote__avatar--initial
      span.sf-quote__who
       span.sf-quote__name
   li
    figure.sf-quote
     span.sf-quote__mark
      svg.sf-icon
       path
     blockquote.sf-quote__text
      p
     figcaption.sf-quote__by
      span.sf-quote__who
       span.sf-quote__role
TREE,
        'team' => <<<'TREE'
section.sf-band.sf-band--none.sf-team
 div.sf-container
  div.sf-section-head
   h2.sf-section-head__title
   span.sf-section-head__rule
  ul.sf-team__list.sf-team__list--grid-3.sf-team__list--n2
   li.sf-member
    span.sf-member__photo.sf-member__photo--initial
    h3.sf-member__name
    p.sf-member__role
   li.sf-member
    span.sf-member__photo.sf-member__photo--initial
    h3.sf-member__name
TREE,
        'entry icon-cards' => <<<'TREE'
section.sf-band.sf-band--none.sf-cards.sf-cards--icon
 div.sf-container
  div.sf-section-head
   h2.sf-section-head__title
   span.sf-section-head__rule
  ul.sf-grid.sf-grid--4
   li
    article.sf-card.sf-card--icon
     h3.sf-card__title
      a.sf-card__link
     p.sf-card__text
     span.sf-card__more
      span.sf-card__arrow
   li
    article.sf-card.sf-card--icon
     h3.sf-card__title
      a.sf-card__link
     p.sf-card__text
     span.sf-card__more
      span.sf-card__arrow
   li
    article.sf-card.sf-card--icon
     h3.sf-card__title
      a.sf-card__link
     p.sf-card__text
     span.sf-card__more
      span.sf-card__arrow
  div.sf-view-all
   a.sf-view-all__link
TREE,
        'entry project-cards' => <<<'TREE'
section.sf-band.sf-band--none.sf-cards.sf-cards--project
 div.sf-container
  div.sf-section-head
   h2.sf-section-head__title
   span.sf-section-head__rule
  ul.sf-grid.sf-grid--4s
   li
    article.sf-card.sf-card--project
     div.sf-card__frame.sf-card__frame--8x5.sf-card__frame--empty
      span.sf-card__nophoto
       svg.sf-icon
        rect
        circle
        path
      span.sf-card__shade
     div.sf-card__body
      h3.sf-card__title
       a.sf-card__link
      p.sf-card__text
   li
    article.sf-card.sf-card--project
     div.sf-card__frame.sf-card__frame--8x5.sf-card__frame--empty
      span.sf-card__nophoto
       svg.sf-icon
        rect
        circle
        path
      span.sf-card__shade
     div.sf-card__body
      h3.sf-card__title
       a.sf-card__link
      p.sf-card__text
   li
    article.sf-card.sf-card--project
     div.sf-card__frame.sf-card__frame--8x5.sf-card__frame--empty
      span.sf-card__nophoto
       svg.sf-icon
        rect
        circle
        path
      span.sf-card__shade
     div.sf-card__body
      h3.sf-card__title
       a.sf-card__link
      p.sf-card__text
  div.sf-view-all
   a.sf-view-all__link
TREE,
        'entry news-cards' => <<<'TREE'
section.sf-band.sf-band--none.sf-cards.sf-cards--news
 div.sf-container
  div.sf-section-head
   h2.sf-section-head__title
   span.sf-section-head__rule
  ul.sf-grid.sf-grid--4s
   li
    article.sf-card.sf-card--news
     div.sf-card__frame.sf-card__frame--8x5.sf-card__frame--empty
      span.sf-card__nophoto
       svg.sf-icon
        rect
        circle
        path
     div.sf-card__body
      h3.sf-card__title
       a.sf-card__link
      p.sf-card__text
      span.sf-card__more
       span.sf-card__arrow
   li
    article.sf-card.sf-card--news
     div.sf-card__frame.sf-card__frame--8x5.sf-card__frame--empty
      span.sf-card__nophoto
       svg.sf-icon
        rect
        circle
        path
     div.sf-card__body
      h3.sf-card__title
       a.sf-card__link
      p.sf-card__text
      span.sf-card__more
       span.sf-card__arrow
   li
    article.sf-card.sf-card--news
     div.sf-card__frame.sf-card__frame--8x5.sf-card__frame--empty
      span.sf-card__nophoto
       svg.sf-icon
        rect
        circle
        path
     div.sf-card__body
      h3.sf-card__title
       a.sf-card__link
      p.sf-card__text
      span.sf-card__more
       span.sf-card__arrow
  div.sf-view-all
   a.sf-view-all__link
TREE,
        'entry overlay' => <<<'TREE'
section.sf-band.sf-band--none.sf-cards.sf-cards--product-overlay
 div.sf-container
  div.sf-section-head
   h2.sf-section-head__title
   span.sf-section-head__rule
  ul.sf-grid.sf-grid--3s
   li
    article.sf-card.sf-card--product-overlay
     div.sf-card__frame.sf-card__frame--4x3.sf-card__frame--empty
      span.sf-card__nophoto
       svg.sf-icon
        rect
        circle
        path
      span.sf-card__shade
      span.sf-card__hover
       span.sf-card__eye
        svg.icon
         path
         path
      div.sf-card__caption
       h3.sf-card__title
        a.sf-card__link
   li
    article.sf-card.sf-card--product-overlay
     div.sf-card__frame.sf-card__frame--4x3.sf-card__frame--empty
      span.sf-card__nophoto
       svg.sf-icon
        rect
        circle
        path
      span.sf-card__shade
      span.sf-card__hover
       span.sf-card__eye
        svg.icon
         path
         path
      div.sf-card__caption
       h3.sf-card__title
        a.sf-card__link
   li
    article.sf-card.sf-card--product-overlay
     div.sf-card__frame.sf-card__frame--4x3.sf-card__frame--empty
      span.sf-card__nophoto
       svg.sf-icon
        rect
        circle
        path
      span.sf-card__shade
      span.sf-card__hover
       span.sf-card__eye
        svg.icon
         path
         path
      div.sf-card__caption
       h3.sf-card__title
        a.sf-card__link
  div.sf-view-all
   a.sf-view-all__link
TREE,
        'entry list' => <<<'TREE'
section.entry-grid
 h2.entry-grid__heading
 ul.entry-grid__list
  li.entry-grid__card
   h3.entry-grid__title
    a
   span.entry-grid__sector
   p.entry-grid__outcome
  li.entry-grid__card
   h3.entry-grid__title
    a
   span.entry-grid__sector
   p.entry-grid__outcome
  li.entry-grid__card
   h3.entry-grid__title
    a
   span.entry-grid__sector
   p.entry-grid__outcome
TREE,
        'entry grid' => <<<'TREE'
section.entry-grid
 h2.entry-grid__heading
 ul.entry-grid__list
  li.entry-grid__card
   h3.entry-grid__title
    a
   span.entry-grid__sector
   p.entry-grid__outcome
  li.entry-grid__card
   h3.entry-grid__title
    a
   span.entry-grid__sector
   p.entry-grid__outcome
  li.entry-grid__card
   h3.entry-grid__title
    a
   span.entry-grid__sector
   p.entry-grid__outcome
TREE,
    ];
}

it('draws a block saved before the display group with the element tree it always had', function (string $name): void {
    app()->setLocale('vi');
    [$view, $data] = oldBlockCases()[$name];

    expect(oldBlockTree(View::make('theme::sections.'.$view, $data)->render()))->toBe(oldBlockTrees()[$name]);
})->with(array_keys(oldBlockCases()));

it('draws a block saved before the display group as the exact bytes it always drew', function (string $name): void {
    app()->setLocale('vi');
    [$view, $data] = oldBlockCases()[$name];
    $file = __DIR__.'/golden/old-block-'.str_replace(' ', '-', $name).'.html';
    $html = View::make('theme::sections.'.$view, $data)->render();

    expect($html)->toBe(file_get_contents($file));
})->with(array_keys(oldBlockCases()));

it('draws the "view all" button of a block with a plain address as the exact bytes it always drew', function (string $type, string $variant, bool $tabs): void {
    app()->setLocale('vi');
    // the partial as it was before a link could be chosen for the button
    $old = <<<'BLADE'
{{-- The "view all" button under a card section: only when both its label and a safe link are set. --}}
@php($sfViewAllSafe = \App\Modules\Shared\Support\SafeLink::href($url ?? null))
@php($sfViewAllUrl = $sfViewAllSafe === null ? null : app(\App\Modules\Tenancy\Context\OwnHosts::class)->relative($sfViewAllSafe))
@if (($show ?? true) && ($label ?? '') !== '' && $sfViewAllUrl !== null)
<div class="sf-view-all">
    <a class="sf-view-all__link" href="{{ $sfViewAllUrl }}">{{ $label }}</a>
</div>
@endif

BLADE;
    $cards = $variant === 'job' ? array_map(static fn (array $card): array => $card + ['group' => ''], oldBlockCards()) : oldBlockCards();
    $render = static function (string $url) use ($type, $variant, $tabs, $cards): string {
        // the ids the alternating rows have taken are kept on the request
        request()->attributes->remove('sf_zigzag_ids');

        return View::make('theme::sections.entry_grid', [
            'props' => ['heading' => 'H', 'view_all_label' => 'Tất cả & hơn', 'view_all_url' => $url, 'limit' => 3],
            'items' => $type === 'entry_grid' ? $cards : [],
            'variant' => $variant,
            'display' => null,
            'tabs' => $tabs ? [['name' => 'Một', 'items' => $cards, 'view_all' => true, 'display' => null]] : [],
        ])->render();
    };

    $urls = ['/tat-ca', 'https://example.com/a?b=1&c=2', '//example.com', 'javascript:alert(1)', 'www.example.com', ''];
    $now = array_map($render, $urls);

    $dir = sys_get_temp_dir().'/old-view-all-'.getmypid();
    File::ensureDirectoryExists($dir.'/partials');
    File::put($dir.'/partials/sf-view-all.blade.php', $old);
    View::prependNamespace('theme', $dir);
    View::getFinder()->flush();
    $before = array_map($render, $urls);
    File::deleteDirectory($dir);

    expect($now)->toBe($before)
        ->and($now[0])->toContain('<a class="sf-view-all__link" href="/tat-ca">');
})->with([
    ['entry_grid', 'icon-cards', false], ['entry_grid', 'project-cards', false], ['entry_grid', 'news-cards', false],
    'news cards with tabs' => ['entry_grid', 'news-cards', true], ['entry_grid', 'zigzag', false], ['entry_grid', 'job', false],
    ['product_grid', 'overlay', false],
]);
