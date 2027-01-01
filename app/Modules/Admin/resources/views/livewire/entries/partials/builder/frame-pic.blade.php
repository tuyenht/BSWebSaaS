{{-- The small picture of a «Khung trang» choice (board 27 frSvg): the page as that frame draws it, in the
     admin's own colours (light and dark). Takes $name. --}}
<svg class="pb-around__pic" viewBox="0 0 64 48" aria-hidden="true" focusable="false">
    <rect class="pg" x=".5" y=".5" width="63" height="47" rx="4" />
    @switch($name)
        @case('over')
            <rect class="ln" x="6" y="5" width="52" height="21" rx="1" /><rect class="pg0" x="10" y="8" width="44" height="3" rx="1.5" />
            <rect class="ln" x="6" y="30" width="40" height="3" rx="1.5" /><rect class="ac" x="6" y="38" width="52" height="5" rx="1" />
            @break
        @case('ads')
            <rect class="ac" x="6" y="5" width="12" height="4" rx="1" /><rect class="ac" x="44" y="5" width="14" height="4" rx="2" /><rect class="ph" x="6" y="13" width="52" height="15" rx="1" />
            <rect class="ac" x="22" y="31" width="20" height="5" rx="2.5" /><rect class="ln" x="18" y="41" width="28" height="3" rx="1.5" />
            @break
        @case('blank')
            <rect class="ph" x="6" y="6" width="52" height="36" rx="1" /><rect class="ln" x="18" y="18" width="28" height="3" rx="1.5" /><rect class="ac" x="22" y="26" width="20" height="6" rx="3" />
            @break
        @case('one')
            <rect class="ac" x="6" y="5" width="52" height="5" rx="1" />
            <rect class="ac" x="6" y="12" width="10" height="3" rx="1.5" /><rect class="ln" x="20" y="12" width="10" height="3" rx="1.5" /><rect class="ln" x="34" y="12" width="10" height="3" rx="1.5" /><rect class="ln" x="48" y="12" width="10" height="3" rx="1.5" />
            <rect class="ph" x="6" y="18" width="52" height="8" rx="1" /><rect class="ph" x="6" y="28" width="52" height="8" rx="1" /><rect class="ac" x="6" y="38" width="52" height="5" rx="1" />
            @break
        @case('side')
            <rect class="ac" x="6" y="5" width="52" height="5" rx="1" /><rect class="ph" x="6" y="13" width="34" height="22" rx="1" /><rect class="ln" x="43" y="13" width="15" height="22" rx="1" /><rect class="ac" x="6" y="38" width="52" height="5" rx="1" />
            @break
        @default
            <rect class="ac" x="6" y="5" width="52" height="5" rx="1" /><rect class="ph" x="6" y="13" width="52" height="11" rx="1" />
            <rect class="ln" x="6" y="27" width="34" height="3" rx="1.5" /><rect class="ln" x="6" y="32" width="44" height="3" rx="1.5" /><rect class="ac" x="6" y="38" width="52" height="5" rx="1" />
    @endswitch
</svg>
