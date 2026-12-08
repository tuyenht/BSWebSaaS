{{-- Board «Biểu mẫu»: the shared no-permission screen. A member whose role cannot change forms: no form is
     read for them; one who may see the leads is pointed to them. --}}
@include('admin::livewire.noperm', [
    'title' => __('form_builder.title'),
    'heading' => __('form_builder.noperm_title'),
    'icon' => 'ri-shield-keyhole',
    'text' => implode(' ', array_filter([
        $role !== null ? __('form_builder.noperm_text', ['role' => $role]) : __('form_builder.noperm_text_plain'),
        $manageRoles !== [] ? __('form_builder.noperm_who', ['roles' => implode(', ', $manageRoles)]) : null,
    ])),
    'more' => $canView ? __('form_builder.noperm_view') : null,
    'open' => $canView ? ['url' => route('admin.forms.index'), 'icon' => 'ri-mail', 'label' => __('form_builder.open_contacts')] : null,
    'backIcon' => 'ri-home-4',
])
