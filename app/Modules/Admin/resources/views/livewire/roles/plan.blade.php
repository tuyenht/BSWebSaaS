{{-- Board «Nhóm quyền»: the shared locked card, saying the roles members hold go on working; under it, for the website's owner, what can still be tidied up. --}}
@include('admin::livewire.plan', [
    'title' => __('admin.roles.title'),
    'upTitle' => __('admin.roles.screen_plan_up_title'),
    'upText' => __('admin.roles.plan_still'),
    'still' => __('admin.roles.plan_still'),
    'cleanUpList' => $cleanUp !== null ? 'admin::livewire.roles.clean-up' : null,
])
