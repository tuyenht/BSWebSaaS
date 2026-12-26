@php
    // The two questions of a draft, at its own step and at its check. $fixing: a fix runs, so nothing is put in yet. They stand beside the panel, not in it: Escape closes the question only.
    $sm = 'size-(--icon-md) shrink-0';
    $fixing = ($busyFix ?? '') !== '';
    $goes = $active || $fixing;
    // after a stop only the part under way is still written
    $closing = match (true) { ($busyFix ?? '') === 'coming' => 'entries.ai_check.close_coming', $fixing => 'entries.ai_check.close_fixing', $active => 'entries.write_ai.close_writing', default => null };
    $names = array_map(static fn (string $part): string => (string) __('entries.write_ai.part_'.$part), $clash);
    $named = count($names) === 1 ? $names[0] : implode(', ', $names);
    $under = in_array('body', $clash, true);
    $answers = array_filter([
        'append' => $under ? ['ri-insert-row-bottom', 'append', true] : null,
        'replace' => ['ri-file-transfer-line', 'replace', ! $under],
        'skip' => ['ri-skip-forward-line', 'skip', false],
    ]);
    $choice = 'flex min-h-control w-full items-center gap-2.5 rounded-md border px-3 py-2 text-start hover:border-primary-text hover:bg-primary-soft disabled:opacity-60';
@endphp
<x-bs-admin::modal size="sm" compact alert describedby="aw-conflict-d" state="$wire.ask === 'conflict'" close="$wire.ask = ''" :close-label="__('admin.dismiss')"
                   :title="count($clash) > 1 ? __('entries.write_ai.conflict_many', ['n' => count($clash)]) : __('entries.write_ai.conflict_one', ['part' => $named])" data-aw-ask="conflict">
    <p id="aw-conflict-d" class="m-0 text-small text-text-muted">{{ __('entries.write_ai.conflict_text', ['parts' => mb_strtolower($named)]) }}</p>
    <p class="m-0 flex items-start gap-2 rounded-md bg-primary-soft px-3 py-2 text-caption text-primary-text"><x-bs-admin::icon name="ri-lightbulb" class="mt-0.5 size-(--icon-sm) shrink-0" /><span>{{ __($under ? 'entries.write_ai.conflict_hint_body' : 'entries.write_ai.conflict_hint_short') }}</span></p>
    <div class="flex flex-col gap-1.5">
        @foreach ($answers as $mode => [$icon, $word, $best])
            <button type="button" wire:key="aw-answer-{{ $mode }}" wire:click="resolve('{{ $mode }}', drawn())" wire:loading.attr="disabled" wire:target="resolve" @class([$choice, 'border-primary-text bg-primary-soft' => $best, 'border-border-input bg-surface' => ! $best])>
                <x-bs-admin::icon :name="$icon" :class="$sm.' text-primary-text'" />
                <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span class="flex flex-wrap items-center gap-x-2 text-small font-semibold text-text-strong">{{ __('entries.write_ai.conflict_'.$word) }}@if ($best)<span class="rounded-full bg-primary px-2 text-caption font-bold text-white">{{ __('entries.write_ai.conflict_best') }}</span>@endif</span>
                    <span class="text-caption text-text-muted">{{ __('entries.write_ai.conflict_'.$word.'_hint') }}</span>
                </span>
            </button>
        @endforeach
    </div>
    <x-slot:footer><x-bs-admin::button variant="ghost" color="neutral" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button></x-slot:footer>
</x-bs-admin::modal>
<x-bs-admin::modal size="sm" compact alert describedby="aw-close-d" state="$wire.ask === 'close'" close="$wire.ask = ''" :close-label="__('entries.write_ai.close_stay')"
                   :title="__($closing ?? 'entries.write_ai.close_title')" data-aw-ask="close">
    <p id="aw-close-d" class="m-0 text-small text-text-muted">{{ __($closing === null ? 'entries.write_ai.close_text' : $closing.'_text') }}</p>
    <div class="flex flex-col gap-1.5">
        @if (! $goes && $held !== [])
            <x-bs-admin::button class="w-full !justify-start" wire:click="insert('', true, drawn())" wire:loading.attr="disabled" wire:target="insert,shut,discard"><x-bs-admin::icon name="ri-arrow-left-down-line" :class="$sm" />{{ __('entries.write_ai.close_insert') }}</x-bs-admin::button>
        @endif
        <x-bs-admin::button :variant="$goes || $held === [] ? 'solid' : 'outline'" :color="$goes || $held === [] ? 'primary' : 'neutral'" class="w-full !justify-start" wire:click="shut" wire:loading.attr="disabled" wire:target="insert,shut,discard"><x-bs-admin::icon name="ri-draft" :class="$sm" />{{ __($fixing ? 'entries.ai_check.close_go_on' : ($goes ? 'entries.write_ai.close_go_on' : 'entries.write_ai.close_keep')) }}</x-bs-admin::button>
        <x-bs-admin::button variant="outline" color="danger" class="w-full !justify-start" wire:click="discard" wire:loading.attr="disabled" wire:target="insert,shut,discard"><x-bs-admin::icon name="ri-delete-bin" :class="$sm" />{{ __('entries.write_ai.close_drop') }}</x-bs-admin::button>
    </div>
    <x-slot:footer><x-bs-admin::button variant="ghost" color="neutral" x-on:click="hide()">{{ __('entries.write_ai.close_stay') }}</x-bs-admin::button></x-slot:footer>
</x-bs-admin::modal>
