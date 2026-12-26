{{-- One criterion: its score, what it means, what was found. The score is said in words too, never by its colour alone. --}}
@php
    $score = $one['score'];
    $least = $check['least'];
    $pill = match (true) {
        $score === null => 'bg-surface-hover text-text-muted',
        $score >= $least => 'bg-success-soft text-success-text',
        $score <= 7 => 'bg-danger-soft text-danger-text',
        default => 'bg-warning-soft text-warning-text',
    };
    $told = match (true) {
        $score === null => __('entries.ai_check.score_none'),
        $score >= $least => __('entries.ai_check.score_ok', ['score' => $score]),
        default => __('entries.ai_check.score_low', ['score' => $score, 'least' => $least]),
    };
@endphp
<li wire:key="aw-criterion-{{ $one['key'] }}" data-aw-keep tabindex="-1" data-aw-criterion="{{ $one['key'] }}" data-aw-is="{{ $one['state'] }}" class="flex items-start gap-2.5 px-3 py-3">
    <span class="inline-flex min-h-6.5 min-w-15 shrink-0 items-center justify-center rounded-full px-2 text-caption font-bold tabular-nums {{ $pill }}"><span aria-hidden="true">{{ $score === null ? ($one['state'] === 'looking' ? '…' : '—') : $score.'/10' }}</span><span class="sr-only">{{ $told }}</span></span>
    <div class="flex min-w-0 flex-1 flex-col gap-1 [overflow-wrap:anywhere]">
        <div class="flex flex-wrap items-baseline gap-x-2"><h4 class="m-0 text-small font-semibold text-text-strong">{{ $one['label'] }}</h4><span class="text-caption text-text-muted">{{ $one['term'] }}</span></div>
        <p class="m-0 text-caption text-text-muted">{{ $one['said'] }}</p>
        @include('admin::livewire.entries.partials.ai-writer.check-act')
    </div>
</li>
