{{-- One row of a header ($rwRow: RowsHeader), its cells on the left, in the middle and on the right. $rwPhoneRow: the row with the menu button; $rwVeil: it lies over the page's first picture. --}}
<div class="sf-rw sf-rw--{{ $rwRow['height'] }}{{ $rwPhoneRow ? ' sf-rw__mob' : '' }}{{ $rwRow['main'] ? ' sf-rw__main' : '' }}{{ $rwRow['sticky'] ? ' sf-rw__stick' : '' }}{{ $rwRow['dev'] !== 'all' ? ' sf-rw__dev--'.$rwRow['dev'] : '' }}{{ $rwRow['bar'] ? ' sf-rw__calls' : '' }}{{ $rwVeil ? ' sf-rw__over' : '' }}" style="{{ $rwRow['style'] }}"@isset($rwRow['mark']) data-ch="{{ $rwRow['mark'] }}"@endisset>
    <div class="sf-container sf-rw__line{{ $rwRow['middle'] !== '' ? ' sf-rw__line--'.$rwRow['middle'] : '' }}">
        @foreach ($rwRow['cells'] as $rwCell)
        <div class="sf-rw__side sf-rw__side--{{ $rwCell['at'] }}"@isset($rwCell['mark']) data-ch="{{ $rwCell['mark'] }}"@endisset>
            @foreach ($rwCell['items'] as $rwItem)
            <div class="sf-rw__it{{ $rwItem['dev'] !== 'all' ? ' sf-rw__dev--'.$rwItem['dev'] : '' }}{{ $rwItem['bar'] ? ' sf-rw__calls' : '' }}"@isset($rwItem['mark']) data-ch="{{ $rwItem['mark'] }}"@endisset>
@include($rwItem['view'], $rwItem['data'])
            </div>
            @endforeach
        </div>
        @endforeach
    </div>
</div>
