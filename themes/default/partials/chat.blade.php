{{-- The «Chat» button ($sfChat: Storefront\Tracking\ChatWidget; board 40-website-khach, part 12) and its two
     small panels: the sentence every visitor reads before the provider's window first loads in a visit, and
     what to do when it did not open. Printed inside the floating contact group's box (theme::partials.floating-contact), so
     it stands where that group stands and rises with it above the cookie bar. Hidden until
     resources/js/sf-chat.js runs: without a script no button that does nothing. Nothing here names the
     provider's hosts but the data-sf-chat attribute, which no browser loads from. --}}
@php
    $chIcon = static fn (string $code): string => '<svg class="sf-chat__i" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="'.e(\App\Modules\Theme\Chrome\ContactIcons::PATHS[$code] ?? \App\Modules\Theme\Chrome\ContactIcons::solid($code) ?? '').'"/></svg>';
    $chPhone = $sfChat['phone'];
@endphp
<div class="sf-chat" data-sf-chat="{{ $sfChat['config'] }}" hidden>
    <div class="sf-chat__panel" id="sf-chat-ask" role="dialog" aria-label="{{ __('storefront.chat.open') }}" aria-describedby="sf-chat-ask-t" tabindex="-1" hidden>
        <p id="sf-chat-ask-t">{!! str_replace(':tool', e($sfChat['name']), \Illuminate\Support\Str::replaceFirst(':tool', '<b>'.e($sfChat['name']).'</b>', e(__('storefront.chat.ask')))) !!}</p>
        <div class="sf-chat__acts"><button type="button" class="sf-chat__b" data-sf-chat-do="agree">{!! $chIcon('ri-chat-3-line') !!}{{ __('storefront.chat.open') }}</button>@if ($chPhone !== null)<a class="sf-chat__b sf-chat__b--out" href="{{ $chPhone['href'] }}">{!! $chIcon('ri-phone-line') !!}{{ __('storefront.chat.call_instead') }}</a>@endif<button type="button" class="sf-chat__x" data-sf-chat-do="close" aria-label="{{ __('storefront.fc_close') }}">{!! $chIcon('ri-close-line') !!}</button></div>
    </div>
    <div class="sf-chat__panel" id="sf-chat-failed" role="alert" tabindex="-1" hidden>
        <p><b>{{ __('storefront.chat.failed') }}</b> {{ __('storefront.chat.failed_why') }}@if ($chPhone !== null) {!! strtr(e(__('storefront.chat.failed_call')), [':phone' => '<a href="'.e($chPhone['href']).'">'.e($chPhone['text']).'</a>']) !!}@endif</p>
        <div class="sf-chat__acts">@if ($chPhone !== null)<a class="sf-chat__b" href="{{ $chPhone['href'] }}">{!! $chIcon('ri-phone-fill') !!}{{ __('storefront.chat.call', ['phone' => $chPhone['text']]) }}</a>@endif<button type="button" class="sf-chat__b sf-chat__b--out" data-sf-chat-do="retry">{!! $chIcon('ri-refresh-line') !!}{{ __('storefront.chat.retry') }}</button><button type="button" class="sf-chat__x" data-sf-chat-do="close" aria-label="{{ __('storefront.fc_close') }}">{!! $chIcon('ri-close-line') !!}</button></div>
    </div>
    <button type="button" class="sf-chat__btn" aria-label="{{ __('storefront.chat.open') }}" aria-expanded="false" data-busy="{{ __('storefront.chat.busy') }}" data-busy-aria="{{ __('storefront.chat.busy_aria') }}">{!! $chIcon('ri-message-3-fill') !!}<span class="sf-chat__spin" aria-hidden="true"></span><span class="sf-chat__t">{{ __('storefront.chat.btn') }}</span></button>
</div>
@vite(['resources/js/sf-chat.js'])
