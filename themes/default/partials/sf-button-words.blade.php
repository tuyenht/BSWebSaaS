{{--
    A block button's words with its icon before or after them (BlockIcons::onButton). `of`: the props that
    hold the button (the block's, or a list item's); `button`: the name its keys start with; `words`: what
    it says. A button without an icon prints its words and nothing else: no line break may be added here.
--}}@if (($sfBi = \App\Modules\Theme\Components\BlockIcons::onButton($of, $button)) !== null && $sfBi['at'] === 'before'){!! trim(view('theme::partials.sf-icon', ['name' => $sfBi['glyph'], 'size' => 16, 'iconClass' => 'sf-bicon sf-bicon--before'])->render()) !!}@endif{{ $words }}@if ($sfBi !== null && $sfBi['at'] === 'after'){!! trim(view('theme::partials.sf-icon', ['name' => $sfBi['glyph'], 'size' => 16, 'iconClass' => 'sf-bicon sf-bicon--after'])->render()) !!}@endif
