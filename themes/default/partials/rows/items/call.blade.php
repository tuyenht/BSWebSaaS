{{-- The main number as one button ($rwPhones: RowItems::phones): an icon in the phone row ($rwIcon), the words in the phone menu. --}}
@if ($rwIcon)
<a class="sf-rw__social" href="{{ $rwPhones[0]['href'] }}" aria-label="{{ __('storefront.call_number', ['phone' => $rwPhones[0]['number']]) }}">@include('theme::partials.sf-icon', ['name' => 'phone', 'size' => 24])</a>
@else
<a class="sf-drawer__call" href="{{ $rwPhones[0]['href'] }}">@include('theme::partials.sf-icon', ['name' => 'phone', 'size' => 20])<span>{!! str_replace(':phone', '<bdi dir="ltr">'.e($rwPhones[0]['number']).'</bdi>', e(__('storefront.call_number'))) !!}</span></a>
@endif
