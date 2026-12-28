{{--
    A list with nothing in it yet, as the design draws it: a soft brand glyph, an h2 saying so, a line of
    help and, when there is somewhere to go, one button. `title` and `text` are already translated, an empty `text` prints no line;
    `button` is ['label' => …, 'href' => a server-built URL] or null; `icon` a StorefrontIcons name.
    Left-aligned in a dashed frame at most 40em wide.
--}}
<div class="sf-empty-state">
    <span class="sf-empty-state__icon" aria-hidden="true">@include('theme::partials.sf-icon', ['name' => $icon ?? 'newspaper', 'size' => 20, 'stroke' => 1.75])</span>
    <h2 class="sf-empty-state__title">{{ $title }}</h2>
@if ($text !== '')
    <p class="sf-empty-state__text">{{ $text }}</p>
@endif
@if (! empty($button['href']))
    <a class="sf-empty-state__button" href="{{ $button['href'] }}">{{ $button['label'] }}@include('theme::partials.sf-icon', ['name' => 'arrow-right', 'size' => 20])</a>
@endif
</div>
