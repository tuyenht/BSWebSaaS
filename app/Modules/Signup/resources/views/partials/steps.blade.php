{{-- The step bar: steps before $current are done (a tick), $current is on. The trial path has three. --}}
@php
    $steps = [1 => __('signup.page.step.account'), 2 => __('signup.page.step.verify'), 3 => __('signup.page.step.website')];
@endphp
<ol class="su-stp" aria-label="{{ __('signup.page.step.of', ['step' => $current, 'total' => count($steps)]) }}">
    @foreach ($steps as $n => $label)
        @if ($n < $current)
            <li class="dn">@include('signup::partials.icon', ['name' => 'check']) {{ $label }}</li>
        @elseif ($n === $current)
            <li class="on" aria-current="step">{{ $n }}. {{ $label }}</li>
        @else
            <li>{{ $n }}. {{ $label }}</li>
        @endif
    @endforeach
</ol>
