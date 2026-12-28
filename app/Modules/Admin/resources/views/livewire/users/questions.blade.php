{{-- Withdraw an invitation? Remove a member? The same two questions on the members screen and in the clean-up list under its locked card ($offPlan: nobody can be invited back there, and the words say so). --}}
@php $offPlan ??= false; @endphp
@if ($revoking !== null)
    <x-bs-admin::confirm-dialog model="revokeOpen" :title="__('admin.members.rv_title', ['email' => $revoking->email])" icon="ri-mail-close" danger
        :ok="__('admin.members.rv_ok')" :cancel-label="__('admin.members.rv_keep')" confirm="confirmRevoke" cancel="cancelRevoke">
        <x-bs-admin::confirm-line icon="ri-link-unlink">{{ __($offPlan ? 'admin.members.rv_body_off' : 'admin.members.rv_body') }}</x-bs-admin::confirm-line>
    </x-bs-admin::confirm-dialog>
@endif

@if ($removeMember !== null)
    <x-bs-admin::confirm-dialog model="confirmOpen" :title="__('admin.members.rm_title', ['name' => $removeMember->name])" icon="ri-user-unfollow" danger
        :ok="__('admin.members.rm_ok')" confirm="confirmRemove" cancel="cancelRemove">
        <x-bs-admin::confirm-line icon="ri-login-box">{{ __('admin.members.rm_l1', ['name' => \Illuminate\Support\Str::afterLast(trim($removeMember->name), ' ')]) }}</x-bs-admin::confirm-line>
        <x-bs-admin::confirm-line icon="ri-article">{{ __('admin.members.rm_l2') }}</x-bs-admin::confirm-line>
        <x-bs-admin::confirm-line icon="ri-delete-bin">{{ __($offPlan ? 'admin.members.rm_l3_off' : 'admin.members.rm_l3') }}</x-bs-admin::confirm-line>
    </x-bs-admin::confirm-dialog>
@endif
