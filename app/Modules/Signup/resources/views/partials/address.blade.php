{{--
    «Địa chỉ xem thử» (board 3a/3b): the address name, the platform's base after it, and under it what
    the check says: «Dùng được», or why not (the form's error, or signup.js's check while typing, both
    in the same polite live region). Used by step 3 and by «Thử lại» on step 4 when the address must
    change. $value: what to fill in; $bad: the form refused it; $focus: the first field to fix.
--}}
<label class="su-fl" for="su-slug">{{ __('signup.page.website.address') }}</label>
<div @class(['su-in', 'bad' => $bad]) data-su-address>
    <input id="su-slug" name="slug" type="text" maxlength="{{ \App\Modules\Admin\Support\Sites\SiteWizard::SUB_MAX }}" required
        value="{{ $value }}" autocomplete="off" autocapitalize="none" spellcheck="false"
        data-su-slug data-check="{{ route('signup.address') }}"
        aria-describedby="su-slug-base su-slug-msg su-slug-hint"
        @if ($bad) aria-invalid="true" @endif @if ($focus) autofocus @endif>
    <span class="su-sfx" id="su-slug-base">.{{ $base }}</span>
</div>
<div id="su-slug-msg" aria-live="polite" data-su-slug-msg>
    @error('slug')<p class="su-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror
</div>
<template data-su-slug-ok><p class="su-okm su-okm--f">@include('signup::partials.icon', ['name' => 'check'])<span></span></p></template>
<template data-su-slug-bad><p class="su-err">@include('signup::partials.icon', ['name' => 'alert'])<span></span></p></template>
<p class="su-hint" id="su-slug-hint">{{ __('signup.page.website.address_hint') }}</p>
