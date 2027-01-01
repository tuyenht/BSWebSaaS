{{-- The search box in a row ($rwSize: s, m or l). --}}
<div class="sf-rw__sbox sf-rw__sbox--{{ $rwSize }}">
@include('theme::partials.sf-search-field', ['action' => $rwAction, 'id' => $rwId, 'small' => true])
</div>
