{{-- Board «Thành viên», the locked card: the website's plan has no members module, and nothing of a member, a role
     or an invitation was read. With the platform's upgrade invitation on, what the screen gives and «Xem gói nâng cấp»
     (to the support mailbox, as every plan lock asks for a higher plan today); off, the neutral line alone. --}}
@php($upsell = app(\App\Modules\Admin\Support\UpgradeInvitation::class)->isOn())
<div class="flex flex-col gap-4">
    <x-bs-admin::screen-head :title="__('admin.members.title')" :guide="false" />

    <x-bs-admin::state-card state="plan" align="start" :data-upsell="$upsell ? '1' : '0'" :title="$upsell ? __('admin.members.plan_up_title') : __('admin.members.title')">
        <p>{{ $upsell ? __('admin.members.plan_up_text') : __('admin.members.inv_sc_plan_off') }}</p>
        @if ($upsell)
            <x-slot:actions>
                <x-bs-admin::plan-lock size="md" />
            </x-slot:actions>
        @endif
    </x-bs-admin::state-card>
</div>
