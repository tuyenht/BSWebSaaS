{{-- Board «Thành viên», the locked card, shared by the screens whose module the website's plan does not have.
     With the platform's upgrade invitation on, what the screen gives and «Xem gói nâng cấp» (to the support mailbox,
     as every plan lock asks for a higher plan today); off, the neutral line alone.
     $title = the screen's name (h1) · $upTitle, $upText = the card's words while the invitation is on · $still = what
     goes on working, said after the neutral line · $cleanUpList = the view drawn in the same card under them,
     for the website's owner alone (null = the card alone, and nothing of the screen was read). --}}
@php
    $upsell = app(\App\Modules\Admin\Support\UpgradeInvitation::class)->isOn();
    $below = $cleanUpList ?? null;
@endphp
<div class="flex flex-col gap-4">
    <x-bs-admin::screen-head :title="$title" :guide="false" />

    <div @class(['min-w-0', 'rounded-md border border-border bg-surface shadow-card' => $below !== null])>
        <x-bs-admin::state-card state="plan" align="start" :data-upsell="$upsell ? '1' : '0'" :title="$upsell ? $upTitle : $title"
            :class="$below !== null ? 'border-0! shadow-none!' : ''">
            <p>{{ $upsell ? $upText : trim(__('admin.members.inv_sc_plan_off').' '.($still ?? '')) }}</p>
            @if ($upsell)
                <x-slot:actions>
                    <x-bs-admin::plan-lock size="md" />
                </x-slot:actions>
            @endif
        </x-bs-admin::state-card>
        @if ($below !== null)
            @include($below)
        @endif
    </div>

    @if ($below !== null)
        @include($below.'-questions')
        <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq"
            :action="$toastReload ? 'reloadList' : null" :action-label="$toastReload ? __('admin.members.reload') : null" />
    @endif
</div>
