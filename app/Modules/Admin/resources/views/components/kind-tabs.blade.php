@props([
    'tabs' => [],
    'active' => null,
    'model',
    'label',
    'panel',
    // boxes in one frame, the chosen one filled (canvas .km-sub2): for groups that stand under a row of tabs
    'framed' => false,
])
@php
    // Tabs that switch the KIND of record a screen shows (canvas .sx-tabs3: "Thành viên" / "Lời mời"),
    // drawn by the server: a click sets the host Livewire property $model. Unlike the status-group row
    // (group-row, aria-pressed filters of one list), these are ARIA tabs over one panel: the host wraps
    // its content in role="tabpanel" with id $panel, labelled by the chosen tab (id "{$panel}-tab-{key}").
    // ← → Home End move between tabs and open the one reached. At most three; below 600 they share
    // the row evenly and their names wrap, never cut. Framed ones keep their own width, and the frame wraps.
    //
    // $tabs: list<array{key: string, label: string, icon?: string, count?: int|null, cap?: int}>; a count above its cap reads "{cap}+"
    $fmt = fn (?int $n, ?int $cap = null): ?string => $n === null ? null
        : ($cap !== null && $n > $cap ? \Illuminate\Support\Number::format($cap, locale: app()->getLocale()).'+' : \Illuminate\Support\Number::format($n, locale: app()->getLocale()));
    $setter = fn (string $key): string => '$set('.\Illuminate\Support\Js::from($model).', '.\Illuminate\Support\Js::from($key).')';
@endphp
<div role="tablist" aria-label="{{ $label }}"
     x-on:keydown="if (! ['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes($event.key)) return; const t = [...$el.querySelectorAll('[role=tab]')], i = Math.max(0, t.indexOf(document.activeElement)), k = $event.key, n = k === 'Home' ? 0 : k === 'End' ? t.length - 1 : (i + (k === 'ArrowRight' ? 1 : -1) + t.length) % t.length; $event.preventDefault(); t[n].focus(); t[n].click()"
     {{ $attributes->merge(['class' => $framed ? 'inline-flex w-fit max-w-full flex-wrap gap-1 rounded-md border border-border bg-surface p-1' : 'flex gap-1 border-b border-border-strong']) }}>
    @foreach ($tabs as $tab)
        @php $on = $tab['key'] === $active; @endphp
        <button type="button" role="tab" id="{{ $panel }}-tab-{{ $tab['key'] }}" aria-controls="{{ $panel }}"
                aria-selected="{{ $on ? 'true' : 'false' }}" tabindex="{{ $on ? '0' : '-1' }}"
                wire:click="{{ $setter($tab['key']) }}"
                @class([
                    'inline-flex min-h-control min-w-0 items-center gap-1.5 text-body transition-colors any-pointer-coarse:min-h-hit',
                    '-mb-px border-b-2 px-3 max-[599.98px]:flex-[1_1_0] max-[599.98px]:justify-center max-[599.98px]:text-center' => ! $framed,
                    'rounded px-3.5' => $framed,
                    'font-medium text-text-muted hover:text-text-strong' => ! $on,
                    'font-semibold text-primary-text' => $on,
                    'border-transparent' => ! $framed && ! $on,
                    'border-primary-text' => ! $framed && $on,
                    'bg-primary-soft' => $framed && $on,
                ])>
            @isset($tab['icon'])
                <x-bs-admin::icon :name="$tab['icon']" class="size-4 shrink-0" />
            @endisset
            <span class="[overflow-wrap:anywhere]">{{ $tab['label'] }}</span>
            @if (($n = $fmt($tab['count'] ?? null, $tab['cap'] ?? null)) !== null)
                <x-bs-admin::tab-count>{{ $n }}</x-bs-admin::tab-count>
            @endif
        </button>
    @endforeach
</div>
