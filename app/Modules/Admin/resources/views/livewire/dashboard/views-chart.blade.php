{{--
    «Lượt xem website» (board 02): the website's views in 7 days, 30 days, a year or picked days, from
    Dashboard::views(). Drawn by the server; the page's script (admin-views-chart.js) only decides, from
    the real widths, which figures and days fit. Without it the highest column's figure, the average and
    the first and last day show, so the chart is right either way. A screen reader hears one sentence.
    Uses the class lists of the screen it is drawn on ($card, $ch, $h2, $tt, $ts).
--}}
@php
    use App\Modules\Admin\Support\Dashboard\ChartDates;
    use App\Modules\Admin\Support\Dashboard\StatCards;
    use App\Modules\Admin\Support\Dashboard\ViewsFigure;
    use App\Modules\Admin\Support\Dashboard\ViewsRange;
    use App\Modules\Storefront\Models\PageViewDaily;
    use Carbon\CarbonImmutable;
    use Illuminate\Support\HtmlString;

    $vRange = $views['range'];
    $vData = $views['read']['data'];
    $vDates = new ChartDates($locale);
    // drawn here: an icon tag written inside an attribute is compiled into the tag around it and breaks it
    $vLostIcon = \Illuminate\Support\Facades\Blade::render('<x-bs-admin::icon name="ri-wifi-off" class="size-4" />');
    $vFig = $vData !== null && $vData['oldest'] !== null ? ViewsFigure::of($vRange, $vData['views'], $vData['since'], $views['today'], $locale) : null;
    $vBy = $vRange->monthly() ? 'month' : 'day';
    $vSince = $vData !== null && $vData['since'] !== null ? $vDates->day(CarbonImmutable::parse($vData['since'], 'UTC')) : '';
    // The average leaves today's column (this month's) out while another counted one is there, and a partly
    // counted first day (month) while a whole one is there, and says so.
    $vOut = match (true) {
        $vFig === null => null,
        $vFig->leftOut && $vFig->firstLeftOut => $vRange->monthly() ? 'dash.ch_now_first' : 'dash.ch_now_first_day',
        $vFig->leftOut => 'dash.ch_now_'.$vBy,
        $vFig->firstLeftOut => 'dash.ch_now_only_first_day',
        default => null,
    };
    $vWithout = $vOut === null ? '' : __('dash.ch_wo', ['now' => __($vOut)]);
    $vSaysSince = $vFig !== null && ($vFig->someBefore || $vFig->partlyCounted);
    $vNotes = $vFig === null ? [] : array_filter([
        // a website created after counting began had no visitor to miss before that day
        $vSaysSince && ! $vFig->allBefore ? __('dash.ch_note_'.($vData['new'] ? 'new' : 'since').($vFig->someBefore ? '' : '_all'), ['day' => $vSince]) : null,
        $vFig->striped ? __('dash.ch_note_'.($vFig->leftOut ? 'part_' : 'only_').$vBy) : null,
        __('dash.ch_note_fresh'),
    ]);
    $vDays = $vDates->range($vRange->from, $vRange->to);
    $vBold = fn (string $n): HtmlString => new HtmlString('<b class="font-semibold text-text-strong">'.e($n).'</b>');

    // «Chọn ngày»: the days that may be picked, and the ones its box opens on.
    $vFirst = ViewsRange::first($views['today']);
    $vMin = $vFirst->toDateString();
    $vMax = $views['today']->toDateString();
    $vHint = __('dash.ch_hint', ['days' => ViewsRange::DAYS_BACK, 'range' => $vDates->range($vFirst, $views['today'])]);

    $vChip = 'hit-area-row inline-flex min-h-9 items-center gap-1.5 whitespace-nowrap rounded border px-2.5 text-small font-semibold transition-colors [--hit-border:1px] [--hit-gap:0.375rem] any-pointer-coarse:min-h-hit ';
    $vChipOn = $vChip.'border-transparent bg-primary text-on-primary';
    $vChipOff = $vChip.'border-border-input bg-surface text-text hover:bg-surface-hover';
    $vWait = 'setViewsRange, applyViewsDays, retry(\'chart\')';
