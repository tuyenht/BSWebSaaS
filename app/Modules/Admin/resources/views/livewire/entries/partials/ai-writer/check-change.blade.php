{{-- One text of a fix: cut short on the line, whole behind it; $open: whole at once. The figures it brought are to be read again. --}}
@php
    $short = static fn (string $text): string => \Illuminate\Support\Str::limit(trim((string) preg_replace('/\s+/u', ' ', $text)), 60);
    $was = trim($change['was']) === '' ? __('entries.upgrade_ai.old_none') : $change['was'];
    $say = static fn (string $key, array $with = []): string => (string) __('entries.ai_check.'.$key, $with);
@endphp
<details class="group min-w-0 text-caption" wire:ignore.self @if ($open) open @endif>
    <summary class="flex cursor-pointer items-start gap-1.5 text-success-text"><x-bs-admin::icon name="ri-magic" class="mt-0.5 size-(--icon-sm) shrink-0" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ $say($change['stands'] ? 'changed_line' : 'offered_line', ['was' => $short($was), 'now' => $short($change['now'])]) }}</span></summary>
    <div class="mt-1.5 grid gap-2">
        <div class="min-w-0 rounded bg-surface-muted px-2.5 py-2 whitespace-pre-line text-text-muted [overflow-wrap:anywhere]"><span class="mb-0.5 block font-bold">{{ __('entries.upgrade_ai.old') }}</span>{{ $was }}</div>
        <div class="min-w-0 rounded bg-primary-soft px-2.5 py-2 whitespace-pre-line text-text-strong [overflow-wrap:anywhere]"><span class="mb-0.5 block font-bold text-primary-text">{{ __('entries.upgrade_ai.new') }}</span>{{ $change['now'] }}</div>
    </div>
</details>
@include('admin::livewire.entries.partials.ai-writer.figures', ['figures' => $change['to_read']])
@if ($change['lost'] !== [])
    <span data-aw-lost class="flex items-start gap-1.5 text-caption text-warning-text"><x-bs-admin::icon name="ri-information" class="mt-0.5 size-(--icon-sm) shrink-0" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ $say('lost', ['list' => implode(' · ', $change['lost'])]) }}</span></span>
@endif
