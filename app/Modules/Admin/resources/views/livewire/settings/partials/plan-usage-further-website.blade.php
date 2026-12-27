{{-- On a paid plan, under the limits: a further website has a plan of its own, so this row counts nothing. --}}
<li class="{{ $row }}" data-pu-further="{{ $furtherWebsite }}">
    <x-bs-admin::icon name="ri-global" :class="$glyph.' text-text-muted'" />
    <span class="flex min-w-0 flex-[1_1_12.5rem] flex-col">
        <span class="font-semibold text-text-strong">{{ __('admin.pu.further') }}</span>
        <span class="text-small text-text-muted">{{ __('admin.nw.lead') }}</span>
    </span>
    @if ($furtherWebsite === 'order')
        @include('admin::livewire.settings.partials.plan-usage-new-website')
    @else
        <span class="min-w-0 flex-[1_1_13.75rem] text-small text-text-muted">{{ __('admin.nw.gate_text_nobody') }}</span>
    @endif
</li>
