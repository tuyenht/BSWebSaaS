{{--
    The footer made of rows ($footerRows: RowsView::footer): each row with its own colours and columns,
    then the line every footer ends with — the company's name and number, the copyright sentence, the
    policy links, the mark of the Ministry of Industry and Trade. An item is drawn by
    rows.items.<kind>; `dev` hides one (or a cell, or a row) from the other screens. $rwKind: the kind
    of page the footer closes, for footers that differ by page.
--}}
<footer class="sf-rw__foot" role="contentinfo">
@foreach ($footerRows['rows'] as $rwRow)
<div class="sf-rw sf-rw--{{ $rwRow['height'] }} sf-rw--titles-{{ $rwRow['titles'] }}{{ $rwRow['dev'] !== 'all' ? ' sf-rw__dev--'.$rwRow['dev'] : '' }}" style="{{ $rwRow['style'] }}"@isset($rwRow['mark']) data-ch="{{ $rwRow['mark'] }}"@endisset>
    <div class="sf-container sf-rw__cols{{ $rwRow['bar'] ? ' sf-rw__cols--bar' : '' }}" style="{{ $rwRow['layout'] }}">
        @foreach ($rwRow['cells'] as $rwCell)
        <div class="sf-rw__cell{{ $rwCell['span'] ? ' sf-rw__cell--span' : '' }}{{ $rwCell['strip'] ? ' sf-rw__cell--strip' : '' }}{{ $rwCell['dev'] !== 'all' ? ' sf-rw__dev--'.$rwCell['dev'] : '' }}"@isset($rwCell['mark']) data-ch="{{ $rwCell['mark'] }}"@endisset>
            @foreach ($rwCell['items'] as $rwItem)
            <div class="sf-rw__item{{ $rwItem['dev'] !== 'all' ? ' sf-rw__dev--'.$rwItem['dev'] : '' }}"@isset($rwItem['mark']) data-ch="{{ $rwItem['mark'] }}"@endisset>
@include($rwItem['view'], $rwItem['data'])
            </div>
            @endforeach
        </div>
        @endforeach
    </div>
</div>
@endforeach
@include('theme::partials.rows.'.(empty($footerRows['mini']) ? 'last' : 'mini'))
</footer>
