{{-- A product grid's hand-picked products (board 27), those the website hides while out of stock marked, and a
     search by name (ProductPicker). Takes $i, $block, $blocks, $spec and $idp from block-form. --}}
@php
    $plLocale = isset($this) && is_string($this->locale ?? null) && $this->locale !== '' ? $this->locale : app(\App\Modules\Tenancy\Context\SiteLocale::class)->default();
    $plPicker = app(\App\Modules\Admin\Support\Builder\ProductPicker::class);
    [$plProp, $plPrefix, $plClass, $plQuery, $plOpen, $plOpener, $plMove, $plRemove, $plAdd] = ['product_keys', 'pp', 'product-pick', 'productQuery', 'productOpen', 'openProductSearch', 'movePickedProduct', 'removePickedProduct', 'addPickedProduct'];
    $plKeys = array_values(is_array($block['props'][$plProp] ?? null) ? $block['props'][$plProp] : []);
    $plUpper = array_map(static fn ($key): string => is_string($key) ? strtoupper($key) : '', $plKeys);
    $plChosen = $plPicker->chosen($blocks, $plLocale);
    // a plan without products: the list is kept and said to be, and there is nothing to search
    $plPlan = $plPicker->shown() ? null : __('entries.pick_products_plan');
    $plMay = $plPicker->allowed() && $plPlan === null;
    $plMax = is_int($spec['max'] ?? null) ? $spec['max'] : \App\Modules\Theme\Components\SectionProps::PRODUCT_PICK_MAX;
    $plTyped = isset($this) && is_string($this->productQuery[$i] ?? null) ? $this->productQuery[$i] : '';
    $plSearch = $plMay && isset($this) && ($this->productOpen ?? null) === $i;
    $plResults = $plSearch ? $plPicker->results($plTyped, $plUpper, $plLocale) : [];
    $plText = ['none' => __('entries.pick_products_none'), 'add' => __('entries.pick_products_add'), 'removed' => __('entries.pick_products_removed'), 'hidden' => __('entries.pick_products_hidden'), 'gone' => __('entries.product_pick_gone'),
        'untranslated' => __('entries.product_pick_untranslated', ['lang' => \App\Modules\Admin\Support\Builder\CategoryPicker::languageName($plLocale)])];
@endphp
@include('admin::livewire.entries.partials.builder.pick-list')
