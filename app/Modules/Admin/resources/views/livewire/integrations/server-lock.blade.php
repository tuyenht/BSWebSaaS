{{-- board c-integrations-panel, the box under «Thu thập phía máy chủ» on a plan without sending from the server: the reason the switch is locked and, while the platform invites upgrades, the way to a higher plan or whom to ask for it. $id is what the switch names in aria-describedby. --}}
<div id="{{ $id }}" data-server-lock class="mt-2.5 flex flex-wrap items-center gap-x-2.5 gap-y-2 rounded border border-border bg-surface-muted px-3 py-2 text-caption leading-normal text-text">
    <x-bs-admin::icon name="ri-lock" class="{{ $glyph }} shrink-0 text-text-muted" />
    <span class="min-w-0 flex-[1_1_170px] [overflow-wrap:anywhere]">
        {{ __('admin.int.server_locked') }}
        @if ($planAsk)
            <span data-server-ask>{{ __('admin.int.server_ask') }}</span>
        @endif
    </span>
    @if ($planOffer)
        <x-bs-admin::plan-lock icon="ri-vip-crown" :offer="true" />
    @endif
</div>
