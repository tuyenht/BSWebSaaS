{{--
    One axis of the «Giao diện» drawer as picture cards (the board's drawing): a radio group, each card a
    small admin page in that look, its caption below and a check badge when chosen. The cards are drawn
    from ONE template and their pictures are CSS (admin-look.css, [data-look]): the drawer sits on every
    admin page. Native radios: arrows move and choose, the group takes one Tab stop.

    $axis:        the adminTheme store's axis
    $options:     value => caption
    $labelledby:  id of the group's heading
--}}
@props(['axis', 'options', 'labelledby'])
@php
    $pairs = [];
    foreach ($options as $value => $label) {
        $pairs[] = [(string) $value, $label];
    }
    $current = $axis === 'scheme'
        ? "(\$store.adminTheme.schemeAuto ? 'auto' : \$store.adminTheme.state.scheme)"
        : "\$store.adminTheme.state.{$axis}";
@endphp
<div role="radiogroup" aria-labelledby="{{ $labelledby }}" {{ $attributes->merge(['class' => 'cz-cards']) }}>
    <template x-for="o in {{ \Illuminate\Support\Js::from($pairs) }}" :key="o[0]">
        <label class="cz-card">
            <input type="radio" name="ct-{{ $axis }}" :value="o[0]" class="sr-only" :checked="{{ $current }} === o[0]"
                   @change="$store.adminTheme.set('{{ $axis }}', o[0])">
            <span class="cz-th" :data-look="'{{ $axis }}:' + o[0]" aria-hidden="true"></span>
            <span class="cz-tick" aria-hidden="true"><x-bs-admin::icon name="ri-check" class="cz-ic-tick" /></span>
            <span class="cz-l" x-text="o[1]"></span>
        </label>
    </template>
</div>
