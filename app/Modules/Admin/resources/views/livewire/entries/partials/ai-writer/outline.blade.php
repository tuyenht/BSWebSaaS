@php($sm = 'size-(--icon-sm) shrink-0')
<p class="m-0 flex items-start gap-2 rounded-md bg-info-soft px-3 py-2 text-caption text-info-text"><x-bs-admin::icon name="ri-list-check-2" :class="$sm.' mt-0.5'" /><span>{{ __('entries.write_ai.outline_help') }}</span></p>
@if (($draft['outline_to_read'] ?? []) !== [])
    <p data-aw-to-read class="m-0 flex items-start gap-2 rounded-md bg-warning-soft px-3 py-2 text-caption text-warning-text"><x-bs-admin::icon name="ri-information" :class="$sm.' mt-0.5'" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ __('entries.write_ai.to_read', ['list' => implode(' · ', array_unique(array_column($draft['outline_to_read'], 'words')))]) }}</span></p>
@endif
{{-- A field is sent when it is left (change): an edit costs nothing, and none waits for the main button. --}}
<ol class="m-0 flex list-none flex-col gap-2 p-0" x-on:ai-writer-row-added.window="$nextTick(() => document.getElementById('aw-h-' + $event.detail.key)?.focus())">
    @foreach ($cards as $key => $row)
        @php($wrong = ($problem['row'] ?? null) === $key ? $problem['text'] : '')
        @php($wrongAt = $wrong === '' ? '' : match ($problem['field']) { 'outline.question' => 'question', 'outline.points' => 'points', default => 'heading' })
        @php($name = $row->heading !== '' ? $row->heading : __('entries.write_ai.row_n', ['n' => $loop->iteration]))
        <li wire:key="aw-row-{{ $key }}" data-aw-row="{{ $key }}" @class(['rounded-lg border bg-surface', 'border-border' => $wrong === '', 'border-danger-text' => $wrong !== ''])>
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 px-2.5 py-2">
                <span class="w-5 shrink-0 text-caption font-bold tabular-nums text-text-muted">{{ $loop->iteration }}</span>
                <div class="min-w-0 flex-[1_1_12rem]"><x-bs-admin::input id="aw-h-{{ $key }}" class="font-semibold" wire:model="rows.{{ $key }}.heading" wire:change="keepOutline" :disabled="! $editable" :placeholder="__('entries.write_ai.row_ph')" :aria-label="__('entries.write_ai.row_heading', ['n' => $loop->iteration])" :aria-describedby="$wrongAt === 'heading' ? 'aw-e-'.$key : null" :aria-invalid="$wrongAt === 'heading' ? 'true' : null" /></div>
                @if ($row->extra !== null)<span title="{{ __('entries.write_ai.part_tip') }}" class="inline-flex items-center gap-1 rounded-full bg-success-soft px-2 text-caption font-semibold text-success-text"><x-bs-admin::icon name="ri-robot-2" :class="$sm" />{{ __('entries.write_ai.part_badge') }}</span>@endif
                <span title="{{ __('entries.write_ai.row_words') }}" class="whitespace-nowrap text-caption tabular-nums text-text-muted">{{ __('entries.write_ai.about_words', ['n' => \App\Modules\Admin\Support\Ai\AiSeoRun::number($row->words)]) }}</span>
                @if ($editable)
                    <span class="ms-auto flex gap-1">
                        <x-bs-admin::button variant="ghost" size="sm" icon wire:click="moveRow('{{ $key }}', -1)" :disabled="$loop->first" :title="__('entries.write_ai.row_up')" :aria-label="__('entries.write_ai.row_up').': '.$name"><x-bs-admin::icon name="ri-arrow-up-s" class="size-(--icon-md)" /></x-bs-admin::button>
                        <x-bs-admin::button variant="ghost" size="sm" icon wire:click="moveRow('{{ $key }}', 1)" :disabled="$loop->last" :title="__('entries.write_ai.row_down')" :aria-label="__('entries.write_ai.row_down').': '.$name"><x-bs-admin::icon name="ri-arrow-down-s" class="size-(--icon-md)" /></x-bs-admin::button>
                        <x-bs-admin::button variant="ghost" color="danger" size="sm" icon wire:click="removeRow('{{ $key }}')" :disabled="$loop->count === 1" :title="__($row->extra !== null ? 'entries.write_ai.part_drop' : 'entries.write_ai.row_drop')" :aria-label="__('entries.write_ai.row_drop').': '.$name"><x-bs-admin::icon name="ri-delete-bin" class="size-(--icon-sm)" /></x-bs-admin::button>
                    </span>
                @endif
            </div>
            @if ($wrong !== '')<x-bs-admin::field-error id="aw-e-{{ $key }}" class="px-2.5 pb-2">{{ $wrong }}</x-bs-admin::field-error>@endif
            @if ($row->isContent())
                <div class="flex items-center gap-2 px-2.5 pb-2 min-[600px]:ps-9">
                    <label for="aw-q-{{ $key }}" class="shrink-0 text-caption text-text-muted">{{ __('entries.write_ai.row_question') }}</label>
                    <div class="min-w-0 flex-1"><x-bs-admin::input id="aw-q-{{ $key }}" wire:model="rows.{{ $key }}.question" wire:change="keepOutline" :disabled="! $editable" :aria-describedby="$wrongAt === 'question' ? 'aw-e-'.$key : null" :aria-invalid="$wrongAt === 'question' ? 'true' : null" /></div>
                </div>
            @endif
            @if ($points[$key] !== [])
                <ul class="m-0 flex list-none flex-col gap-1.5 px-2.5 pb-2.5 min-[600px]:ps-9">
                    @foreach ($points[$key] as $i => $point)
                        <li wire:key="aw-p-{{ $key }}-{{ $i }}" class="flex items-center gap-1.5">
                            <div class="min-w-0 flex-1"><x-bs-admin::input wire:model="rows.{{ $key }}.points.{{ $i }}" wire:change="keepOutline" :disabled="! $editable" :aria-label="__('entries.write_ai.point_n', ['n' => $i + 1])" :aria-describedby="$wrongAt === 'points' ? 'aw-e-'.$key : null"
                                :aria-invalid="$wrongAt === 'points' && ($i >= \App\Modules\Shared\Ai\Writing\PostBriefLimits::POINTS || mb_strlen($point) > \App\Modules\Shared\Ai\Writing\PostBriefLimits::POINT) ? 'true' : null" /></div>
                            @if ($editable)<x-bs-admin::button variant="ghost" color="danger" size="sm" icon wire:click="removePoint('{{ $key }}', {{ $i }})" :title="__('entries.write_ai.point_drop')" :aria-label="__('entries.write_ai.point_drop').': '.($point !== '' ? $point : $i + 1)"><x-bs-admin::icon name="ri-close" class="size-(--icon-sm)" /></x-bs-admin::button>@endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </li>
    @endforeach
</ol>
@if ($editable && ! $full)
    <button type="button" wire:click="addRow" class="flex min-h-control w-full items-center justify-center gap-1.5 rounded-md border border-dashed border-border-input bg-surface-muted px-3 text-small font-medium text-text-muted hover:border-primary-text hover:text-primary-text"><x-bs-admin::icon name="ri-add" :class="$sm" />{{ __('entries.write_ai.row_add') }}</button>
@endif
