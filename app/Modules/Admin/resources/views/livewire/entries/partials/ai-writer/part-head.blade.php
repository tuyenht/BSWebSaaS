{{-- The head of one part of the draft: whether it goes into the post with the rest, its name, and its own button. --}}
@php
    $can = in_array($part, $held, true);
    $in = in_array($part, $inserted, true);
    $name = __('entries.write_ai.part_'.$part);
@endphp
<div class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-border bg-surface-muted px-3 py-2">
    <span class="hit-area relative flex min-h-6 items-center">
        <input id="aw-pick-{{ $part }}" type="checkbox" value="{{ $part }}" wire:model="pick" @disabled(! $can) aria-label="{{ __('entries.write_ai.pick_part', ['part' => $name]) }}" class="size-4.5 shrink-0 accent-primary-text">
    </span>
    <h3 id="aw-l-{{ $part }}" class="m-0 text-small font-semibold text-text-strong"><label for="aw-pick-{{ $part }}" class="cursor-pointer">{{ $name }}</label></h3>
    @if ($aside !== '')<span class="text-caption text-text-muted">{{ $aside }}</span>@endif
    @if ($can && ! $active)
        <x-bs-admin::button variant="outline" color="neutral" size="sm" class="ms-auto" wire:click="insert('{{ $part }}')" wire:loading.attr="disabled" wire:target="insert,resolve" :title="__('entries.write_ai.insert_tip', ['part' => $name])">
            @if ($in)<x-bs-admin::icon name="ri-check" class="size-(--icon-sm) shrink-0 text-success-text" />@endif{{ __($in ? 'entries.write_ai.insert_again' : 'entries.write_ai.insert_one') }}<span class="sr-only">: {{ $name }}</span>
        </x-bs-admin::button>
    @endif
</div>
