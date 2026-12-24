{{-- Board «Thành viên», the locked card, shared by the screens whose module the website's plan does not have:
     nothing of the screen was read. With the platform's upgrade invitation on, what the screen gives and «Xem gói
     nâng cấp» (to the support mailbox, as every plan lock asks for a higher plan today); off, the neutral line alone.
     $title = the screen's name (h1) · $upTitle, $upText = the card's words while the invitation is on. --}}
@php($upsell = app(\App\Modules\Admin\Support\UpgradeInvitation::class)->isOn())
<div class="flex flex-col gap-4">
    <x-bs-admin::screen-head :title="$title" :guide="false" />

    <x-bs-admin::state-card state="plan" align="start" :data-upsell="$upsell ? '1' : '0'" :title="$upsell ? $upTitle : $title">
        <p>{{ $upsell ? $upText : __('admin.members.inv_sc_plan_off') }}</p>
        @if ($upsell)
            <x-slot:actions>
                <x-bs-admin::plan-lock size="md" />
            </x-slot:actions>
        @endif
    </x-bs-admin::state-card>
</div>
