@php
    // «Gói & mức dùng»: the one-line card with a coloured edge that says what holds for this website, or
    // which block could not be read. $tone: info, warn or danger (the last two are announced at once).
    // $retry: «Tải lại» runs that method of the host. $href + $label: a link instead.
    $edge = ['info' => 'border-l-primary-text', 'warn' => 'border-l-warning-base', 'danger' => 'border-l-danger-base'][$tone];
    $ink = ['info' => 'text-primary-text', 'warn' => 'text-warning-text', 'danger' => 'text-danger-text'][$tone];
    $target = \Illuminate\Support\Str::before($retry ?? '', '(');
@endphp
<div data-pu-notice="{{ $key }}" @if ($tone === 'info') role="status" @else role="alert" @endif class="flex min-w-0 flex-wrap items-start gap-3 rounded-md border border-l-[3px] border-border {{ $edge }} bg-surface px-4 py-3.5 shadow-card">
    <x-bs-admin::icon :name="$icon" class="size-ic mt-px shrink-0 {{ $ink }}" />
    <div class="flex min-w-0 flex-[1_1_12.5rem] flex-col gap-1">
        <p class="m-0 text-body font-semibold text-text-strong">{{ $title }}</p>
        <p class="m-0 text-small text-text-muted">{{ $text }}</p>
    </div>
    @if ($retry ?? false)
        <x-bs-admin::button variant="outline" color="neutral" wire:click="{{ $retry }}" wire:loading.attr="disabled" wire:target="{{ $target }}">{{ __('admin.pu.reload') }}</x-bs-admin::button>
    @elseif (($href ?? '') !== '')
        <x-bs-admin::button variant="outline" color="neutral" :href="$href">{{ $label }}</x-bs-admin::button>
    @endif
</div>
