@php
    // The box «Nâng cấp bài viết / trang»: one view per step (pick, run, done, locked; shut: none) in the shared dialog. The jobs
    // are ticked in the browser, with the server's prices; the start and the insert are the editor's own methods, as
    // only it holds the text. What is told here of a run is what AiTextRuns stored; raw texts are escaped.
    // $reads: the entry takes no text of AI, so `run` and `done` are drawn for reading only, under the reason.
    use App\Modules\Admin\Support\Ai\AiSeoRun;
    use App\Modules\Admin\Support\Ai\AiTextRuns;
    use Illuminate\Support\Js;

    $icon = 'size-(--icon-sm) shrink-0';
    $n = AiSeoRun::number(...);
    $offer = $answer['offer'];
    $t = static fn (string $key, array $with = []): string => (string) __('entries.upgrade_ai.'.$key, ['noun' => $noun, ...$with]);
    $name = static fn (string $job): string => $job === 'headings' ? $t('job_headings_any') : $t('job_'.$job);
    $foot = 'flex shrink-0 flex-wrap items-center gap-2.5 border-t border-border bg-surface-muted min-[600px]:rounded-b-md px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] max-[599.98px]:*:data-act:flex-auto';
    $groups = ['add' => ['ri-add-circle', ['headings', 'sections', 'outro']], 'edit' => ['ri-edit-2', ['intro', 'polish']], 'heavy' => ['ri-alert', ['rewrite']]];
    $changes = collect($view['changes'] ?? [])->groupBy('job');
    $coming = $step === 'done' && $polls;   // of a stopped run, the part under way may still come in and be charged
    $jobs = $view['jobs'] ?? [];
    $good = count(array_filter($jobs, static fn (array $job): bool => in_array($job['state'], ['done', 'nothing'], true)));
    // between two parts a run waits for its turn again: only one that has written nothing is told as waiting
    $queued = $step === 'run' && $view['status'] === 'queued' && $view['words_charged'] === 0 && $good === 0;
    $writing = $step === 'run' && ! $queued ? array_search('waits', array_column($jobs, 'state'), true) : null;
    $landed = $step === 'done' && ! $reads && $good > 0 && $changes->isNotEmpty();
    $held = $coming || $reads;   // no «Chạy lại»: while a part comes in it would drop that part
    $ends = $reads && $refusal !== '';   // the stored entry takes no more, so the next step ends the run; one refused for the unsaved form goes on
@endphp
{{-- focusIn(): a view that took the focused button away leaves the focus in the dialog. go(): the start names the offer
     and the state of the run shown at the press; the server prices the text again. pick: the ticked jobs, held here so
     that a refused start keeps them. keep(): «Xong» waits for it, as the insert is the editor's request and could
     reach the server first. --}}
