{{--
    One official document as a card ($row, LegalDocumentPresenter): its kind and number, then with $full its
    summary and its state, and who issued it on what day. The whole card is the link's target.
--}}
<span class="sf-legal__vno">@if ($row['kind'] !== ''){{ __('storefront.legal_documents.numbered', ['kind' => $row['kind']]) }} @endif
@if ($full || $row['url'] === null)<span class="sf-legal__no">{{ $row['number'] }}</span>@else<a class="sf-legal__no sf-legal__hit" href="{{ $row['url'] }}">{{ $row['number'] }}</a>@endif</span>
@if ($full)
<a class="sf-legal__sum sf-legal__hit"@if ($row['url'] !== null) href="{{ $row['url'] }}"@endif>{{ $row['title'] }}</a>
@endif
<small class="sf-legal__by">{!! __('storefront.legal_documents.issued_by', ['date' => '<time datetime="'.e($row['issuedAt']).'">'.e($row['issued']).'</time>', 'issuer' => e($row['issuer'])]) !!}</small>
@if ($full)
<span><span class="sf-legal__state sf-legal__state--{{ $row['state'] }}">{{ $row['stateLabel'] }}</span></span>
@endif
