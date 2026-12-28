{{--
    A block button's words with its icon before or after them (BlockIcons::onButton). `of`: the props that
    hold the button (the block's, or a list item's); `button`: the name its keys start with; `words`: what
    it says. A no-break space holds the icon to the word beside it (and `.sf-bicon` never breaks inside), so it
    never stands alone on a line; the words stay one text of their own (they are typed in on the page). A button
    without an icon prints its words and nothing else: no line break may be added here.
--}}@if (($sfBi = \App\Modules\Theme\Components\BlockIcons::onButton($of, $button)) === null){{ $words }}@else{{ '' }}@if ($sfBi['at'] === 'before')<span class="sf-bicon sf-bicon--before">{!! trim(view('theme::partials.sf-icon', ['name' => $sfBi['glyph'], 'size' => 16])->render()) !!}&nbsp;</span>@endif{{ trim((string) $words) }}@if ($sfBi['at'] === 'after')<span class="sf-bicon sf-bicon--after">&nbsp;{!! trim(view('theme::partials.sf-icon', ['name' => $sfBi['glyph'], 'size' => 16])->render()) !!}</span>@endif{{ '' }}@endif
