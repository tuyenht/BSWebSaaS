{{-- Board «Sản phẩm»: the shared no-permission screen, in the product list's words. --}}
@include('admin::livewire.noperm', [
    'title' => __('catalog.title'),
    'heading' => __('catalog.noperm_title'),
    'text' => $role !== null ? __('catalog.noperm_text', ['role' => $role]) : __('catalog.noperm_text_plain'),
    'backIcon' => 'ri-home-4',
])
