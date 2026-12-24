{{-- One choice of the builder's «Trình bày» as buttons in a row: $row of LookRows, $i = block index. «Trên điện
     thoại» also shows the page at a phone's width. A row with no options only says something about the list. --}}
<div class="block-look__setting" role="group" aria-labelledby="{{ $idp ?? '' }}look-{{ $i }}-c-{{ $row['prop'] }}">
    <span class="block-look__label" id="{{ $idp ?? '' }}look-{{ $i }}-c-{{ $row['prop'] }}">{{ $row['label'] }}</span>
    @if ($row['options'] !== [])
    <div class="seg seg-soft">
        @foreach ($row['options'] as $option)
            <button type="button" wire:click="setBlockChoice({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($row['prop']) }}, {{ \Illuminate\Support\Js::from($option['value']) }})"@if ($row['prop'] === 'mobile') x-on:click="showPhone({{ \Illuminate\Support\Js::from(__('entries.disp_mobile_said')) }})"@endif aria-pressed="{{ $row['now'] === $option['value'] ? 'true' : 'false' }}">{{ $option['label'] }}</button>
        @endforeach
    </div>
    @endif
    @if ($row['note'] !== '')
        <p class="block-look__hint">{{ $row['note'] }}</p>
    @endif
</div>
