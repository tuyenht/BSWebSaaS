{{-- The email Google gave ($email), shown and never asked (board 1h, 1m, 1n, 1q). --}}
<span class="su-fl" id="su-g-email">{{ __('signup.page.google.email') }} <em>· {{ __('signup.page.google.from') }}</em></span>
<div class="su-in su-in--lock" role="group" aria-labelledby="su-g-email">@include('signup::partials.google-mark')<span>{{ $email }}</span></div>