@endphp
{{-- Above the cards after it while «Chọn ngày» is open: its box may reach past the card's foot. --}}
<section class="{{ $card }} relative has-aria-expanded:z-10" aria-labelledby="tq-h-chart" data-views-chart>
    <div class="{{ $ch }} relative">
        <div class="min-w-0 flex-[1_1_12.5rem]">
            <h2 id="tq-h-chart" tabindex="-1" class="{{ $h2 }}">{{ __('dash.ch_title') }}</h2>
            <div class="text-small leading-normal text-text-muted">{{ __('dash.ch_sub', ['range' => $vDays, 'unit' => __('dash.ch_unit_'.($vFig?->scale->unit ?? 0))]) }}</div>
        </div>
        <div class="ml-auto flex flex-wrap gap-x-1.5 gap-y-2.5" role="group" aria-label="{{ __('dash.ch_ranges') }}">
            @foreach (ViewsRange::PRESETS as $preset)
                <button type="button" wire:click="setViewsRange('{{ $preset }}')" aria-pressed="{{ $vRange->key === $preset ? 'true' : 'false' }}"
                        class="{{ $vRange->key === $preset ? $vChipOn : $vChipOff }}">{{ __('dash.ch_'.$preset) }}</button>
            @endforeach
            <div class="contents" x-ignore wire:ignore.self data-bs-lazy="bsViewsDays" x-data="bsViewsDays">
                <button type="button" x-ref="btn" x-on:click="toggle()" data-bs-lazy-retry aria-haspopup="dialog" aria-expanded="false" x-bind:aria-expanded="open ? 'true' : 'false'"
                        aria-pressed="{{ $vRange->key === 'custom' ? 'true' : 'false' }}" class="{{ $vRange->key === 'custom' ? $vChipOn : $vChipOff }}">
                    <x-bs-admin::icon name="ri-calendar-2" class="size-ic" />{{ __('dash.ch_pick') }}
                </button>
                <div x-ref="pop" x-show="open" x-cloak x-trap.noreturn="$drawn(open && !away)" x-on:keydown.escape.window="open && close()" x-on:pointerdown.outside="open && $event.button === 0 && (away = true)" x-on:pointercancel.outside="away = false" x-on:contextmenu.outside="away = false" x-on:focusin="away = false" x-on:click.outside="leave($event)" role="dialog" aria-label="{{ __('dash.ch_pop') }}"
                     data-from="{{ $viewsFrom !== '' ? $viewsFrom : max($vMin, $vRange->from->toDateString()) }}" data-to="{{ $viewsTo !== '' ? $viewsTo : $vRange->to->toDateString() }}"
                     data-both="{{ __('dash.ch_err_both') }}" data-order="{{ __('dash.ch_err_order') }}" data-lost="{{ __('admin.nav_loading.failed_text') }}" data-lost-icon="{{ $vLostIcon }}" data-close="{{ __('admin.close') }}"
                     class="absolute right-4 top-[calc(100%-4px)] z-30 flex w-[min(300px,calc(100cqw-32px))] flex-col gap-3 rounded-md border border-border-strong bg-surface p-3.5 shadow-[0_10px_30px_rgb(20_22_30/.16)]">
                    <div class="{{ $tt }}">{{ __('dash.ch_pop') }}</div>
                    <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,calc(7.5rem+var(--user-text-boost)*8)),1fr))] gap-2.5">
                        <label class="flex min-w-0 flex-col gap-1 text-small font-medium text-text">{{ __('dash.ch_from') }}
                            <input type="date" x-model="from" x-on:change="err = ''" min="{{ $vMin }}" max="{{ $vMax }}" class="field w-full min-w-0 rounded border border-border-input bg-surface px-2 text-text"></label>
                        <label class="flex min-w-0 flex-col gap-1 text-small font-medium text-text">{{ __('dash.ch_to') }}
                            <input type="date" x-model="to" x-on:change="err = ''" min="{{ $vMin }}" max="{{ $vMax }}" class="field w-full min-w-0 rounded border border-border-input bg-surface px-2 text-text"></label>
                    </div>
                    <div class="{{ $ts }}" role="status" data-hint="{{ $vHint }}" x-text="err || $el.dataset.hint">{{ $vHint }}</div>
                    <div class="flex flex-wrap justify-end gap-2">
                        <x-bs-admin::button variant="outline" color="neutral" x-on:click="close()">{{ __('dash.ch_cancel') }}</x-bs-admin::button>
                        <x-bs-admin::button x-on:click="apply()" x-bind:aria-disabled="busy ? 'true' : null">{{ __('dash.ch_apply') }}</x-bs-admin::button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="min-w-0 p-4">
        {{-- Another range, or «Thử lại», on its way: the board's grey block. What it stands in for is only hidden from sight, so the focus stays on «Thử lại». --}}
        <div wire:loading.delay.block wire:target="{{ $vWait }}" class="hidden" aria-busy="true" data-views-wait>
            <x-bs-admin::sr-live>{{ __('dash.ch_loading') }}</x-bs-admin::sr-live>
            <span aria-hidden="true" class="block h-[180px] rounded bg-surface-hover"></span>
        </div>
        <div wire:loading.delay.class="sr-only" wire:target="{{ $vWait }}" class="flex min-w-0 flex-col gap-4">
            @if ($vData === null)
                <div class="flex flex-col items-start gap-2.5 py-2">
                    <p role="alert" class="flex items-start gap-1.5 text-small leading-normal text-danger-text">
                        <x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-ic shrink-0" /><span>{{ __('dash.ch_error') }}</span>
                    </p>
                    <x-bs-admin::button variant="outline" color="neutral" wire:click="retry('chart')" wire:loading.attr="aria-disabled" wire:target="retry('chart')" class="max-w-full shrink-0">
                        <x-bs-admin::icon name="ri-refresh" class="size-ic" /><span>{{ __('dash.retry') }}</span>
                    </x-bs-admin::button>
                </div>
            @elseif ($vFig === null)
                <div class="flex flex-col items-start gap-2.5 py-2">
                    <span class="inline-flex size-9 shrink-0 items-center justify-center rounded-md bg-surface-hover text-text-muted" aria-hidden="true"><x-bs-admin::icon name="ri-bar-chart-2" class="size-[calc(1.125rem+var(--user-text-boost))]" /></span>
                    {{-- «not one yet» only while every day since counting began is still kept --}}
                    <div class="{{ $tt }}">{{ __($vData['pruned'] ? 'dash.ch_empty_kept' : 'dash.ch_empty', ['days' => PageViewDaily::KEEP_DAYS]) }}</div>
                    <div class="{{ $ts }}">{{ __($vData['pruned'] ? 'dash.ch_empty_kept_sub' : 'dash.ch_empty_sub') }}</div>
                </div>
            @elseif ($vFig->total === 0)
                <div class="flex flex-col items-start gap-2.5 py-2" data-views-zero>
                    <span class="inline-flex size-9 shrink-0 items-center justify-center rounded-md bg-surface-hover text-text-muted" aria-hidden="true"><x-bs-admin::icon name="ri-bar-chart-2" class="size-[calc(1.125rem+var(--user-text-boost))]" /></span>
                    <div class="{{ $tt }}">{{ __($vFig->allBefore ? 'dash.ch_before' : 'dash.ch_zero') }}</div>
                    <div class="{{ $ts }}">{{ __(match (true) { $vFig->allBefore => 'dash.ch_before_sub', $vFig->someBefore => 'dash.ch_zero_since', $vData['oldest'] > $vRange->from->toDateString() => 'dash.ch_zero_other', $vRange->monthly() => 'dash.ch_zero_year', default => 'dash.ch_zero_sub' }, ['day' => $vSince]) }}</div>
                </div>
            @else
                @php
                    $full = fn (int $n): string => StatCards::full($n, $locale);
                    $scale = $vFig->scale;
                    $ticks = $scale->ticks();
                    $avg = $scale->average($vFig->average);
                    $n = count($vFig->columns);
                    $top = $vFig->columns[$vFig->highest]['name'];
                    $each = $n <= ViewsFigure::FIGURES;
                    // the box a day stands in: the board's 7px a character and 10 more, or the text's own width at a larger size
                    $names = array_column($vFig->columns, 'tick');
                    $len = max(array_map(mb_strlen(...), $names));
                    $em = max(array_map(fn (string $t): float => 0.6 * mb_strlen($t) + 0.4 * (mb_strwidth($t) - mb_strlen($t)), $names));
                    $axis = 'absolute right-0 translate-y-1/2 whitespace-nowrap text-caption leading-[1.3] text-text-muted';
                    // 10px between columns wider than 52, 4 between narrower ones; past 12 columns 3 or 1 (100% is the plot's width)
                    [$wide, $far, $near] = $each ? [52, 10, 4] : [14, 3, 1];
                @endphp
                {{-- A new range or new numbers are a new drawing (wire:key); a redraw of the screen leaves this one alone. --}}
                <div wire:key="tq-chart-{{ md5($vDays.$views['today']->toDateString().json_encode($vData).$locale) }}" wire:ignore x-ignore data-bs-lazy="bsViewsChart" x-data="bsViewsChart"
                     role="img" aria-label="{{ trans_choice('dash.ch_aria_'.$vBy, $n, ['range' => $vDays, 'cols' => $n, 'max' => $full($vFig->max()), 'when' => $top, 'avg' => $avg, 'wo' => $vWithout, 'total' => $full($vFig->total)]) }}{{ $vSaysSince ? __('dash.ch_aria_since', ['day' => $vSince]) : '' }}{{ $vFig->striped ? __('dash.ch_aria_part_'.$vBy) : '' }}"
                     class="group/ch grid min-w-0 grid-cols-[minmax(44px,auto)_minmax(0,1fr)] gap-x-2" data-all="0" @if ($each) data-each @endif
                     style="--n:{{ $n }};--g:clamp({{ $near }}px,(100% - {{ $wide * $n }}px)*99,{{ $far }}px);--w:max({{ $len * 7 + 10 }}px,{{ round($em, 2) }}em)">
                    <div class="relative h-[180px]" aria-hidden="true">
                        {{-- the longest number keeps the column wide enough at the larger text sizes --}}
                        <span class="invisible block h-0 overflow-hidden whitespace-nowrap text-caption">{{ $ticks[0]['label'] }}<br>{{ $ticks[1]['label'] }}</span>
                        @foreach ($ticks as $k)
                            <span class="{{ $axis }}" style="bottom:{{ $k['at'] }}px">{{ $k['label'] }}</span>
                        @endforeach
                    </div>
                    <div class="relative flex h-[180px] min-w-0 items-end [column-gap:var(--g)]" aria-hidden="true" data-plot>
                        @foreach ($ticks as $k)
                            <div class="absolute inset-x-0 h-0 border-t border-border" style="bottom:{{ $k['at'] }}px"></div>
                        @endforeach
                        {{-- the average, on the side away from the highest column; not drawn when every column has its figure --}}
                        <div class="pointer-events-none absolute inset-x-0 z-2 h-0 border-t border-dashed border-text-muted group-data-[all=1]/ch:hidden" style="bottom:{{ $scale->at($vFig->average) }}px">
                            <span class="{{ $vFig->highest >= $n / 2 ? 'left-0' : 'right-0' }} absolute bottom-[3px] whitespace-nowrap rounded-[3px] bg-surface px-1 text-caption font-semibold leading-[1.3] text-text-muted">{{ __('dash.ch_avg_'.$vBy, ['n' => $avg]) }}</span>
                        </div>
                        @foreach ($vFig->columns as $i => $col)
                            <div class="relative z-1 flex h-full min-w-0 flex-[1_1_0] flex-col items-center justify-end gap-1" data-col title="{{ trans_choice('dash.ch_'.($col['pre'] ? 'unc' : ($col['part'] ? 'part_'.$vBy : 'col')), $col['views'], ['when' => $col['name'], 'n' => $full($col['views'])]) }}">
                                @if (! $col['pre'] && ($each || $i === $vFig->highest))
                                    {{-- over the middle of its column; at the two ends a figure wider than the column grows inwards, never out of the plot --}}
                                    <div class="{{ $n > 1 && $i === 0 ? 'w-max min-w-full self-start ' : ($n > 1 && $i === $n - 1 ? 'w-max min-w-full self-end ' : '') }}flex justify-center">
                                        <span data-fig class="{{ $i === $vFig->highest ? '' : 'invisible group-data-[all=1]/ch:visible ' }}whitespace-nowrap text-caption font-semibold leading-[1.3] text-text-strong">{{ $scale->label($col['views']) }}</span>
                                    </div>
                                @endif
                                @if ($col['pre'])
                                    <div class="w-full max-w-[34px] border-t-2 border-dashed border-text-muted" data-k="pre"></div>
                                @else
                                    <div class="{{ $col['part'] ? 'bg-[repeating-linear-gradient(135deg,var(--color-primary-text)_0_3px,transparent_3px_6px)] shadow-[inset_0_0_0_1.5px_var(--color-primary-text)]' : 'bg-primary-text' }} w-full max-w-[34px] rounded-t-[3px] forced-colors:border forced-colors:border-[CanvasText]" @if ($col['part']) data-k="part" @endif style="height:{{ $scale->column($col['views']) }}px"></div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="relative col-start-2 mt-1.5 h-[18px] text-caption" aria-hidden="true">
                        @foreach ($vFig->columns as $i => $col)
                            <span data-day @if ($i === 0 || $i === $n - 1) data-on @endif style="--i:{{ $i }}"
                                  class="invisible absolute top-0 left-[clamp(0px,calc((100%+var(--g))*var(--i)/var(--n)+(100%-(var(--n)-1)*var(--g))/var(--n)/2-var(--w)/2),calc(100%-var(--w)))] w-(--w) whitespace-nowrap text-center leading-[18px] text-text-muted data-on:visible">{{ $col['tick'] }}</span>
                        @endforeach
                    </div>
                </div>
                <div class="flex flex-wrap gap-x-4 gap-y-1 text-small text-text-muted">
                    <span>{!! trans_choice('dash.ch_sum_max', $vFig->max(), ['n' => $vBold($scale->label($vFig->max())), 'when' => e($top)]) !!}</span>
                    <span>{!! __('dash.ch_sum_avg_'.$vBy, ['n' => $vBold($avg), 'wo' => e($vWithout)]) !!}</span>
                    <span>{!! trans_choice('dash.ch_sum_all', $vFig->total, ['n' => $vBold(StatCards::compact($vFig->total, $locale))]) !!}</span>
                </div>
            @endif
            @if ($vNotes !== [])
                <ul class="mt-2.5 grid list-disc gap-1 pl-[18px] text-small leading-normal text-text-muted [overflow-wrap:anywhere]">
                    @foreach ($vNotes as $note)
                        <li>{{ $note }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</section>
