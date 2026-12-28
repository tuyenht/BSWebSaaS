@php
    // «Gói & mức dùng» (design board c-han-ngach-ai-va-mua-them, inside the settings frame): the plan's chip,
    // the plan card (a row per limit, a row per switch, how to reach support), the «Nội dung chữ» meter, what
    // this website spent its words on (read after the first paint), the rules, and the plans on sale.
    // A block that could not be read is `false`: its card says so with «Tải lại» and the others stand.
    // Every state is said in words and with an icon, never by its colour alone; a limit's bar repeats the
    // figure beside it and is left out of the accessibility tree. The words bar also says which words are
    // used first: its sentence is the pointer's title, the bar's name for a screen reader, and a bubble
    // while the keyboard is on the bar (Esc closes it).
    $glyph = 'size-ic shrink-0';
    $card = 'flex min-w-0 flex-col rounded-md border border-border bg-surface shadow-card';
    $head = 'flex flex-wrap items-center gap-2 border-b border-border px-4 py-3';
    $row = 'flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-border px-4 py-2.5 text-body first:border-t-0';
    $chip = 'inline-flex min-h-[1.375rem] max-w-full items-center gap-1 rounded-full px-2.5 text-caption font-bold';
    $tone = [
        'ok' => 'bg-success/12 text-success-text',
        'warn' => 'bg-warning/20 text-warning-text',
        'danger' => 'bg-danger/12 text-danger-text',
        'mute' => 'bg-surface-hover text-text',
    ];
    $muted = 'm-0 flex items-start gap-2 border-b border-border bg-surface-muted px-4 py-2.5 text-small text-text-muted';
    $wordsStand = is_array($words);
    $failed = static fn (string $key, string $name): array => ['key' => 'failed-'.$key, 'tone' => 'warn', 'icon' => 'ri-error-warning', 'title' => __('admin.pu.fail', ['name' => $name]),
        'text' => ($wordsStand && $key !== 'plan' ? __('admin.pu.fail_words_ok').' ' : '').__('admin.pu.fail_again'), 'retry' => "load('{$key}')"];
    $plansListed = is_array($sold) && $sold['plans'] !== [];
    // asking for a plan is writing or calling support: with no way to reach it, nothing sends the reader to the table
    $plansOffered = $plansListed && $sold['open'] && $contact !== '';
    // a website with no plan is led to the plans instead: words are bought on top of one
    $wordsOffered = $aiOn && ($plan === false || $plan['name'] !== null);
    // only who handles the billing is led to a plan or to more words; anyone else is told whom to ask
    $plansOpen = $mayBuy && $plansOffered;
    // said once on the page: by the notice of a website with no plan, else in the words card, else on its own
    $noticeAsks = ! $mayBuy && $plansOffered && in_array($notice, ['none', 'none_words'], true);
    $askBilling = ! $mayBuy && ! $noticeAsks && ($plansOffered || $wordsOffered);
    // read out once the blocks after the first paint, or the one asked for again, are there; a block that
    // could not be read speaks for itself (its card is an alert)
    $live = $loaded && ! in_array(false, [$plan, $words, $spent, $latest, $sold], true) ? __('admin.pu.live_loaded') : '';
    $limitChip = ['none' => ['mute', 'ri-lock-2'], 'low' => ['warn', 'ri-alarm-warning'], 'full' => ['warn', 'ri-error-warning']];
