{{-- Board «Thành viên»: the shared no-permission screen, in the members screen's words. --}}
@include('admin::livewire.noperm', [
    'title' => __('admin.members.title'),
    'heading' => __('admin.members.noperm_title'),
    'text' => $role !== null ? __('admin.members.noperm_text', ['role' => $role]) : __('admin.members.noperm_text_plain'),
    'backIcon' => 'ri-home-4',
])
