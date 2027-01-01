{{--
    One group of links ($rwGroup: a top-level row of the footer menu; $rwLinks: its links; $rwLook:
    Arrangement::links). The group's name is the heading; a group set along the row has none and names
    its list with it.
--}}
<div class="sf-rw__group{{ \App\Modules\Theme\Chrome\StorefrontChrome::menuItemClass($rwGroup) }}">
    @if ($rwLook !== 'row')
    <h2 class="sf-rw__title"><span>@if ($rwGroup['url'] !== '#')<a class="sf-rw__inline" href="{{ $rwGroup['url'] }}">{{ $rwGroup['label'] }}</a>@else{{ $rwGroup['label'] }}@endif</span></h2>
    @endif
    @if ($rwLinks !== [])
    <ul class="sf-rw__links sf-rw__links--{{ $rwLook }}" role="list" aria-label="{{ $rwGroup['label'] }}">
        @foreach ($rwLinks as $rwLink)
        <li class="{{ trim(\App\Modules\Theme\Chrome\StorefrontChrome::menuItemClass($rwLink)) }}">
            <a class="sf-rw__to" href="{{ $rwLink['url'] }}"@if (! empty($rwLink['active'])) aria-current="page"@endif @foreach (($rwLink['attrs'] ?? []) as $rwName => $rwValue) {{ $rwName }}="{{ $rwValue }}"@endforeach>@if ($rwLook === 'arrow')@include('theme::partials.sf-icon', ['name' => 'chevron-right', 'size' => 16])@endif<span>{{ \App\Modules\Theme\Chrome\StorefrontChrome::menuLabel($rwLink) }}</span></a>
        </li>
        @endforeach
    </ul>
    @endif
</div>
