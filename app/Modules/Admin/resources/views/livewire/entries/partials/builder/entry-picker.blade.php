{{-- An article grid's hand-picked posts (board 27) and a search by title (EntryPicker). Takes $i, $block, $blocks, $spec and $idp from block-form. --}}
@php
    $plLocale = isset($this) && is_string($this->locale ?? null) && $this->locale !== '' ? $this->locale : app(\App\Modules\Tenancy\Context\SiteLocale::class)->default();
    $plPicker = app(\App\Modules\Admin\Support\Builder\EntryPicker::class);
    [$plProp, $plPrefix, $plClass, $plQuery, $plOpen, $plOpener, $plMove, $plRemove, $plAdd] = ['entry_keys', 'ep', 'entry-pick', 'entryQuery', 'entryOpen', 'openEntrySearch', 'movePickedEntry', 'removePickedEntry', 'addPickedEntry'];
    $plKeys = array_values(is_array($block['props'][$plProp] ?? null) ? $block['props'][$plProp] : []);
    $plUpper = array_map(static fn ($key): string => is_string($key) ? strtoupper($key) : '', $plKeys);
    $plChosen = $plPicker->chosen($blocks, $plLocale);
    $plMay = $plPicker->allowed();
    $plMax = is_int($spec['max'] ?? null) ? $spec['max'] : \App\Modules\Theme\Components\SectionProps::ENTRY_PICK_MAX;
    $plTyped = isset($this) && is_string($this->entryQuery[$i] ?? null) ? $this->entryQuery[$i] : '';
    $plSearch = $plMay && isset($this) && ($this->entryOpen ?? null) === $i;
    $plResults = $plSearch ? $plPicker->results($plTyped, $plUpper, $plLocale) : [];
    $plText = ['none' => __('entries.pick_posts_none'), 'add' => __('entries.pick_posts_add'), 'removed' => __('entries.pick_posts_removed'), 'hidden' => __('entries.pick_posts_hidden'), 'gone' => __('entries.post_pick_gone'), 'off' => __('entries.post_pick_off'),
        'untranslated' => __('entries.post_pick_untranslated', ['lang' => \App\Modules\Admin\Support\Builder\CategoryPicker::languageName($plLocale)])];
@endphp
@include('admin::livewire.entries.partials.builder.pick-list')
