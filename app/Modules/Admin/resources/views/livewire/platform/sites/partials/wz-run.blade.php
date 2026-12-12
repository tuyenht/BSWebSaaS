{{-- The run's lines (board 04 .wn-prog): each step done, running, stopped at or waiting, its state read out too.
     $live: drawn while «Tạo website» works (the first line running, the others waiting). --}}
@php
    $states = [
        'ok' => ['ri-checkbox-circle', 'text-success-text', __('admin.psites.wz_run_ok')],
        'run' => ['ri-loader-4', 'text-info-text', __('admin.psites.wz_run_run')],
        'err' => ['ri-close-circle', 'text-danger-text', __('admin.psites.wz_run_err')],
        'wait' => ['ri-checkbox-blank-circle', '', __('admin.psites.wz_run_wait')],
    ];
@endphp
<ol class="m-0 flex list-none flex-col p-0" aria-live="polite">
    @foreach ($runSteps as $i => $s)
        @php $state = $live ? ($i === 0 ? 'run' : 'wait') : $s['state']; [$icon, $tone, $sr] = $states[$state]; @endphp
        <li data-s="{{ $state }}" @class(['flex min-h-11 items-center gap-2.5 border-b border-border last:border-b-0', 'text-text-muted' => $state === 'wait'])>
            <x-bs-admin::icon :name="$icon" class="size-[calc(1.125rem+var(--user-text-boost))] shrink-0 {{ $tone }}" />
            <span>{{ $s['label'] }}</span><span class="sr-only">{{ $sr }}</span>
        </li>
    @endforeach
</ol>
