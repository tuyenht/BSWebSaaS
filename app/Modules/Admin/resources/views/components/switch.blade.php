@props([
    'checked' => null,
    'disabled' => false,
    'row' => false,
])
@php
    // The admin's on/off switch: the bare track (`.switch`, 44 x 24 with a 44 touch area) or, with
    // `row`, the whole row as the control (`.switch-row`: track, then the slot's words). The name,
    // the state words and the reason for a lock belong to the screen.
    // `checked` draws aria-checked. A screen whose state lives only in Alpine leaves it out and binds
    // `::aria-checked` (or x-bind:aria-checked), and nothing static is printed over the binding.
    // `disabled` locks the control: it says so to a screen reader and sends no click.
    $bound = $attributes->has(':aria-checked') || $attributes->has('x-bind:aria-checked');
    $state = new \Illuminate\View\ComponentAttributeBag([
        'aria-checked' => $checked === null && $bound ? null : ($checked ? 'true' : 'false'),
        'disabled' => (bool) $disabled,
        'aria-disabled' => $disabled ? 'true' : null,
    ]);
    $rest = $attributes->except(['id', 'class']);
    if ($disabled) {
        $rest = $rest->whereDoesntStartWith('wire:click');
    }
@endphp
<button type="button" {{ $attributes->only('id') }} {{ $attributes->only('class')->merge(['class' => $row ? 'switch-row' : 'switch hit-area']) }} role="switch" {{ $state }} {{ $rest }}>{{ $row ? $slot : '' }}</button>
