{{-- The platform's ad block on a free-trial website, directly above the footer: printed by the server, no script, no outside picture. --}}
<aside class="sf-ad" aria-label="{{ __('storefront.trial.ad_label') }}">
    <div class="sf-container sf-ad__row">
        <span class="sf-ad__tag">{{ __('storefront.trial.ad_label') }}</span>
        <p class="sf-ad__text"><b class="sf-ad__title">{{ __('storefront.trial.ad_title', ['platform' => $trial['ad']['name']]) }}</b>{{ __('storefront.trial.ad_text') }}</p>
        <a class="sf-ad__link" href="{{ $trial['ad']['url'] }}" rel="sponsored nofollow">{{ __('storefront.trial.ad_action') }}@include('theme::partials.sf-icon', ['name' => 'arrow-right', 'size' => 16])</a>
    </div>
</aside>
