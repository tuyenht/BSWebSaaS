{{-- A grid block's category (board 27): chosen from the site's categories of the block's kind
     (CategoryPicker), written as the category's key; never a typed slug or key. Named in the language
     being edited (the screen's `locale`); a category with no name there reads its main-language name
     and says so, and an article grid says under the field that visitors of that language see an empty
     list («catWarn»). A key that names none of the listed categories shows as gone. Takes $i, $block
     and $idp from block-form. --}}
@php
    $pickType = $block['type'];
    $pickLocale = isset($this) && is_string($this->locale ?? null) && $this->locale !== '' ? $this->locale : app(\App\Modules\Tenancy\Context\SiteLocale::class)->default();
    $pickOptions = app(\App\Modules\Admin\Support\Builder\CategoryPicker::class)->options($pickType, $pickLocale);
    $pickValue = $block['props']['taxonomy_key'] ?? '';
    $pickChosen = \App\Modules\Admin\Support\Builder\CategoryPicker::chosen($pickOptions, $pickValue);
    $pickGone = is_string($pickValue) && $pickValue !== '' && $pickChosen === null;
    $pickWarn = $pickType === \App\Modules\Cms\Support\GridCategoryKey::TYPE && $pickChosen !== null && ! $pickChosen['named'];
    // a product list speaks of product categories, an article list of article ones
    $pickSay = $pickType === \App\Modules\Cms\Support\GridCategoryKey::TYPE ? 'entries.cat_pick_' : 'entries.cat_pick_product_';
    $pickHintId = ($idp ?? '').'cat-'.$i;
    $pickLang = \App\Modules\Admin\Support\Builder\CategoryPicker::languageName($pickLocale);
    // board 27: an article grid in the builder says what it shows, above the category it speaks of
    $pickSource = ($grouped ?? false) && $pickType === \App\Modules\Cms\Support\GridCategoryKey::TYPE ? $pickHintId.'-source' : null;
    $pickDescribed = implode(' ', array_filter([$pickSource, $pickWarn || $pickGone || $pickOptions === [] ? $pickHintId : null]));
@endphp
<label class="flex min-w-0 flex-col gap-1.5 text-body font-medium text-text">{{ \App\Modules\Admin\Support\Builder\PropLabel::for($pickType === \App\Modules\Cms\Support\GridCategoryKey::TYPE ? 'taxonomy_slug' : 'taxonomy_key') }}
    @if ($pickSource !== null)
        <span id="{{ $pickSource }}" class="text-caption font-normal text-text-muted">{{ __('entries.pb.src_hint_posts') }}</span>
    @endif
    <select wire:model.live="blocks.{{ $i }}.props.taxonomy_key" class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"@if ($pickDescribed !== '') aria-describedby="{{ $pickDescribed }}"@endif>
        <option value="">{{ __($pickSay.'none') }}</option>
        @if ($pickGone)
            <option value="{{ $pickValue }}">{{ __($pickSay.'gone') }}</option>
        @endif
        @foreach ($pickOptions as $pickOption)
            <option value="{{ $pickOption['key'] }}">{{ $pickOption['label'] }}</option>
        @endforeach
    </select>
    @if ($pickOptions === [])
        <span id="{{ $pickHintId }}" class="text-caption font-normal text-text-muted">{{ __($pickSay.'empty') }}</span>
    @elseif ($pickGone)
        <span id="{{ $pickHintId }}" class="text-caption font-semibold text-danger-text">{{ __($pickSay.'gone_hint') }}</span>
    @elseif ($pickWarn)
        <span id="{{ $pickHintId }}" class="text-caption font-semibold text-danger-text">{{ __('entries.cat_pick_warn', ['lang' => $pickLang]) }}</span>
    @endif
</label>
