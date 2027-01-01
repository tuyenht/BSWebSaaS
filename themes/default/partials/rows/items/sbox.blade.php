{{-- The search box in a row ($rwSize: s, m or l), with the choice of a product group before the field ($rwGroups: RowsHeader::searchGroups; null = none). --}}
<div class="sf-rw__sbox sf-rw__sbox--{{ $rwSize }}{{ $rwGroups !== null ? ' sf-rw__sbox--cat' : '' }}">
@include('theme::partials.sf-search-field', ['action' => $rwAction, 'id' => $rwId, 'small' => true])
</div>
