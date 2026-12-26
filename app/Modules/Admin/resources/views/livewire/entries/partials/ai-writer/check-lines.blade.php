{{-- «Bảng kiểm & tự chỉnh» beside the finished draft: how many places are to be put right, all at once or one by one. --}}
@php
    use App\Modules\Admin\Support\Ai\AiSeoRun;

    $sm = 'size-(--icon-sm) shrink-0';
    $t = static fn (string $key, array $with = []): string => (string) __('entries.ai_check.'.$key, $with);
    $bad = count(array_filter($check['lines'], static fn (array $line): bool => in_array($line['state'], ['low', 'fixed_low'], true)));
    $fixes = count($check['all_lines']['keys']);
    $tone = ['ok' => ['ri-checkbox-circle-fill', 'text-success-text'], 'low' => ['ri-error-warning', 'text-warning-text']];
@endphp
@include('admin::livewire.entries.partials.ai-writer.check-run')
@if ($check['lines'] !== [])
    <section data-aw-lines data-aw-keep tabindex="-1" aria-labelledby="aw-l-lines" class="overflow-hidden rounded-lg border border-border bg-surface">
        <div class="flex items-center gap-2.5 border-b border-border px-3 py-2.5">
            <span aria-hidden="true" title="{{ $t($bad > 0 ? 'lines_count_tip' : 'lines_clean') }}" @class(['flex size-[calc(2.375rem+var(--user-text-boost))] shrink-0 items-center justify-center rounded-full text-small font-bold', 'bg-warning-soft text-warning-text' => $bad > 0, 'bg-success-soft text-success-text' => $bad === 0])>@if ($bad > 0){{ $bad }}@else<x-bs-admin::icon name="ri-check" :class="$sm" />@endif</span>
            <div class="flex min-w-0 flex-col">
                <h3 id="aw-l-lines" class="m-0 text-small font-semibold text-text-strong">{{ $t('lines_title') }}</h3>
                <span class="text-caption text-text-muted">{{ $bad > 0 ? trans_choice('entries.ai_check.lines_bad', $bad, ['n' => $bad]) : $t('lines_none') }}</span>
            </div>
        </div>
        <div class="flex flex-col gap-1.5 border-b border-border px-3 py-2.5">
            @if ($fixes > 0)
                <x-bs-admin::button variant="soft" size="sm" class="w-full !whitespace-normal" wire:click="fix('all_lines', drawnCheck())" wire:loading.attr="disabled" wire:target="fix,tidy,undoFix,useFix" :disabled="$busyFix !== ''" data-aw-fix="all_lines"><x-bs-admin::icon name="ri-sparkling-2" :class="$sm" /><span>{{ trans_choice('entries.ai_check.all_lines', $fixes, ['n' => $fixes, 'price' => AiSeoRun::number($check['all_lines']['most'])]) }}</span></x-bs-admin::button>
            @else
                <p class="m-0 text-center text-caption font-semibold text-text-muted">{{ $t($bad > 0 ? 'all_lines_by_hand' : 'all_lines_none') }}</p>
            @endif
            @if ($endsRun && $busyFix === '')<p class="m-0 text-caption text-text-muted">{{ $t('undo_ends') }}</p>@endif
        </div>
        <ul class="m-0 flex list-none flex-col divide-y divide-border p-0">
            @foreach ($check['lines'] as $one)
                @php([$glyph, $ink] = match ($one['state']) { 'ok', 'fixed' => $tone['ok'], 'low', 'fixed_low' => $tone['low'], default => ['ri-information', 'text-text-muted'] })
                <li wire:key="aw-line-{{ $one['key'] }}" data-aw-keep tabindex="-1" data-aw-line="{{ $one['key'] }}" data-aw-is="{{ $one['state'] }}" class="flex items-start gap-2 px-3 py-2.5">
                    <x-bs-admin::icon :name="$glyph" :class="$sm.' mt-0.5 '.$ink" />
                    <div class="flex min-w-0 flex-1 flex-col gap-1 [overflow-wrap:anywhere]">
                        <span class="text-caption text-text"><span class="sr-only">{{ $one['label'] }}: </span>{{ $one['said'] }}</span>
                        @include('admin::livewire.entries.partials.ai-writer.check-act')
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@endif
