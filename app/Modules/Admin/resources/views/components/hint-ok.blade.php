@props(['key', 'focus' => '[data-set-info]', 'variant' => 'outline'])
@php
    // "Đã hiểu" on a first-time explanation (one of FirstHints::KEYS): remembers for the signed-in
    // member, on the server, that they read it, then redraws the Livewire page around it — the page
    // then shows the explanation in its section's (i) note instead of in full, and focus moves to
    // that (i) (or to $focus, a selector of the place the page names). When the request fails the explanation stays where it is and a short line says so.
    // `variant` 'outline' (default) draws the small outlined button on the surface colour (its words read on a tinted card); 'link' draws a quiet text link in the
    // accent colour (no border, no fill, a light tint on hover), underlined when its container is narrower
    // than 37.5rem (600px) — the members screen's note (design board 22-thanh-vien). Both keep the full hit area.
    $url = \App\Modules\Admin\Support\AdminPlane::route('hint.dismiss');
    $look = $variant === 'link'
        ? 'hit-area inline-flex min-h-control-row shrink-0 items-center justify-center rounded bg-transparent px-2.5 py-1 text-small font-medium leading-tight text-primary-text underline-offset-2 transition-colors hover:bg-primary-soft disabled:opacity-60 @max-[37.5rem]:px-1 @max-[37.5rem]:underline'
        : 'hit-area inline-flex min-h-control-row shrink-0 items-center justify-center rounded border border-secondary-text bg-surface px-2.5 py-1 text-caption font-medium leading-tight text-secondary-text transition-colors hover:bg-secondary hover:text-white disabled:opacity-60';
@endphp
<span {{ $attributes->only('class')->merge(['class' => 'inline-flex flex-col items-end gap-1']) }} x-data="{ busy: false, failed: false }">
<button type="button" data-hint-ok="{{ $key }}"
        x-bind:aria-busy="busy ? 'true' : 'false'" x-bind:disabled="busy"
        x-on:click="if (busy) { return } busy = true; failed = false;
            fetch({{ \Illuminate\Support\Js::from($url) }}, { method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '' },
                body: JSON.stringify({ key: {{ \Illuminate\Support\Js::from($key) }} }) })
            .then((r) => { if (! r.ok) { throw new Error(String(r.status)) } return $wire.$refresh() })
            .then(() => { document.querySelector({{ \Illuminate\Support\Js::from($focus) }})?.focus() })
            .catch(() => { failed = true }).finally(() => { busy = false })"
        {{ $attributes->except('class')->merge(['class' => $look]) }}>{{ __('admin.hint.ok') }}</button>
<span role="alert" x-show="failed" x-cloak class="text-caption text-danger-text">{{ __('admin.hint.fail') }}</span>
</span>
