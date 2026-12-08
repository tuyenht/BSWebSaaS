{{-- Board «Khách liên hệ»: the shared no-permission screen. A member whose role cannot see leads: no lead,
     name or phone number is read for them. --}}
@include('admin::livewire.noperm', [
    'title' => __('leads.title'),
    'heading' => __('leads.noperm_title'),
    'text' => implode(' ', array_filter([
        $role !== null ? __('leads.noperm_text', ['role' => $role]) : __('leads.noperm_text_plain'),
        $viewRoles !== [] ? __('leads.noperm_who', ['roles' => implode(', ', $viewRoles)]) : null,
        __('leads.noperm_ask'),
    ])),
    'backIcon' => 'ri-home-4',
])
