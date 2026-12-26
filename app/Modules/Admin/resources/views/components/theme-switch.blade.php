{{--
    One axis of the «Giao diện» drawer with a few short values, side by side in one track: a radio group
    whose chosen value carries the brand fill. Native radios: arrows move and choose, the group takes one
    Tab stop. The axes that need a picture are cards (components/theme-option).

    $axis:        the adminTheme store's axis
    $options:     value => caption
    $labelledby:  id of the words that name the group
--}}
@props(['axis', 'options', 'labelledby'])
<div role="radiogroup" aria-labelledby="{{ $labelledby }}" {{ $attributes->merge(['class' => 'cz-switch']) }}>
    @foreach ($options as $value => $label)
        <label class="cz-val hit-area-row">
            <input type="radio" name="ct-{{ $axis }}" value="{{ $value }}" class="sr-only"
                   :checked="$store.adminTheme.state.{{ $axis }} === '{{ $value }}'" @change="$store.adminTheme.set('{{ $axis }}', '{{ $value }}')">
            <span>{{ $label }}</span>
        </label>
    @endforeach
</div>
