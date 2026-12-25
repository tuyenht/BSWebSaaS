{{-- «Tôi đồng ý…» and «Gửi tôi tin…», both empty at first, on step 1 and on the card after Google. $first: the first field to fix. --}}
@php
    $doc = static fn (?string $url, string $text): string => $url === null
        ? e($text)
        : '<a class="su-lk" href="'.e($url).'" target="_blank" rel="noopener">'.e($text).'</a>';
@endphp
<div class="su-ck">
    <input id="su-terms" name="terms" type="checkbox" value="1" required @checked(old('terms'))
        @if ($errors->has('terms')) aria-invalid="true" aria-describedby="su-terms-err" @endif @if ($first === 'terms') autofocus @endif>
    <label for="su-terms">{!! __('signup.page.field.terms', ['terms' => $doc($termsUrl, __('signup.page.field.terms_link')), 'privacy' => $doc($privacyUrl, __('signup.page.field.privacy_link'))]) !!}</label>
</div>
@error('terms')<p class="su-err" id="su-terms-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

<div class="su-ck">
    <input id="su-marketing" name="marketing" type="checkbox" value="1" @checked(old('marketing'))>
    <label for="su-marketing">{{ __('signup.page.field.marketing') }}</label>
</div>
