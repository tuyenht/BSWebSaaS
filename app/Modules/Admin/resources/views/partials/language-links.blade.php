{{-- The language row of a sign-in-like page without Livewire: each language is a plain link to the language
     switch, which reloads the page in it. $with: what the switch needs to find the page again. --}}
<div class="auth-lang-pill" role="group" aria-label="{{ __('admin.language') }}">
    @foreach (\App\Modules\Admin\Support\Locales::available() as $l)
        <a href="{{ \App\Modules\Admin\Support\AdminPlane::route('locale', ['set' => $l['code'], ...$with]) }}" lang="{{ $l['code'] }}" @if ($l['active']) aria-current="true" @endif @class(['auth-lang-btn', 'auth-lang-btn--active' => $l['active']])>{{ strtoupper($l['code']) }}<span class="auth-lang-tooltip">{{ $l['label'] }}</span></a>
    @endforeach
</div>
