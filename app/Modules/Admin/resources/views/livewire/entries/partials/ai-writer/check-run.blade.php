{{-- The run of fixes: how it stands, its stop, and the paid texts that are not in the draft, which stay to be read and
     copied. Drawn above the checks, at both steps. --}}
@php
    use App\Modules\Admin\Support\Ai\AiDraftCheck;
    use App\Modules\Admin\Support\Ai\AiSeoRun;

    $sm = 'size-(--icon-sm) shrink-0';
    $run = $check['fixes'];
    $t = static fn (string $key, array $with = []): string => (string) __('entries.ai_check.'.$key, $with);
    $status = $run['status'] ?? '';
    $spent = $run === null ? '' : AiSeoRun::number($run['words_charged']);
    [$tone, $glyph, $head, $text] = match (true) {
        $status === '' => ['', '', '', ''],
        $busyFix === 'run' => ['wait', 'ri-loader-4', $t('run_running'), $t('run_running_sub')],
        $busyFix === 'coming' => ['info', 'ri-loader-4', $t('run_stopped'), $t('run_coming_sub', ['n' => $spent])],
        $status === 'stopped' => ['info', 'ri-close-circle', $t('run_stopped'), $t('run_stopped_sub', ['n' => $spent])],
        $status === 'failed' || $run['error'] !== '' => ['warn', 'ri-error-warning', $t('run_failed'), implode(' ', array_filter([$run['error'] !== '' ? AiDraftCheck::sentence($run['error']) : '', $run['error'] === '' || $run['words_charged'] > 0 ? $t('run_stopped_sub', ['n' => $spent]) : '']))],
        default => ['done', 'ri-check-double', $t('run_done'), $t('run_done_sub', ['n' => $spent])],
    };
@endphp
@if ($head !== '')
    <div class="@container" wire:key="aw-fix-run">
        <x-bs-admin::job-card :tone="$tone" :icon="$glyph" :spin="$busyFix !== ''" data-aw-fixes="{{ $busyFix !== '' ? $busyFix : $status }}">
            <div class="text-small font-semibold text-text-strong">{{ $head }}</div>
            <div class="text-caption text-text-muted">{{ $text }}</div>
            @if ($busyFix === 'run')
                <x-slot:actions>
                    <x-bs-admin::button variant="outline" color="neutral" wire:click="stopFix" wire:loading.attr="disabled" wire:target="stopFix"><x-bs-admin::icon name="ri-close" :class="$sm" />{{ __('entries.write_ai.stop') }}</x-bs-admin::button>
                </x-slot:actions>
            @endif
        </x-bs-admin::job-card>
    </div>
@endif
@if ($waiting !== [])
    <section wire:key="aw-fix-waiting" data-aw-waiting aria-labelledby="aw-l-waiting" class="flex flex-col gap-2.5 rounded-lg border border-warning-text bg-surface px-3 py-2.5 [overflow-wrap:anywhere]">
        <h3 id="aw-l-waiting" class="m-0 flex items-start gap-2 text-small font-semibold text-text-strong"><x-bs-admin::icon name="ri-error-warning" :class="$sm.' mt-0.5 text-warning-text'" /><span>{{ $t('waiting') }}</span></h3>
        @if ($whyWaiting !== '')<p class="m-0 text-caption text-warning-text">{{ $whyWaiting }}</p>@endif
        <p class="m-0 text-caption text-text-muted">{{ $t('waiting_kept') }}</p>
        <p class="m-0 text-caption text-text-muted">{{ $t('waiting_ways') }}@if ($run['to_apply'] > 0) {{ $t('waiting_blocks') }}@endif</p>
        <ul class="m-0 flex list-none flex-col gap-2.5 p-0">
            @foreach ($waiting as $change)
                <li wire:key="aw-waits-{{ $change['key'] }}" class="flex flex-col gap-1.5 border-t border-border pt-2.5">
                    @if (in_array($change['key'], $run['left'], true))<p class="m-0 text-caption text-warning-text">{{ AiDraftCheck::leftSentence($whyLeft[$change['key']] ?? 'changed') }}</p>@endif
                    @include('admin::livewire.entries.partials.ai-writer.check-change', ['open' => true])
                    <div class="flex flex-wrap gap-2">
                    <x-bs-admin::button variant="outline" color="neutral" size="sm" data-copy="{{ $change['now'] }}"
                                        x-on:click="const say = (text, bad) => window.dispatchEvent(new CustomEvent('bs-toast', { detail: { text, ...(bad ? { icon: 'error' } : {}) } })); (navigator.clipboard?.writeText($el.dataset.copy) ?? Promise.reject()).then(() => say({{ \Illuminate\Support\Js::from($t('copied')) }}), () => say({{ \Illuminate\Support\Js::from($t('copy_failed')) }}, true))"><x-bs-admin::icon name="ri-file-copy" :class="$sm" />{{ $t('copy') }}<span class="sr-only">: {{ $change['of'] }}</span></x-bs-admin::button>
                    {{-- the way out when they can never go in: nothing goes into the page while one waits --}}
                    <x-bs-admin::button variant="ghost" color="neutral" size="sm" wire:click="undoFix('{{ $change['work'] }}', drawnCheck())" wire:loading.attr="disabled" wire:target="fix,tidy,undoFix,useFix" :disabled="$busyFix !== ''" data-aw-let-go="{{ $change['work'] }}"><x-bs-admin::icon name="ri-arrow-go-back" :class="$sm" />{{ $t('let_go') }}<span class="sr-only">: {{ $change['of'] }}</span></x-bs-admin::button>
                    </div>
                </li>
            @endforeach
        </ul>
        @if ($run['to_apply'] > 0 && $busyFix === '')
            <x-bs-admin::button variant="outline" color="neutral" size="sm" class="self-start" wire:click="bringAgain(drawnCheck())" wire:loading.attr="disabled" wire:target="bringAgain"><x-bs-admin::icon name="ri-refresh" :class="$sm" />{{ $t('put_again') }}</x-bs-admin::button>
        @endif
    </section>
@endif
