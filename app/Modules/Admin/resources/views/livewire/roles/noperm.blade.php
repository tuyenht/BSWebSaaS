{{-- Board «Nhóm quyền»: the shared no-permission screen, in the roles screen's words. --}}
@include('admin::livewire.noperm', [
    'title' => __('admin.roles.title'),
    'heading' => __('admin.roles.noperm_title'),
    'text' => $myRole !== null ? __('admin.roles.noperm_text', ['role' => $myRole]) : __('admin.roles.noperm_text_plain'),
    'backIcon' => 'ri-home-4',
])
