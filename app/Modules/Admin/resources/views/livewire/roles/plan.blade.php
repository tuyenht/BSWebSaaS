{{-- The members screen's locked card, naming the roles screen. --}}
@include('admin::livewire.plan', [
    'title' => __('admin.roles.title'),
    'upTitle' => __('admin.roles.screen_plan_up_title'),
    'upText' => __('admin.roles.plan_up_text'),
])