<div data-ai-upgrade x-data="{
         sending: false,
         keeping: 0,
         pick: [],
         seen() { return JSON.parse(JSON.stringify($wire.seen ?? null)); },
         go(jobs) {
             if (this.sending) return;
             this.sending = true;
             $wire.$parent.startUpgrade(jobs, $wire.answer.offer.mark, this.seen()).finally(() => { this.sending = false; });
         },
         put() {
             const seen = this.seen();
             if (this.sending || this.keeping > 0 || seen === null) return;
             this.sending = true;
             $wire.$parent.putUpgrade(seen).finally(() => { this.sending = false; });
         },
         keep(change, kept) {
             if (this.sending) return;
             this.keeping++;
             $wire.keep(change, kept).finally(() => { this.keeping--; });
         },
         toSuggestion() {
             $wire.shown = false;
             setTimeout(() => {
                 const ask = document.querySelector('[data-seo-ask]');
                 const head = document.getElementById(ask?.closest('[role=region]')?.getAttribute('aria-labelledby') ?? '');
                 if (head?.getAttribute('aria-expanded') === 'false') head.click();
                 setTimeout(() => { ask?.focus(); ask?.scrollIntoView({ block: 'center' }); });
             });
         },
         focusIn() {
             const now = document.activeElement;
             if (! $wire.shown || (now !== document.body && ! now?.disabled)) return;
             this.$root.querySelector('[data-up-view]')?.focus({ preventScroll: true });
         },
     }" x-init="$wire.$hook('morphed', () => $nextTick(() => focusIn()));@if ($atOnce) $nextTick(() => $wire.open());@endif">
    <x-bs-admin::modal size="wide" model="shown" dismiss="shut" :title="$t('title')" :close-label="__('admin.close')"
                       :subtitle="$t('context', ['words' => $n($offer['words']), 'sections' => $n($offer['sections']), 'images' => $n($offer['images'])])">
        <x-slot:lead>
            <span class="flex size-8 shrink-0 items-center justify-center rounded-md bg-primary-soft text-primary-text"><x-bs-admin::icon name="ri-magic" class="size-(--icon-md)" /></span>
        </x-slot:lead>
        @if ($quota !== null)
            <x-slot:tools>
                <div class="flex max-[599.98px]:order-last max-[599.98px]:w-full max-[599.98px]:pl-11">
                    <span data-up-quota title="{{ $quota['quotaTip'] }}" @class(['inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-caption font-semibold', 'bg-danger-soft text-danger-text' => $left <= 0, 'bg-warning-soft text-warning-text' => $left > 0 && $quota['low'], 'bg-primary-soft text-primary-text' => $left > 0 && ! $quota['low']])>
                        <x-bs-admin::icon name="ri-sparkling-2" :class="$icon" />{{ $quota['quota'] }}<span class="sr-only">. {{ $quota['quotaTip'] }}</span>
                    </span>
                </div>
            </x-slot:tools>
            <x-slot:bar>
                @if ($polls)
                    <span wire:poll.2500ms.visible="poll" wire:key="up-poll" class="block h-px shrink-0" aria-hidden="true"></span>
                @endif
                <x-bs-admin::sr-live wire:key="up-live">{{ match (true) {
                    $said !== '' => $said,
                    $reads && $step === 'done' => $why.($coming ? ' '.$t('stopped_coming') : ''),
                    $step === 'run' && $ends && $queued => $why,
                    $step === 'run' => ($reads ? $why.' ' : '').($queued ? $t('queued') : $t('running', ['n' => count($jobs)]).($writing === false || $writing === null ? '' : ' '.$name($jobs[$writing]['key']))),
                    $step === 'done' => trim($rested.' '.($landed ? $t('finished', ['done' => $good, 'all' => count($jobs)]) : ($rested !== '' ? '' : $t($good > 0 ? 'state_nothing' : ($coming ? 'stopped_coming' : ($view['status'] === 'stopped' ? 'state_stopped' : 'state_failed')))))).($coming && $good > 0 ? ' '.$t('stopped_coming') : ''),
                    $step === 'locked' => $why,
                    default => '',
                } }}</x-bs-admin::sr-live>
            </x-slot:bar>
        @endif

        @if ($quota !== null)
            <div wire:key="up-{{ $step }}-{{ $step === 'pick' ? $offer['mark'].$answer['no'] : ($reads ? 'read' : '') }}" data-up-view="{{ $step }}" tabindex="-1" class="-mx-5 -my-4 flex min-h-0 min-w-0 flex-1 flex-col outline-none"
                 @if ($step === 'pick') x-data="{
                     jobs: {{ Js::from($offer['jobs']) }}, left: {{ $left }}, sure: false,
                     init() { this.pick = {{ $answer['code'] === '' ? 'bsUpgrade.safe(this.jobs)' : 'bsUpgrade.still(this.jobs, this.pick)' }}; },
                     get sum() { return bsUpgrade.sum(this.jobs, this.pick); },
                     get enough() { return this.sum.most <= this.left; },
                     off(key) { return bsUpgrade.off(this.jobs, this.pick, key); },
                     has(key) { return this.sum.chosen.includes(key); },
                     toggle(key) { if (this.off(key) === '') this.pick = this.pick.includes(key) ? this.pick.filter((one) => one !== key) : [...this.pick, key]; },
                     say(text, more = {}) { return Object.entries({ n: this.sum.chosen.length, most: bsUpgrade.number(this.sum.most), left: bsUpgrade.number(this.left), ...more }).reduce((line, [key, value]) => line.replaceAll('{' + key + '}', value), text); },
                     ask(sure) { this.sure = sure; $nextTick(() => this.$root.querySelector(sure ? '[data-up-sure]' : '[data-up-run]')?.focus()); },
                     run() {
                         if (this.sum.chosen.length === 0 || ! this.enough) return;
                         if (this.has('rewrite') && ! this.sure) { this.ask(true); return; }
                         go(this.sum.chosen);
                     },
                 }" @endif>
                {{-- this part scrolls; the actions under it stay in sight --}}
                <div class="flex min-h-0 flex-1 flex-col gap-3.5 overflow-auto px-5 py-4 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
                     {{-- with nothing to press among the texts, the keyboard scrolls them from here --}}
                     @if ($reads && $step === 'done') tabindex="0" role="region" aria-label="{{ $t('title') }}" @endif>
                    @if ($said !== '')
                        <x-bs-admin::alert color="warning" icon="ri-error-warning" role="presentation" data-up-notice>{{ $said }}</x-bs-admin::alert>
                    @endif

                    @if ($step === 'locked' || $reads)
                        <span class="inline-flex size-10 items-center justify-center rounded-full bg-surface-muted text-text-muted"><x-bs-admin::icon name="ri-lock" class="size-(--icon-md)" /></span>
                        @if ($step === 'locked' && $refusal === 'plan')
                            <p class="m-0 text-body font-semibold text-text-strong">{{ $t('lock_title') }}</p>
                            <p class="m-0 text-small text-text-muted">{{ $t($plansUrl !== null ? 'lock_buy' : 'lock_ask') }}</p>
                        @else
                            <p data-up-why class="m-0 text-small text-text">{{ $why }}</p>
                        @endif
                    @endif
                    @if ($step === 'pick')
                        <div x-show="! sure" class="flex flex-col gap-3.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-bs-admin::button variant="outline" color="neutral" size="sm" x-on:click="pick = bsUpgrade.safe(jobs)"><x-bs-admin::icon name="ri-checkbox-multiple" :class="$icon" />{{ $t('pick_safe') }}</x-bs-admin::button>
                                <x-bs-admin::button variant="outline" color="neutral" size="sm" x-on:click="pick = []"><x-bs-admin::icon name="ri-checkbox-blank" :class="$icon" />{{ $t('pick_none') }}</x-bs-admin::button>
                                <span class="ms-auto min-w-0 text-end text-caption text-text-muted" x-show="sum.grows > 0" x-text="say({{ Js::from($t('grows', ['from' => $n($offer['words']), 'to' => '{to}'])) }}, { to: bsUpgrade.number({{ $offer['words'] }} + sum.grows) })"></span>
                            </div>
                            @foreach ($groups as $group => [$groupIcon, $keys])
                                <div class="flex flex-col gap-1.5" role="group" aria-labelledby="up-g-{{ $group }}">
                                    <div class="flex flex-wrap items-center gap-x-1.5 text-caption">
                                        <x-bs-admin::icon :name="$groupIcon" :class="$icon.($group === 'heavy' ? ' text-warning-text' : ' text-text-muted')" />
                                        <span id="up-g-{{ $group }}" @class(['font-bold', 'text-warning-text' => $group === 'heavy', 'text-text-muted' => $group !== 'heavy'])>{{ $t('group_'.$group) }}</span>
                                        @if ($group !== 'heavy')<span class="min-w-0 text-text-muted">{{ $t('group_'.$group.'_note') }}</span>@endif
                                    </div>
                                    @foreach ($keys as $key)
                                        @php
                                            $why = $offer['jobs'][$key]['why'];
                                        @endphp
                                        <label wire:key="up-job-{{ $key }}" class="flex min-h-control cursor-pointer items-start gap-2.5 rounded border px-3 py-2.5 has-disabled:cursor-not-allowed has-disabled:opacity-60 has-focus-visible:outline-2 has-focus-visible:outline-primary"
                                               x-bind:class="has('{{ $key }}') ? @js($group === 'heavy' ? 'border-warning-text bg-warning-soft' : 'border-primary-text bg-primary-soft') : 'border-border bg-surface'">
                                            <input type="checkbox" data-up-job="{{ $key }}" class="mt-0.5 size-[1.125rem] shrink-0 accent-primary" x-bind:checked="has('{{ $key }}')" x-bind:disabled="off('{{ $key }}') !== ''" x-on:change="toggle('{{ $key }}')" @disabled($why !== '')>
                                            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                                <span class="text-small text-text-strong">{{ $key === 'headings' && $offer['long'] > 0 ? $t('job_headings', ['n' => $offer['long']]) : $name($key) }}</span>
                                                @if ($why !== '')
                                                    <span class="text-caption text-text-muted">{{ $why === 'too_long' ? $t('off_too_long') : $t('off_'.$key, ['words' => $n($offer['words'])]) }}</span>
                                                @else
                                                    <span @class(['text-caption', 'text-warning-text' => $group === 'heavy', 'text-text-muted' => $group !== 'heavy']) x-text="{ within: {{ Js::from($t('off_within')) }}, nothing: {{ Js::from($t('off_'.$key, ['words' => $n($offer['words'])])) }} }[off('{{ $key }}')] ?? {{ Js::from($t('hint_'.$key)) }}">{{ $t('hint_'.$key) }}</span>
                                                @endif
                                            </span>
                                            @if ($why === '')
                                                <span class="shrink-0 text-end text-caption text-text-muted tabular-nums max-[359.98px]:max-w-20" x-text="{{ Js::from($t('most', ['most' => '{one}'])) }}.replace('{one}', bsUpgrade.number(bsUpgrade.price(jobs, pick, '{{ $key }}')))">{{ $t('most', ['most' => $n($offer['jobs'][$key]['most'])]) }}</span>
                                            @endif
                                        </label>
                                    @endforeach
                                </div>
                            @endforeach
                            <p class="m-0 flex items-center gap-2 rounded px-3 py-2.5 text-small" x-bind:class="sum.chosen.length === 0 ? 'bg-surface-muted text-text-muted' : (enough ? 'bg-primary-soft text-primary-text' : 'bg-danger-soft text-danger-text')">
                                <x-bs-admin::icon name="ri-sparkling-2" :class="$icon" />
                                <span data-up-price class="min-w-0" x-text="say(sum.chosen.length === 0 ? {{ Js::from($t('none')) }} : (enough ? {{ Js::from($t('price', ['most' => '{most}']).' '.$t('left', ['left' => '{left}'])) }} : {{ Js::from($t('short', ['most' => '{most}', 'left' => '{left}']).' '.$t($mayBuy ? 'short_buy' : 'short_ask')) }}))"></span>
                            </p>
                            <p class="m-0 flex items-start gap-2 text-caption text-text-muted"><x-bs-admin::icon name="ri-scales-3" :class="$icon" /><span>{{ $t('rule', ['per' => $n(max(1, (int) config('bs-ai.rewrite.words_per_word')))]) }}</span></p>
                            <div class="flex flex-wrap items-center gap-2 text-caption text-text-muted">
                                <x-bs-admin::icon name="ri-search-eye" :class="$icon" /><span class="min-w-0 flex-[1_1_12.5rem]">{{ $t('seo') }}</span>
                                <x-bs-admin::button variant="ghost" size="sm" class="ms-auto" x-on:click="toSuggestion()">{{ $t('seo_go') }}</x-bs-admin::button>
                            </div>
                        </div>
                        <div x-show="sure" x-cloak class="flex flex-col gap-3">
                            <p class="m-0 flex items-start gap-2 rounded border border-warning-text bg-warning-soft px-3 py-2.5 text-small text-warning-text"><x-bs-admin::icon name="ri-alert" :class="$icon" /><span>{{ $t('confirm', ['job' => $name('rewrite'), 'most' => $n($offer['jobs']['rewrite']['most'])]) }}</span></p>
                            <p class="m-0 text-small text-text-muted">{{ $t('confirm_note') }}</p>
                        </div>
                    @elseif ($step === 'run')
                        {{-- nothing is said of what comes after to a run about to end --}}
                        @unless ($ends && $queued)
                            <p class="m-0 flex items-start gap-2 rounded bg-primary-soft px-3 py-2.5 text-small text-primary-text">
                                <x-bs-admin::icon :name="$queued ? 'ri-time' : 'ri-loader-4'" :class="$icon.($queued ? '' : ' animate-spin motion-reduce:animate-none')" />
                                <span class="min-w-0">{{ $queued ? $t('queued') : $t('running', ['n' => count($jobs)]) }}</span>
                            </p>
                        @endunless
                        @foreach ($jobs as $i => $job)
                            @php
                                $state = match (true) { $i === $writing => 'writing', $job['state'] === 'nothing' => 'done', default => $job['state'] };
                            @endphp
                            <div wire:key="up-run-{{ $job['key'] }}" class="flex items-center gap-2.5 rounded border border-border bg-surface px-3 py-2.5">
                                <x-bs-admin::icon :name="['writing' => 'ri-loader-4', 'done' => 'ri-checkbox-circle-fill', 'failed' => 'ri-error-warning-fill'][$state] ?? 'ri-time'" :class="$icon.(['writing' => ' animate-spin text-primary-text motion-reduce:animate-none', 'done' => ' text-success-text', 'failed' => ' text-danger-text'][$state] ?? ' text-text-muted')" />
                                <span class="min-w-0 flex-1 text-small text-text-strong">{{ $name($job['key']) }}</span>
                                <span class="shrink-0 text-caption text-text-muted">{{ $t('state_'.$state) }}</span>
                            </div>
                        @endforeach
                    @elseif ($step === 'done')
                        @if ($startedAt !== null)
                            <p class="m-0 flex items-start gap-2 rounded bg-primary-soft px-3 py-2.5 text-small text-primary-text"><x-bs-admin::icon name="ri-history" :class="$icon" /><span>{{ $t('back', ['time' => $startedAt]) }}</span></p>
                        @endif
                        @if ($rested !== '')
                            <x-bs-admin::alert color="warning" icon="ri-error-warning" role="presentation">{{ $rested }}</x-bs-admin::alert>
                        @endif
                        @if ($landed)
                            <p class="m-0 flex items-start gap-2 rounded border border-success-text/25 bg-success-soft px-3 py-2.5 text-small text-success-text"><x-bs-admin::icon name="ri-checkbox-circle" :class="$icon" /><span>{{ $t('finished', ['done' => $good, 'all' => count($jobs)]) }}</span></p>
                        @endif
                        @foreach ($jobs as $job)
                            @php
                                $rows = $changes->get($job['key'], collect());
                                $kept = $rows->filter(fn (array $row): bool => $row['kept'] && ! in_array($row['key'], $clash, true))->count();
                                $broke = $job['state'] === 'failed' || ($job['state'] === 'left' && $view['status'] === 'failed');
                            @endphp
                            <section wire:key="up-done-{{ $job['key'] }}" aria-labelledby="up-h-{{ $job['key'] }}" class="flex flex-col gap-2 rounded border border-border bg-surface px-3 py-2.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-bs-admin::icon :name="$broke ? 'ri-error-warning-fill' : ($job['coming'] ? 'ri-loader-4' : ($job['state'] === 'left' ? 'ri-stop-circle' : 'ri-checkbox-circle-fill'))" :class="$icon.($job['coming'] ? ' animate-spin motion-reduce:animate-none' : '').($broke ? ' text-danger-text' : ($job['state'] === 'left' ? ' text-text-muted' : ' text-success-text'))" />
                                    <h3 id="up-h-{{ $job['key'] }}" class="m-0 min-w-0 flex-[1_1_8rem] text-small font-semibold text-text-strong">{{ $name($job['key']) }}</h3>
                                    <span class="shrink-0 text-caption text-text-muted">{{ match (true) {
                                        $rows->isNotEmpty() => $t('kept', ['n' => $kept, 'all' => $rows->count()]),
                                        $broke => $t('state_failed'),
                                        $job['coming'] => $t('state_coming'),
                                        $job['state'] === 'left' => $t('state_stopped'),
                                        default => $t('state_nothing'),
                                    } }}</span>
                                </div>
                                @php
                                    $some = $job['charged'] > 0 || $rows->isNotEmpty();
                                @endphp
                                @if ($broke || $job['coming'] || ($job['state'] === 'left' && ($some || ! $held)))
                                    <div @class(['flex flex-wrap items-center gap-2 text-caption', 'text-danger-text' => $broke, 'text-text-muted' => ! $broke])>
                                        <span class="min-w-0 flex-[1_1_12rem]">{{ match (true) {
                                            $broke => $t($some ? 'failed_part' : 'failed'),
                                            $job['coming'] => $t('stopped_coming'),
                                            default => $some ? $t('stopped_part') : '',
                                        } }}</span>
                                        @if (! $held)
                                            <x-bs-admin::button variant="outline" color="neutral" size="sm" wire:click="again('{{ $job['key'] }}')" wire:loading.attr="disabled" wire:target="again">{{ $t('again', ['most' => $n($job['rest'])]) }}<span class="sr-only">: {{ $name($job['key']) }}</span></x-bs-admin::button>
                                        @endif
                                    </div>
                                @endif
                                @foreach ($rows as $row)
                                    @php
                                        $other = in_array($row['key'], $clash, true);
                                        $new = $row['kept'] && ! $other;
                                    @endphp
                                    <div wire:key="up-row-{{ $row['key'] }}" class="flex flex-col gap-1.5 border-t border-border pt-2">
                                        <div class="grid gap-2 min-[600px]:grid-cols-2">
                                            <div class="min-w-0 rounded bg-surface-muted px-2.5 py-2 text-small whitespace-pre-line text-text-muted [overflow-wrap:anywhere]"><span class="mb-0.5 block text-caption font-bold">{{ $t('old') }}</span>{{ $row['added'] ? $t('old_none') : $row['was'] }}</div>
                                            <div class="min-w-0 rounded bg-primary-soft px-2.5 py-2 text-small whitespace-pre-line text-text-strong [overflow-wrap:anywhere]"><span class="mb-0.5 block text-caption font-bold text-primary-text">{{ $t('new') }}</span>{{ $row['now'] }}</div>
                                        </div>
                                        @if ($new && in_array($row['key'], $there, true))
                                            <p data-up-there class="m-0 flex items-start gap-1.5 text-caption text-text-muted"><x-bs-admin::icon name="ri-check" :class="$icon" /><span>{{ $t('in_form') }}</span></p>
                                        @endif
                                        @if ($other)
                                            <p class="m-0 flex items-start gap-1.5 text-caption text-warning-text"><x-bs-admin::icon name="ri-error-warning" :class="$icon" /><span>{{ $t('clash') }}</span></p>
                                        @endif
                                        @unless ($reads)
                                            <div class="inline-flex self-start overflow-hidden rounded border border-border-input max-[599.98px]:w-full" role="group" aria-label="{{ $t('row_label', ['n' => $loop->iteration, 'job' => $name($job['key'])]) }}">
                                                @foreach ([[true, 'keep'], [false, 'give_back']] as [$is, $word])
                                                    <button type="button" x-on:click="keep('{{ $row['key'] }}', {{ $is ? 'true' : 'false' }})" aria-pressed="{{ $new === $is ? 'true' : 'false' }}" @disabled($other && $is)
                                                            @class(['min-h-control-row px-2.5 text-caption any-pointer-coarse:min-h-hit max-[599.98px]:min-h-hit max-[599.98px]:flex-1 disabled:cursor-not-allowed disabled:opacity-60', 'bg-primary font-semibold text-white' => $new === $is, 'bg-surface text-text hover:bg-surface-hover' => $new !== $is])>{{ $t($word) }}</button>
                                                @endforeach
                                            </div>
                                        @endunless
                                    </div>
                                @endforeach
                            </section>
                        @endforeach
                    @endif
                </div>

                <div class="{{ $foot }}">
                    @if ($step === 'pick')
                        <span class="min-w-0 flex-[1_1_7.5rem] max-[599.98px]:basis-full text-caption text-text-muted" x-text="sure ? say({{ Js::from($t('price', ['most' => '{most}'])) }}) : {{ Js::from($t('safe')) }}">{{ $t('safe') }}</span>
                        <x-bs-admin::button data-act variant="outline" color="neutral" x-show="! sure" x-on:click="hide()">{{ $t('later') }}</x-bs-admin::button>
                        <x-bs-admin::button data-act data-up-run x-show="! sure" x-on:click="run()" x-bind:disabled="sum.chosen.length === 0 || ! enough || sending">
                            <x-bs-admin::icon name="ri-sparkling-2" :class="$icon" /><span x-text="say(sum.chosen.length === 0 ? {{ Js::from($t('run_none')) }} : (enough ? {{ Js::from($t('run', ['n' => '{n}', 'most' => '{most}'])) }} : {{ Js::from($t('run_short')) }}))">{{ $t('run_none') }}</span>
                        </x-bs-admin::button>
                        <x-bs-admin::button data-act variant="outline" color="neutral" x-show="sure" x-cloak x-on:click="ask(false)">{{ $t('go_back') }}</x-bs-admin::button>
                        <x-bs-admin::button data-act data-up-sure x-show="sure" x-cloak x-on:click="run()" x-bind:disabled="sending"><x-bs-admin::icon name="ri-sparkling-2" :class="$icon" />{{ $t('go_on') }}</x-bs-admin::button>
                    @elseif ($step === 'run')
                        <span class="min-w-0 flex-[1_1_10rem] max-[599.98px]:basis-full text-caption text-text-muted">{{ $ends ? '' : $t($queued ? 'note_queued' : 'note_running') }}</span>
                        <x-bs-admin::button data-act variant="outline" color="neutral" x-on:click="hide()">{{ $t('close_box') }}</x-bs-admin::button>
                        <x-bs-admin::button data-act variant="outline" color="neutral" wire:click="stop" wire:loading.attr="disabled" wire:target="stop"><x-bs-admin::icon name="ri-stop-circle" :class="$icon" />{{ $t($queued ? 'cancel_wait' : 'stop') }}</x-bs-admin::button>
                    @elseif ($step === 'done')
                        <span data-up-charged class="min-w-0 flex-[1_1_10rem] max-[599.98px]:basis-full text-caption text-text-muted">{{ $t($coming ? 'charged_coming' : 'charged', ['n' => $n($view['words_charged'])]) }}</span>
                        @if ($reads)
                            <x-bs-admin::button data-act variant="outline" color="neutral" x-on:click="hide()">{{ __('admin.close') }}</x-bs-admin::button>
                        @else
                            <x-bs-admin::button data-act x-on:click="put()" x-bind:disabled="sending || keeping > 0"><x-bs-admin::icon name="ri-check" :class="$icon" />{{ $t('done') }}</x-bs-admin::button>
                        @endif
                    @else
                        <span class="flex-1"></span>
                        <x-bs-admin::button data-act variant="outline" color="neutral" x-on:click="hide()">{{ __('admin.close') }}</x-bs-admin::button>
                        @if ($refusal === 'plan' && $plansUrl !== null)
                            <x-bs-admin::button data-act :href="$plansUrl">{{ $t('see_plans') }}</x-bs-admin::button>
                        @endif
                    @endif
                </div>
            </div>
        @endif
    </x-bs-admin::modal>
</div>
