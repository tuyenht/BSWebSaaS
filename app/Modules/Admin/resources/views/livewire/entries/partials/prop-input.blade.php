{{-- One labelled input for a typed prop (§E7): text | textarea | url | int | image | enum (a choice
     from `options`, labelled entries.opt_{fieldKey}_{value}). A url the schema marks as a button's
     link draws the button-action control instead. $fieldLabel is what the member reads (PropLabel),
     $fieldKey the prop's own name (option labels); an enum of up to four choices with $segmented
     draws as buttons in a row (board 27), and $live sends the choice at once so the form redraws
     around it (a stats item's kind). $hint is a line under the field, in red with $hintWarn. --}}
@php
    $buttonView = $fieldType === 'url' ? (($buttons ?? [])[\Illuminate\Support\Str::after($model, 'blocks.')] ?? null) : null;
    $fieldKey ??= $fieldLabel;
    $hint ??= '';
    $hintId = $hint !== '' ? ($idp ?? '').'h-'.str_replace('.', '-', $model) : null;
    $describedBy = trim(implode(' ', array_filter([$describedBy ?? null, $hintId])));
    $wireModel = match ($live ?? false) { 'blur' => 'wire:model.blur', 'live', true => 'wire:model.live', default => 'wire:model' };
@endphp
@if ($buttonView !== null)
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
@else
<label class="flex min-w-0 flex-col gap-1.5 text-body font-medium text-text">{{ $fieldLabel }}
    @switch($fieldType)
        @case('textarea')
            <textarea {{ $wireModel }}="{{ $model }}" rows="3" class="block min-h-20 w-full rounded border border-border-input bg-surface px-3 py-2 font-normal text-text transition-colors focus:border-primary-text"@if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif></textarea>
            @break
        @case('int')
            <input type="number" inputmode="numeric" {{ $wireModel }}="{{ $model }}" class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"@if (is_int($min ?? null)) min="{{ $min }}"@endif @if (is_int($max ?? null)) max="{{ $max }}"@endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif>
            @break
        @case('enum')
            <select {{ $wireModel }}="{{ $model }}" class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"@if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif>
                @foreach (($options ?? []) as $option)
                    <option value="{{ $option }}">{{ __('entries.opt_'.$fieldKey.'_'.$option) }}</option>
                @endforeach
            </select>
            @break
        @case('url')
            <input type="url" {{ $wireModel }}="{{ $model }}" class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"@if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif>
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
            <input type="text" {{ $wireModel }}="{{ $model }}" class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text"@if (! empty($maxlength)) maxlength="{{ $maxlength }}"@endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}"@endif>
    @endswitch
    @if ($hintId)
        <span id="{{ $hintId }}" class="text-caption font-normal {{ ($hintWarn ?? false) ? 'font-semibold text-danger-text' : 'text-text-muted' }}">{{ $hint }}</span>
    @endif
</label>
@endif
