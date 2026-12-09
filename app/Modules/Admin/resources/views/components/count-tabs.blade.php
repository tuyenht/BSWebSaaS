@props([
    'tabs' => [],
    'active' => null,
    'label',
    'panel',
    // the tabs' id prefix: tab "x" is "{ids}-x" (default "{panel}-tab")
    'ids' => null,
    // what a tab's click does: `action` names the host Livewire method that takes the tab's key,
    // otherwise `model` names the host property it sets
    'action' => null,
    'model' => null,
])
@php
    // A row of tabs, each with its count (canvas .dli-tabs / .dli-tab .n, «Thông báo» c-thong-bao),
    // drawn by the server: a click calls the host's `action` with the tab's key (or sets `model`). They
    // are ARIA tabs over one panel: the host wraps the tab's content in role="tabpanel" with id $panel,
    // labelled by the chosen tab. ← → Home End move between the tabs and open the one reached. Any
    // number of tabs: the row wraps instead of scrolling (the boards' tab rows, «Thông báo» included),
    // so every tab is seen whole; each row has its own bottom line across the width, under the chosen
    // tab's 2px line (app.css tab-rows). A name longer than the row wraps inside its tab.
    // That line is the strong border, as the other tab rows' (tabs, kind-tabs): app.css tab-rows draws it in
    // --color-border, so the row reads that token as the strong one (no tab or count bubble inside draws it).
    //
    // $tabs: list<array{key: string, label: string, count?: int|string|null, icon?: string}>; a string count is shown as given ("99+");
    // `icon` draws that icon before the name (board «Giá & bán hàng» .gb-tab)
    $ids ??= $panel.'-tab';
    $num = fn (int|string|null $n): ?string => is_int($n) ? \Illuminate\Support\Number::format($n, locale: app()->getLocale()) : $n;
    $click = fn (string $key): string => $action !== null
        ? $action.'('.\Illuminate\Support\Js::from($key).')'
        : '$set('.\Illuminate\Support\Js::from($model).', '.\Illuminate\Support\Js::from($key).')';
@endphp
<div role="tablist" aria-label="{{ $label }}"
     x-on:keydown="if (! ['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes($event.key)) return; const t = [...$el.querySelectorAll('[role=tab]')], i = t.indexOf(document.activeElement); if (i < 0) return; const k = $event.key, n = k === 'Home' ? 0 : k === 'End' ? t.length - 1 : (i + (k === 'ArrowRight' ? 1 : -1) + t.length) % t.length; $event.preventDefault(); t[n].focus(); t[n].click()"
     {{ $attributes->merge(['class' => 'tab-rows min-w-0 items-end gap-0.5 [--color-border:var(--color-border-strong)]']) }}>
    @foreach ($tabs as $tab)
        @php $on = $tab['key'] === $active; @endphp
        <button type="button" role="tab" id="{{ $ids }}-{{ $tab['key'] }}" aria-controls="{{ $panel }}" title="{{ $tab['label'] }}"
                aria-selected="{{ $on ? 'true' : 'false' }}" tabindex="{{ $on ? '0' : '-1' }}"
                wire:key="{{ $ids }}-{{ $tab['key'] }}" wire:click="{{ $click($tab['key']) }}"
                @class([
                    'inline-flex min-h-control items-center gap-1.5 border-b-2 px-2.5 text-body transition-colors any-pointer-coarse:min-h-hit @max-[37.4375rem]:gap-1 @max-[37.4375rem]:px-2',
                    'border-transparent font-medium text-text-muted hover:text-text-strong' => ! $on,
                    'border-primary-text font-semibold text-primary-text' => $on,
                ])>
            @isset($tab['icon'])
                <x-bs-admin::icon :name="$tab['icon']" class="size-[1.15em] shrink-0" />
            @endisset
            <span>{{ $tab['label'] }}</span>
            @if (($n = $num($tab['count'] ?? null)) !== null)
                <x-bs-admin::tab-count :on="$on">{{ $n }}</x-bs-admin::tab-count>
            @endif
        </button>
    @endforeach
</div>
