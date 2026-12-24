{{-- Board «Thành viên»: the shared locked card, in the members screen's words; under it, for the website's owner, what can still be tidied up. --}}
@include('admin::livewire.plan', [
    'title' => __('admin.members.title'),
    'upTitle' => __('admin.members.plan_up_title'),
    'upText' => __('admin.members.plan_up_text'),
    'cleanUpList' => $cleanUp !== null ? 'admin::livewire.users.clean-up' : null,
])
