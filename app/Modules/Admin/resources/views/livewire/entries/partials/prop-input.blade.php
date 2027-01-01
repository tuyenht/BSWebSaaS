{{-- One labelled input for a typed prop (§E7): text | textarea | url | int | image | enum (a choice
     from `options`, labelled entries.opt_{fieldKey}_{value}). A url the schema marks as a button's
     link draws the button-action control instead. $fieldLabel is what the member reads (PropLabel),
     $fieldKey the prop's own name (option labels); an enum of up to four choices with $segmented
     draws as buttons in a row (board 27), and $live sends the choice at once so the form redraws
     around it (a stats item's kind). In the builder's panel ($grouped) a picture is drawn as board 27
     draws it, and a phone number or an email address has its own keyboard and a plain message when it
     does not look right (told only: the field is not marked invalid, and what is saved and its check stay
     the same). $hint is a line under the field, in red with $hintWarn. A block's own top-level field
     (included from its form, so $block and $i are known) reads the wording of its kind (PropLabel), has
     a hint for an address that only some sites serve and, while empty, shows the words the page prints
     by default. In the panel a button with words of its own (`…_label` beside `…_url`) that has neither them
     nor a link draws its words only; what it does appears once it has either. A textarea grows with what is typed. --}}
@php
    $buttonView = $fieldType === 'url' ? (($buttons ?? [])[\Illuminate\Support\Str::after($model, 'blocks.')] ?? null) : null;
    $fieldKey ??= $fieldLabel;
    $hint ??= '';
    $placeholder = null;
    if (isset($block['type'], $i) && $model === "blocks.$i.props.$fieldKey") {
        $fieldLabel = \App\Modules\Admin\Support\Builder\PropLabel::for($fieldKey, $block['type']);
        if ($hint === '' && ($fieldKey === 'map_embed' || ($block['type'] === 'video' && $fieldKey === 'url'))) {
            $hint = __($fieldKey === 'url' ? 'entries.hint_video_url' : 'entries.hint_map_embed');
        }
        if ($fieldKey === 'map_embed') {
            // sent when the field is left: a whole code pasted becomes its address, one the page cannot show is told here
            $live = 'blur';
            $map = \App\Modules\Shared\Support\Cast::string(data_get($blocks ?? [], "$i.props.map_embed"));
            $hintWarn = trim($map) !== '' && \App\Modules\Theme\Components\MapLink::embed($map) !== trim($map);
            $hint = $hintWarn ? __('entries.pb.bad_map') : $hint;
        }
        if ($grouped ?? false) {
            $placeholder = \App\Modules\Admin\Support\Builder\FieldGroups::placeholder($block, $fieldKey, $fgLocale ?? app()->getLocale());
        }
    }
    $worded = $buttonView !== null && ($grouped ?? false) && preg_match('/_url\z/', $fieldKey) === 1;
    if ($worded) {
        $urlPath = \Illuminate\Support\Str::after($model, 'blocks.');
        $labelPath = preg_replace('/_url\z/', '_label', $urlPath);
        $filled = static fn (mixed $v): bool => is_scalar($v) && trim((string) $v) !== '';
        $linked = $filled(data_get($blocks, $labelPath)) || $filled(data_get($blocks, $urlPath))
            || array_filter(array_diff_key((array) data_get($blocks, $urlPath.'_do'), ['k' => 1, 'blank' => 1]), $filled) !== [];
    }
    $hintId = $hint !== '' ? ($idp ?? '').'h-'.str_replace('.', '-', $model) : null;
    $describedBy = trim(implode(' ', array_filter([$describedBy ?? null, $hintId])));
    $wireModel = match ($live ?? false) { 'blur' => 'wire:model.live.blur', 'live', true => 'wire:model.live', default => 'wire:model' };
@endphp
@if ($worded)
    <div wire:key="worded-{{ str_replace('.', '-', $urlPath) }}"
         x-show="[{{ \Illuminate\Support\Js::from('blocks.'.$labelPath) }}, {{ \Illuminate\Support\Js::from('blocks.'.$urlPath) }}].some((p) => String($wire.$get(p) ?? '').trim() !== '') || Object.entries($wire.$get({{ \Illuminate\Support\Js::from('blocks.'.$urlPath.'_do') }}) ?? {}).some(([k, v]) => k !== 'k' && k !== 'blank' && String(v ?? '').trim() !== '')"@unless ($linked) style="display: none"@endunless>
        @include('admin::livewire.entries.partials.button-action', ['button' => $buttonView])
    </div>
@elseif ($buttonView !== null)
    {{-- A block button: what it does when pressed (kind + its value), not a bare address. --}}
    @include('admin::livewire.entries.partials.button-action', ['button' => $buttonView])
@elseif ($fieldType === 'enum' && ($segmented ?? false) && count($options ?? []) <= 4)
    <fieldset class="m-0 min-w-0 border-0 p-0"@if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif>
        <legend class="mb-1.5 p-0 text-body font-medium text-text">{{ $fieldLabel }}</legend>
        <div class="flex flex-wrap gap-1 rounded-md bg-surface-muted p-1">
            @foreach (($options ?? []) as $option)
                <label class="flex min-h-11 min-w-0 flex-1 cursor-pointer items-center justify-center rounded px-2 text-center text-body leading-tight text-text-muted has-checked:bg-surface has-checked:font-semibold has-checked:text-primary-text has-checked:shadow-sm has-focus-visible:outline-2 has-focus-visible:outline-primary-text">
                    <input type="radio" class="sr-only" value="{{ $option }}" {{ $wireModel }}="{{ $model }}">
                    {{ __('entries.opt_'.$fieldKey.'_'.$option) }}
                </label>
            @endforeach
        </div>
    </fieldset>
    @if ($hintId)
        <p id="{{ $hintId }}" class="m-0 -mt-2 text-caption {{ ($hintWarn ?? false) ? 'font-semibold text-danger-text' : 'text-text-muted' }}">{{ $hint }}</p>
    @endif
@elseif ($fieldType === 'image' && ($grouped ?? false))
    @php
        $imagePath = \Illuminate\Support\Str::after($model, 'blocks.');
        $picId = ($idp ?? '').'pic-'.str_replace('.', '-', $imagePath);
        $picUrl = is_int($value ?? null) ? (($imageUrls ?? [])[$value] ?? null) : null;
    @endphp
    <div class="pb-pic" role="group" aria-labelledby="{{ $picId }}" data-picker-home wire:key="{{ $picId }}">
        <span class="text-body font-medium text-text" id="{{ $picId }}">{{ $fieldLabel }}</span>
        @if ($picUrl)
            <img src="{{ $picUrl }}" alt="" class="pb-pic__v">
        @else
            <span class="pb-pic__v pb-pic__v--none"><x-bs-admin::icon name="ri-image" class="size-6" />{{ __('entries.grp.no_image') }}</span>
        @endif
        <div class="block-look__actions">
            <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:island="mediaPicker" wire:click="openBlockImagePicker({{ \Illuminate\Support\Js::from($imagePath) }})">
                <x-bs-admin::icon name="{{ empty($value) ? 'ri-image-add' : 'ri-image-edit' }}" class="size-4" />{{ empty($value) ? __('entries.image_pick') : __('entries.look_image_change') }}
            </x-bs-admin::button>
            @if (! empty($value))
                <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="clearBlockImage({{ \Illuminate\Support\Js::from($imagePath) }})">
                    <x-bs-admin::icon name="ri-close" class="size-4" />{{ __('entries.look_image_remove') }}
                </x-bs-admin::button>
            @endif
        </div>
        {{-- an about block says this in its picture's box, under the field --}}
        @if (! empty($value) && ($block['type'] ?? null) !== 'about' && ! str_contains(\Illuminate\Support\Str::after($imagePath, '.props.'), '.'))
            <p class="m-0 text-caption text-text-muted">{{ __('entries.pb.pic_alt') }}</p>
        @endif
    </div>
@elseif ($fieldType === 'url' && ($grouped ?? false) && in_array($fieldKey, ['phone', 'email'], true))
    @php $reachId = ($idp ?? '').'e-'.str_replace('.', '-', $model); @endphp
    <div class="flex min-w-0 flex-col gap-1.5" wire:key="{{ $reachId }}" x-data="reach({{ \Illuminate\Support\Js::from($fieldKey) }}, {{ \Illuminate\Support\Js::from($model) }})" x-effect="shown()">
        <label class="flex min-w-0 flex-col gap-1.5 text-body font-medium text-text">{{ $fieldLabel }}
            <input type="{{ $fieldKey === 'phone' ? 'tel' : 'email' }}" inputmode="{{ $fieldKey === 'phone' ? 'tel' : 'email' }}" autocomplete="off" {{ $wireModel }}="{{ $model }}" class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"
                   x-on:blur="told($el.value)" x-on:input="typed($el.value)" x-bind:aria-describedby="bad ? {{ \Illuminate\Support\Js::from($reachId) }} : null">
        </label>
        <p class="m-0 text-caption font-semibold text-danger-text" id="{{ $reachId }}" x-show="bad" style="display: none">{{ __('entries.pb.bad_'.$fieldKey) }}</p>
    </div>
@else
<label class="flex min-w-0 flex-col gap-1.5 text-body font-medium text-text">{{ $fieldLabel }}
    @switch($fieldType)
        @case('textarea')
            <textarea {{ $wireModel }}="{{ $model }}" rows="3" class="block max-h-[40vh] min-h-[calc(3lh+1rem+2px)] [field-sizing:content] w-full rounded border border-border-input bg-surface px-3 py-2 font-normal text-text transition-colors focus:border-primary-text"@if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif></textarea>
            @break
        @case('int')
            <input type="number" inputmode="numeric" {{ $wireModel }}="{{ $model }}"@if ($placeholder !== null) placeholder="{{ $placeholder }}"@endif class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"@if (is_int($min ?? null)) min="{{ $min }}"@endif @if (is_int($max ?? null)) max="{{ $max }}"@endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif>
            @break
        @case('enum')
            <select {{ $wireModel }}="{{ $model }}" class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"@if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif>
                @foreach (($options ?? []) as $option)
                    <option value="{{ $option }}">{{ __('entries.opt_'.$fieldKey.'_'.$option) }}</option>
                @endforeach
            </select>
            @break
        @case('url')
            <input type="url" {{ $wireModel }}="{{ $model }}"@if ($placeholder !== null) placeholder="{{ $placeholder }}"@endif class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"@if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif @if ($hintWarn ?? false) aria-invalid="true"@endif>
            @break
        @case('image')
            @php $imagePath = \Illuminate\Support\Str::after($model, 'blocks.'); @endphp
            <span class="image-prop flex flex-wrap items-center gap-2 font-normal" data-picker-home>
                @if (is_int($value ?? null) && ! empty(($imageUrls ?? [])[$value]))
                    <img src="{{ $imageUrls[$value] }}" alt="" class="image-prop__preview" style="max-width:160px;height:auto;display:block">
                @endif
                <button type="button" wire:island="mediaPicker" wire:click="openBlockImagePicker({{ \Illuminate\Support\Js::from($imagePath) }})">{{ __('entries.image_pick') }}</button>
                @if (! empty($value))
                    <button type="button" wire:click="clearBlockImage({{ \Illuminate\Support\Js::from($imagePath) }})">{{ __('entries.image_clear') }}</button>
                @endif
            </span>
            @break
        @default
            <input type="text" {{ $wireModel }}="{{ $model }}"@if ($placeholder !== null) placeholder="{{ $placeholder }}"@endif class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"@if (! empty($maxlength)) maxlength="{{ $maxlength }}"@endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif>
    @endswitch
    @if ($hintId)
        <span id="{{ $hintId }}" class="text-caption font-normal {{ ($hintWarn ?? false) ? 'font-semibold text-danger-text' : 'text-text-muted' }}">{{ $hint }}</span>
    @endif
</label>
@endif
