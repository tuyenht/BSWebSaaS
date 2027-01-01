{{-- One of the website's shared blocks ($rwHtml: RowsBlocks, already drawn), in the row's colours or on a light ground ($rwGround: RowsView). --}}
<div class="sf-rw__block{{ $rwNarrow ? ' sf-rw__block--narrow' : '' }}{{ $rwGround }}">{{ $rwHtml }}</div>