@endphp
<div x-data x-on:pu-focus.window="$nextTick(() => document.getElementById($event.detail.id)?.focus())">
    <x-bs-admin::settings-shell active="quota" card="none">
        <x-bs-admin::sr-live data-pu-live>{{ $live }}</x-bs-admin::sr-live>
        <div class="flex flex-col gap-4">
            @if (($plan !== false && $plan['name'] !== null) || $aiOn)
                <div class="flex flex-wrap items-center justify-end gap-2">
                    @if ($plan !== false && $plan['name'] !== null)
                        <span data-pu-plan @if ($words) title="{{ __('admin.pu.plan_tip') }}" @endif
                              class="inline-flex min-h-control max-w-full items-center rounded-full border border-border bg-surface px-3 text-small font-semibold text-text-muted [overflow-wrap:anywhere]">{{ __('admin.pu.plan', ['name' => $plan['name']]) }}</span>
                    @endif
                    @if ($aiOn)
                        <x-bs-admin::button variant="outline" color="neutral" :href="route('admin.settings.plan-usage.log')" data-pu-log>
                            <x-bs-admin::icon name="ri-file-list-3" :class="$glyph" />
                            <span>{{ __('admin.pu.log') }}</span>
                        </x-bs-admin::button>
                    @endif
                </div>
            @endif

            @if ($notice === 'none' || $notice === 'none_words')
                @include('admin::livewire.settings.partials.plan-usage-notice', ['key' => 'none', 'tone' => 'info', 'icon' => 'ri-vip-crown', 'title' => __('admin.pu.none_title'),
                    'text' => ($notice === 'none_words' ? __('admin.pu.none_words').' ' : '').__($plansOpen ? 'admin.pu.none_pick' : ($noticeAsks ? 'admin.pu.ask_billing' : 'admin.pu.more')),
                    'href' => $plansOpen ? '#pu-plans' : $contact, 'label' => $plansOpen ? __('admin.pu.none_see') : __('admin.pu.contact')])
            @elseif ($notice === 'over')
                @include('admin::livewire.settings.partials.plan-usage-notice', ['key' => 'over', 'tone' => 'danger', 'icon' => 'ri-error-warning', 'title' => __('admin.pu.over_title'), 'text' => __('admin.pu.over_text'), 'href' => $contact, 'label' => __('admin.pu.contact')])
            @elseif ($notice === 'no_images')
                @include('admin::livewire.settings.partials.plan-usage-notice', ['key' => 'no-images', 'tone' => 'info', 'icon' => 'ri-image-2', 'title' => __('admin.pu.no_images_title'), 'text' => __('admin.pu.no_images_text')])
            @endif

            @if ($plan === false)
                @include('admin::livewire.settings.partials.plan-usage-notice', $failed('plan', __('admin.pu.title')))
            @else
            <section class="{{ $card }}" aria-labelledby="pu-plan-h">
                <div class="{{ $head }}">
                    <x-bs-admin::icon name="ri-vip-diamond" :class="$glyph.' text-primary-text'" />
                    <h2 id="pu-plan-h" tabindex="-1" class="m-0 min-w-0 flex-[1_1_12.5rem] text-body font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $plan['name'] !== null ? __('admin.pu.plan', ['name' => $plan['name']]) : __('admin.wf.plan_none') }}</h2>
                    @if ($plan['name'] !== null)
                        <span class="text-small text-text-muted">{{ __('admin.pu.plan_note') }}</span>
                    @endif
                </div>
                <ul class="m-0 list-none p-0">
                    @foreach ($plan['limits'] as $x)
                        <li class="{{ $row }}" data-pu-limit="{{ $x['key'] }}">
                            <x-bs-admin::icon :name="$x['icon']" :class="$glyph.' text-text-muted'" />
                            <span class="flex min-w-0 flex-[1_1_12.5rem] flex-col">
                                <span class="font-semibold text-text-strong">{{ __('admin.pu.lim.'.$x['key']) }}</span>
                                <span class="text-small text-text-muted">{{ __('admin.pu.lim_note.'.$x['key']) }}</span>
                            </span>
                            <span class="h-2 min-w-[7.5rem] flex-[1_1_10rem] overflow-hidden rounded bg-surface-hover" aria-hidden="true"><span @class(['block h-full rounded', 'bg-warning-base' => $x['state'] !== null, 'bg-primary' => $x['state'] === null]) style="width: {{ $x['pct'] }}%"></span></span>
                            <span data-pu-text class="font-semibold text-text-strong tabular-nums">{{ $x['text'] }}</span>
                            @if ($x['state'] !== null)
                                <span data-pu-state="{{ $x['state'] }}" class="{{ $chip }} {{ $tone[$limitChip[$x['state']][0]] }}"><x-bs-admin::icon :name="$limitChip[$x['state']][1]" :class="$glyph" />{{ __('admin.pu.state.'.$x['state']) }}</span>
                            @endif
                        @includeWhen($ordersWebsite && $x['key'] === 'trial', 'admin::livewire.settings.partials.plan-usage-new-website')</li>
                    @endforeach
                    @includeWhen($furtherWebsite !== null, 'admin::livewire.settings.partials.plan-usage-further-website')
                    @foreach ($plan['switches'] as $x)
                        <li class="{{ $row }}" data-pu-switch="{{ $x['key'] }}">
                            <x-bs-admin::icon :name="$x['icon']" :class="$glyph.' text-text-muted'" />
                            <span class="min-w-0 flex-[1_1_12.5rem] font-semibold text-text-strong">{{ __('admin.pu.sw.'.$x['key']) }}</span>
                            <span class="{{ $chip }} {{ $tone[$x['on'] ? 'ok' : 'mute'] }}"><x-bs-admin::icon :name="$x['on'] ? 'ri-checkbox-circle' : 'ri-close-circle'" :class="$glyph" />{{ __($x['on'] ? 'admin.pu.state.in' : 'admin.pu.state.none') }}</span>
                        </li>
                    @endforeach
                </ul>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-border px-4 py-3">
                    <span class="min-w-0 flex-[1_1_15rem] text-body text-text">{{ __('admin.pu.more') }}</span>
                    @if ($contact !== '')
                        <x-bs-admin::button variant="outline" color="neutral" :href="$contact" data-pu-contact>
                            <x-bs-admin::icon name="ri-customer-service-2" :class="$glyph" />
                            <span>{{ __('admin.pu.contact') }}</span>
                        </x-bs-admin::button>
                    @endif
                </div>
            </section>
            @endif

            @if ($words === false)
                @include('admin::livewire.settings.partials.plan-usage-notice', $failed('words', __('admin.pu.words')))
            @elseif ($words !== null)
                <section class="{{ $card }}" aria-labelledby="pu-words-h" data-pu-words="{{ $words['state'] }}" data-jump="pu-words">
                    <div class="{{ $head }}">
                        <x-bs-admin::icon name="ri-sparkling-2" :class="$glyph.' text-primary-text'" />
                        <h2 id="pu-words-h" data-jump-focus tabindex="-1" class="m-0 text-body font-semibold text-text-strong">{{ __('admin.pu.words') }}</h2>
                        <span class="{{ $chip }} {{ $tone[['ok' => 'ok', 'low' => 'warn', 'out' => 'danger', 'none' => 'mute'][$words['state']]] }}">{{ __(['ok' => 'admin.pu.words_ok', 'low' => 'admin.pu.state.low', 'out' => 'admin.pu.words_out', 'none' => 'admin.pu.state.none'][$words['state']]) }}</span>
                    </div>
                    <div class="flex flex-col gap-3 px-4 py-3.5">
                        <p class="m-0 flex flex-wrap items-end gap-2">
                            <span data-pu-left class="text-[calc(1.75rem+var(--user-text-boost))] leading-none font-semibold text-text-strong tabular-nums">{{ $words['left'] }}</span>
                            <span class="text-body text-text-muted">{{ __('admin.pu.words_left') }}</span>
                        </p>
                        @php($barText = __('admin.pu.words_bar', ['left' => $words['left'], 'total' => $words['total'], 'plan' => $words['plan_left'], 'lots' => $words['lots_left']]))
                        <div data-pu-bar class="relative -my-2 rounded-sm py-2" role="img" tabindex="0" aria-label="{{ $barText }}"
                             x-data="{ tip: false }" x-on:focus="tip = true" x-on:blur="tip = false" x-on:keydown.escape="tip = false">
                            <div class="flex h-[9px] overflow-hidden rounded-full bg-border" aria-hidden="true" title="{{ $barText }}">
                                <span class="block h-full bg-primary" style="width: {{ $words['plan_pct'] }}%"></span>
                                <span class="block h-full bg-text-faint" style="width: {{ $words['lots_pct'] }}%"></span>
                            </div>
                            <span x-show="tip" x-cloak aria-hidden="true" class="absolute inset-x-0 top-full z-10 mt-1 rounded-md bg-text-strong px-3 py-2 text-small text-surface shadow-lg">{{ $barText }}</span>
                        </div>
                        <div class="flex flex-wrap gap-x-3.5 gap-y-1 text-small text-text-muted">
                            <span class="inline-flex items-center gap-1.5"><span class="size-[9px] shrink-0 rounded-xs bg-primary" aria-hidden="true"></span><span data-pu-plan-line>{{ __('admin.pu.words_plan', ['left' => $words['plan_left'], 'total' => $words['plan']]) }}</span></span>
                            <span class="inline-flex items-center gap-1.5"><span class="size-[9px] shrink-0 rounded-xs bg-text-faint" aria-hidden="true"></span><span data-pu-lots-line>{{ $words['lots'] !== null ? __('admin.pu.words_lots', ['left' => $words['lots_left'], 'total' => $words['lots']]) : __('admin.pu.words_lots_none') }}</span></span>
                        </div>
                        @if ($words['state'] !== 'none')
                            <p data-pu-enough class="m-0 text-small text-text">{{ match (true) { $words['state'] === 'out' => __('admin.pu.enough_none'), $words['enough'] === null => __('admin.pu.enough_words', ['words' => $words['left']]), default => __($words['own'] ? 'admin.pu.enough_own' : 'admin.pu.enough', ['n' => $words['enough'], 'words' => $words['left']]) } }}</p>
                        @endif
                        <p class="m-0 flex items-start gap-1.5 text-small text-text-muted">
                            <x-bs-admin::icon name="ri-calendar-close" :class="$glyph.' mt-px'" />
                            <span>{{ __('admin.pu.words_reset') }}@if ($plan === false || $plan['name'] !== null) {{ __('admin.pu.words_reset_lots') }}@endif</span>
                        </p>
                    </div>
                    @if ($words['state'] === 'out')
                        <p data-pu-note class="m-0 flex items-start gap-2 border-t border-border bg-danger/7 px-4 py-2.5 text-small text-danger-text">
                            <x-bs-admin::icon name="ri-error-warning" :class="$glyph.' mt-px'" />
                            <span>{{ __(($words['monthly'] ? 'admin.pu.words_note_out' : 'admin.pu.words_note_spent').($mayBuy ? '' : '_ask')) }}</span>
                        </p>
                    @elseif ($words['days'] !== null)
                        <p data-pu-note class="m-0 flex items-start gap-2 border-t border-border bg-warning/10 px-4 py-2.5 text-small text-warning-text">
                            <x-bs-admin::icon name="ri-alert" :class="$glyph.' mt-px'" />
                            <span>{{ __('admin.pu.words_note_low', ['n' => $words['days']]) }}</span>
                        </p>
                    @elseif ($words['state'] === 'ok' && $words['pace'] !== null)
                        <p data-pu-note class="m-0 flex items-start gap-2 border-t border-border bg-surface-muted px-4 py-2.5 text-small text-text-muted">
                            <x-bs-admin::icon name="ri-information" :class="$glyph.' mt-px'" />
                            <span>{{ $words['main'] === null ? __('admin.pu.pace', ['n' => $words['pace']]) : __('admin.pu.pace_main', ['n' => $words['pace'], 'kind' => __('admin.pu.kind_in.'.$words['main'])]) }}</span>
                        </p>
                    @endif
                    @if ($plansOpen)
                        <div class="mt-auto flex flex-wrap gap-2 border-t border-border px-4 py-3">
                            <x-bs-admin::button variant="outline" color="neutral" href="#pu-plans" title="{{ __('admin.pu.upgrade_tip') }}" data-pu-upgrade>{{ __('admin.pu.upgrade') }}</x-bs-admin::button>
                        </div>
                    @elseif ($askBilling)
                        <p data-pu-ask-billing class="m-0 mt-auto border-t border-border px-4 py-3 text-small text-text">{{ __('admin.pu.ask_billing') }}</p>
                    @endif
                </section>
            @endif

            @if ($askBilling && ! $wordsStand)
                <p data-pu-ask-billing class="{{ $card }} m-0 px-4 py-3 text-small text-text">{{ __('admin.pu.ask_billing') }}</p>
            @endif

            @if ($mayBuy && $wordsOffered)
                @livewire(\App\Modules\Admin\Livewire\Settings\MoreAiWords::class, [], key('pu-more'))
            @endif

            @if ($aiOn && ! $loaded)
                <div wire:init="load" wire:key="pu-loading" role="status" data-pu-loading class="{{ $card }} gap-3 p-4">
                    <span class="text-small text-text-muted">{{ __('admin.pu.loading') }}</span>
                    @foreach (['h-3.5 w-2/5', 'h-8 w-[30%]', 'h-2.5 w-full', 'h-3.5 w-[70%]'] as $bar)
                        <span class="block rounded bg-surface-hover {{ $bar }}" aria-hidden="true"></span>
                    @endforeach
                </div>
            @elseif ($aiOn)
                @if ($spent === false)
                    @include('admin::livewire.settings.partials.plan-usage-notice', $failed('uses', __('admin.pu.uses_name')))
                @else
                    <section class="{{ $card }} @container" aria-labelledby="pu-uses-h" data-pu-uses>
                        <div class="{{ $head }}">
                            <x-bs-admin::icon name="ri-bar-chart-2" :class="$glyph.' text-primary-text'" />
                            <h2 id="pu-uses-h" tabindex="-1" class="m-0 min-w-0 flex-[1_1_9rem] text-body font-semibold text-text-strong">{{ __('admin.pu.uses') }}</h2>
                            <span data-pu-uses-total class="ms-auto text-small text-text-muted">{{ $spent['total'] }}</span>
                        </div>
                        <p class="{{ $muted }}">
                            <x-bs-admin::icon name="ri-lightbulb" :class="$glyph.' mt-px'" />
                            <span>{{ __('admin.pu.uses_shared') }}@if ($wordsStand && $words['own'] && $words['days'] === null) {{ __('admin.pu.uses_own') }}@endif</span>
                        </p>
                        @if ($spent['kinds'] === [])
                            <p data-pu-uses-empty class="m-0 px-4 py-3.5 text-small text-text-muted">{{ __('admin.pu.uses_empty') }}</p>
                        @else
                            <ul class="m-0 list-none p-0">
                                @foreach ($spent['kinds'] as $x)
                                    <li data-pu-use="{{ $x['kind'] }}" class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 border-t border-border px-4 py-2.5 text-small first:border-t-0 @[56.25rem]:grid-cols-[minmax(0,1fr)_8.25rem_minmax(0,1.8fr)]">
                                        <span class="flex min-w-0 items-center gap-2"><x-bs-admin::icon :name="['translate' => 'ri-translate-2', 'seo_pair' => 'ri-google', 'write_post' => 'ri-quill-pen'][$x['kind']] ?? 'ri-sparkling-2'" :class="$glyph.' text-text-muted'" /><span class="min-w-0 font-medium text-text-strong">{{ $x['name'] }}</span></span>
                                        <span class="whitespace-nowrap text-end font-semibold text-text tabular-nums">{{ $x['amount'] }}</span>
                                        <span class="col-span-2 min-w-0 text-text-muted @[56.25rem]:col-span-1">{{ $x['hint'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                @endif
                @if ($latest === false)
                    @include('admin::livewire.settings.partials.plan-usage-notice', $failed('latest', __('admin.pu.latest')))
                @else
                    <section class="{{ $card }}" aria-labelledby="pu-latest-h" data-pu-latest>
                        <div class="{{ $head }}">
                            <x-bs-admin::icon name="ri-history" :class="$glyph.' text-primary-text'" />
                            <h2 id="pu-latest-h" tabindex="-1" class="m-0 min-w-0 flex-[1_1_9rem] text-body font-semibold text-text-strong">{{ __('admin.pu.latest') }}</h2>
                            <x-bs-admin::button variant="outline" color="neutral" class="ms-auto" :href="route('admin.settings.plan-usage.log')">{{ __('admin.pu.latest_all') }}</x-bs-admin::button>
                        </div>
                        @if ($latest === [])
                            <p data-pu-latest-empty class="m-0 px-4 py-3.5 text-small text-text-muted">{{ __('admin.pu.latest_empty') }}</p>
                        @else
                            <ul class="m-0 list-none p-0">
                                @include('admin::livewire.settings.partials.plan-usage-charges', ['charges' => $latest])
                            </ul>
                        @endif
                    </section>
                @endif
            @endif

            @if ($aiOn)
                <section class="{{ $card }}" aria-labelledby="pu-rules-h" data-pu-rules>
                    <div class="{{ $head }}">
                        <x-bs-admin::icon name="ri-scales-3" :class="$glyph.' text-primary-text'" />
                        <h2 id="pu-rules-h" class="m-0 min-w-0 flex-[1_1_9rem] text-body font-semibold text-text-strong">{{ __('admin.pu.rules') }}</h2>
                        <span class="ms-auto text-small text-text-muted">{{ __('admin.pu.rules_note') }}</span>
                    </div>
                    <ul class="m-0 list-none p-0">
                        @foreach (['translate' => ['count', 'bg-primary/12 text-primary-text'], 'seo' => ['count', 'bg-primary/12 text-primary-text'], 'order' => ['order', 'bg-info/12 text-info-text'], 'failed' => ['free', $tone['ok']]] as $rule => [$tag, $tint])
                            <li class="{{ $row }}">
                                <span class="{{ $chip }} {{ $tint }}">{{ __('admin.pu.rule_tag.'.$tag) }}</span>
                                <span class="flex min-w-0 flex-[1_1_18.75rem] flex-col gap-0.5">
                                    <span class="font-medium text-text-strong">{{ __('admin.pu.rule.'.$rule) }}</span>
                                    <span class="text-small text-text-muted">{{ __('admin.pu.rule_hint.'.$rule, $charge) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($sold === false)
                @include('admin::livewire.settings.partials.plan-usage-notice', $failed('plans', __('admin.pu.upgrade')))
            @elseif ($plansListed)
                {{-- how the plans are paid is the reader's own view: kept in the browser, untouched by a redraw; drawn anew
                     only once a plan that could not be read is known, for its row says so and has no price --}}
                <section id="pu-plans" class="{{ $card }} @container scroll-mt-4" aria-labelledby="pu-plans-h" data-pu-plans data-jump="pu-plans" wire:key="pu-plans-{{ $plan === false ? 'any' : 'own' }}" x-data="{ year: false }">
                    <div class="{{ $head }}">
                        <x-bs-admin::icon name="ri-vip-crown" :class="$glyph.' text-primary-text'" />
                        <h2 id="pu-plans-h" data-jump-focus tabindex="-1" class="m-0 min-w-0 flex-[1_1_12.5rem] text-body font-semibold text-text-strong">{{ __('admin.pu.plans') }}</h2>
                        @if ($sold['off'] !== null)
                            <span role="radiogroup" aria-label="{{ __('admin.pu.pay') }}" class="ms-auto flex max-w-full flex-wrap items-center gap-2" wire:ignore
                                  x-on:keydown="if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes($event.key)) { $event.preventDefault(); year = ! year; $nextTick(() => $el.querySelector('[aria-checked=true]').focus()) }">
                                @foreach (['month' => ['! year', 'year = false'], 'year' => ['year', 'year = true']] as $pay => [$is, $set])
                                    <button type="button" role="radio" aria-checked="{{ $pay === 'month' ? 'true' : 'false' }}" x-bind:aria-checked="{{ $is }} ? 'true' : 'false'" x-bind:tabindex="{{ $is }} ? 0 : -1" x-on:click="{{ $set }}" data-pu-pay="{{ $pay }}"
                                            class="hit-area inline-flex min-h-control max-w-full min-w-0 items-center rounded-full border border-border-strong bg-surface px-3 py-1.5 text-start text-small font-medium text-text [overflow-wrap:anywhere] hover:bg-surface-hover any-pointer-coarse:min-h-hit aria-checked:border-primary-text aria-checked:bg-primary-soft aria-checked:font-semibold aria-checked:text-primary-text">{{ __('admin.pu.pay_'.$pay, ['off' => $sold['off']]) }}</button>
                                @endforeach
                            </span>
                        @endif
                    </div>
                    @if ($fits !== null)
                        <p data-pu-fits class="{{ $muted }}">
                            <x-bs-admin::icon name="ri-information" :class="$glyph.' mt-px'" />
                            <span>{{ $fits }}</span>
                        </p>
                    @endif
                    <p class="m-0 flex items-start gap-2 border-b border-border px-4 py-2.5 text-small text-text-muted" wire:ignore>
                        <x-bs-admin::icon name="ri-calendar-close" :class="$glyph.' mt-px'" />
                        <span x-show="! year">{{ __('admin.pu.pay_month_note') }}@if ($sold['off'] !== null) {{ __('admin.pu.pay_month_off', ['off' => $sold['off']]) }}@endif</span>
                        @if ($sold['off'] !== null)
                            <span x-show="year" x-cloak>@if ($sold['months'] !== null){{ __('admin.pu.pay_year_months', ['n' => $sold['months']]) }} @endif{{ __('admin.pu.pay_year_note') }}</span>
                        @endif
                    </p>
                    <ul class="m-0 list-none p-0" wire:ignore>
                        @foreach ($sold['plans'] as $x)
                            <li data-pu-sold class="grid grid-cols-1 items-start gap-x-3.5 gap-y-1.5 border-t border-border px-4 py-3 text-small text-text-muted first:border-t-0 @[32.5rem]:grid-cols-[minmax(0,1fr)_auto] @[56.25rem]:grid-cols-[minmax(0,1fr)_12.875rem_minmax(0,0.95fr)_minmax(8rem,auto)]">
                                <div class="flex min-w-0 flex-col gap-0.5">
                                    <span class="flex flex-wrap items-center gap-2"><span class="min-w-0 text-body font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $x['name'] }}</span> @if ($x['current'])<span data-pu-current class="{{ $chip }} {{ $tone['ok'] }} whitespace-nowrap">{{ __('admin.pu.current') }}</span>@endif</span>
                                    @if ($x['words'] !== null)
                                        <span>{{ __('admin.pu.sold_words', ['n' => $x['words']]) }}</span>
                                    @endif
                                    @if ($x['images'] !== null)
                                        <span>{{ __('admin.pu.sold_images', ['n' => $x['images']]) }}</span>
                                    @endif
                                </div>
                                {{-- the reader's own plan: no price unless it is the free one, for the list price is a new buyer's and this customer may pay another --}}
                                @if (! $x['current'] || $x['free'])
                                <div class="flex min-w-0 flex-col gap-0.5 @[32.5rem]:text-end">
                                    @if ($x['free'])
                                        <span class="text-body font-semibold text-text">0 ₫</span>
                                        <span>{{ __('admin.pu.sold_free') }}</span>
                                    @else
                                        @php($net = $x['taxed'] ? ' · '.__('admin.pricing_pre_vat') : '')
                                        <span @if ($x['price_year'] !== null) x-show="! year" @endif class="flex flex-col gap-0.5"><span class="text-body font-semibold text-text">{{ __('admin.pu.sold_price', ['n' => $x['price']]) }}</span> <span>{{ __('admin.pu.sold_month') }}{{ $net }}</span></span>
                                        @if ($x['price_year'] !== null)
                                            <span x-show="year" x-cloak class="flex flex-col gap-0.5"><span class="text-body font-semibold text-text">{{ __('admin.pu.sold_price', ['n' => $x['price_year']]) }}</span> <span>{{ __('admin.pu.sold_year', ['n' => $x['total_year']]) }}{{ $net }}</span></span>
                                        @endif
                                    @endif
                                </div>
                                @endif
                                @if (! $x['current'])
                                <div class="min-w-0 @[32.5rem]:col-span-2 @[56.25rem]:col-span-1">{{ $x['fit'] }}</div>
                                <div class="flex min-w-0 @[32.5rem]:col-span-2 @[56.25rem]:col-span-1 @[56.25rem]:justify-end">
                                    @if ($x['soon'])
                                        <span class="{{ $chip }} {{ $tone['mute'] }}" title="{{ __('admin.pu.sold_soon_tip') }}">{{ __('admin.pu.sold_soon') }}</span>
                                    @elseif ($mayBuy && ! $x['free'] && $contact !== '')
                                        <x-bs-admin::button variant="outline" color="neutral" :href="$contact" aria-label="{{ __('admin.pu.contact') }}: {{ $x['name'] }}" data-pu-ask>{{ __('admin.pu.contact') }}</x-bs-admin::button>
                                    @endif
                                </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </x-bs-admin::settings-shell>
</div>
