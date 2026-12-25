@props([
    'section',
    'name',
])
@php
    // The options of one Filter section, shared by the section's own panel and the Filter sheet: native radios (one
    // choice) or checkboxes (several) bound live to the host property, each with its count. $name keeps the radio
    // groups of the two surfaces apart, so checking one never unchecks the other's copy.
    //
    // $section: array{key: string, model: string, multiple?: bool, options: list<array{value: string, label: string, count?: int|null, divider?: bool}>,
    //           search?: array{model: string, label: string, placeholder?: string}, note?: string,
    //           range?: array{from: string, to: string, from_label: string, to_label: string},
    //           more?: array{label: string, call: string}}
    // search: a field above the options that narrows them (a long list such as websites); its host property is
    //         bound with a short debounce and the host returns the matching options.
    // range: two date fields below the options ("Từ ngày" · "Đến ngày"), each bound to its own host property.
    // note: one plain sentence above the options saying what the section goes by ("Theo ngày đăng — …").
    // depth (0–2): indents an option under its parent (a category tree); a child is a separate checkbox of the same group.
    // more: a long list shows its first choices and this button ("Xem thêm 7 chuyên mục"); the host's public method
    //       `call` (a fixed method name with Js::from() arguments) shows the rest.
    // divider: a thin rule above the option, set off from the ones before it (Thùng rác after the live statuses); the
    //          rule sits inside the option's own row, so no gap opens between two tap targets.
@endphp
@if ($section['note'] ?? null)
    <p class="m-0 px-4 pb-1 text-small text-text-muted [overflow-wrap:anywhere]">{{ $section['note'] }}</p>
@endif
@if ($section['search'] ?? null)
    <div class="px-4 pb-1 pt-1">
        <x-bs-admin::search :label="$section['search']['label']" :placeholder="$section['search']['placeholder'] ?? null"
                            wire:model.live.debounce.300ms="{{ $section['search']['model'] }}" />
    </div>
@endif
@foreach ($section['options'] as $option)
    <label wire:key="{{ $name }}-{{ $option['value'] }}" @class([
        'flex min-h-menu-row cursor-pointer items-center gap-2.5 py-1.5 pe-4 text-body text-text hover:bg-surface-hover has-checked:font-bold any-pointer-coarse:min-h-menu-row-touch',
        match (min(2, max(0, (int) ($option['depth'] ?? 0)))) { 1 => 'ps-8', 2 => 'ps-12', default => 'ps-4' },
        'border-t border-border' => $option['divider'] ?? false,
    ])>
        <input type="{{ ($section['multiple'] ?? false) ? 'checkbox' : 'radio' }}"
               name="{{ $name }}"
               value="{{ $option['value'] }}"
               wire:model.live="{{ $section['model'] }}"
               class="size-4.5 shrink-0 accent-primary-text">
        <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">{{ $option['label'] }}</span>
        @if (isset($option['count']))
            <span class="shrink-0 text-small font-normal text-text-muted">{{ is_int($option['count']) ? \Illuminate\Support\Number::format($option['count'], locale: app()->getLocale()) : $option['count'] }}</span>
        @endif
    </label>
@endforeach
@if ($section['more'] ?? null)
    <button type="button" aria-expanded="false" wire:click="{{ $section['more']['call'] }}"
            class="flex min-h-menu-row w-full cursor-pointer items-center gap-2.5 ps-4 pe-4 text-start text-body text-text hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
        <x-bs-admin::icon name="ri-arrow-down-s" class="size-ic shrink-0 text-primary-text" /><span class="min-w-0 font-semibold text-primary-text">{{ $section['more']['label'] }}</span>
    </button>
@endif
@if ($section['range'] ?? null)
    <div class="grid grid-cols-2 gap-2 px-4 pb-2 pt-1">
        @foreach (['from', 'to'] as $end)
            <label class="flex min-w-0 flex-col gap-1 text-small text-text-muted">
                {{ $section['range'][$end.'_label'] }}
                <input type="date" wire:model.live="{{ $section['range'][$end] }}"
                       class="field w-full min-w-0 rounded border border-border-input bg-surface px-2 text-text">
            </label>
        @endforeach
    </div>
@endif
