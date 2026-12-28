@props([
    'locales' => [],
    'has' => [],
    'source' => null,
    'name' => '',
    'href' => null,
    'run' => null,
    'why' => null,
    'show' => 'true',
    'only' => null,
    'view' => false,
    'note' => true,
    'part' => 'all',
    'unpublished' => [],
])
@php
    // A record's language versions in its meta line, as one piece: the "Chưa dịch: Anh" note (shown
    // whenever a translation is missing, whatever the member's column choice) and a chip per site
    // locale, each named by its short language name. A member who may edit gets each chip as a link
    // to that locale's editor (`href`, a closure taking the locale); otherwise the chip opens a small
    // note saying why (`why`). The source locale carries a star; a missing one, the source included,
    // is drawn dashed (with a "+" when it can be added) and named in the note. `show` is the Alpine
    // expression of the member's column choice: off hides the chips that have content (below 600 all
    // chips; the note stays). With more than four locales the chips give way to one summary button,
    // shown with the column choice like the chips, which opens a menu of the versions; the note
    // still shows whenever something is missing. A single-language site shows nothing.
    // A screen that edits in place passes `run` instead of `href`: a closure taking the locale and
    // giving the Alpine call that opens that version, so each chip (and menu row) is a button.
    // `note` false leaves the "Chưa dịch" note out (a record in the Trash); `part="note"` draws that note alone,
    // as its own last item of the meta line (the card), the other call drawing the chips and the note in front of them.
    // A screen that opens only some versions passes `only` (the locales that open): every other chip is a
    // locked one saying `why`, never a link.
    // `unpublished`: languages of a live record whose version visitors cannot open yet, said before the
    // "Chưa dịch" note in the same element, whatever the column choice.
    // `view` is for a member who may read but not change: the versions that open are named «Xem bản …».
    $locales = array_values($locales);
    $has = array_values($has);
    $canAny = $href instanceof \Closure || $run instanceof \Closure;
    $canEdit = fn (string $lc): bool => $canAny && ($only === null || in_array($lc, $only, true));
    $anyLocked = collect($locales)->contains(fn (string $lc): bool => ! $canEdit($lc));
    // Short name ("Anh"), the name inside a sentence ("tiếng Anh") and on its own ("Tiếng Anh");
    // a locale without a short name reads as its upper-case code.
    $short = fn (string $lc): string => \App\Modules\Admin\Support\LangName::short($lc);
    $langLow = fn (string $lc): string => __('entries.lang_inline', ['name' => $short($lc)]);
    $langName = function (string $lc) use ($langLow): string {
        if (\Illuminate\Support\Facades\Lang::has('entries.language_'.$lc)) {
            return __('entries.language_'.$lc);
        }
        $n = $langLow($lc);

        return mb_strtoupper(mb_substr($n, 0, 1)).mb_substr($n, 1);
    };
    $list = function (array $names): string {
        $last = array_pop($names);

        return $names === [] ? (string) $last : __('entries.lc_list', ['rest' => implode(', ', $names), 'last' => $last]);
    };
    $missing = array_values(array_filter($locales, fn (string $lc): bool => ! in_array($lc, $has, true)));
    $summary = count($locales) > 4;
    $unpublished = array_values($unpublished);
    $unpubWhy = implode(' ', array_map(fn (string $lc): string => __('entries.lc_unpublished_why', ['lang' => $langLow($lc)]), $unpublished));
    $unpubNote = __('entries.lc_unpublished_note', ['names' => implode(', ', array_map($short, $unpublished))]);
    // 'src' is the source with content; a source without content is 'empty' like any missing one
    // (it keeps its star, see $isSrc).
    $state = fn (string $lc): string => ! in_array($lc, $has, true) ? 'empty' : ($lc === $source ? 'src' : 'full');
    $isSrc = fn (string $lc): bool => $lc === $source;
    $stKey = fn (string $lc): string => match (true) {
        $state($lc) === 'src' => 'source',
        $state($lc) === 'full' => 'has',
        $isSrc($lc) => 'source_missing',
        default => 'missing',
    };
    $Js = \Illuminate\Support\Js::class;
@endphp
@if (count($locales) > 1 && $part === 'note')
    @if ($unpublished !== [])
        <span class="list-m" data-for="lmiss">
            <span class="list-lmiss" role="note" title="{{ $unpubWhy }}" aria-label="{{ $unpubWhy }}">
                <x-bs-admin::icon name="ri-translate-2" class="size-ic-sm shrink-0 list-lmiss-i" />
                <span>{{ $unpubNote }}</span>
            </span>
        </span>
    @endif
    @if ($missing !== [] && $note)
        @php $tailLabel = __('entries.lc_missing', ['lang' => $list(array_map($langLow, $missing))]); @endphp
        <span class="list-m" data-for="lmiss">
            <span class="list-lmiss" role="note" title="{{ $tailLabel }}" aria-label="{{ $tailLabel }}">
                <x-bs-admin::icon name="ri-translate-2" class="size-ic-sm shrink-0 list-lmiss-i" />
                <span>{{ __('entries.lc_missing_note', ['names' => implode(', ', array_map($short, $missing))]) }}</span>
            </span>
        </span>
    @endif
@elseif (count($locales) > 1)
    <span class="list-m" data-for="langs" data-guide="row-langs"@if ($missing === [] && $unpublished === []) x-show="{{ $show }}"@endif>
        <span class="list-lcs">
            @if ($unpublished !== [])
                <span class="list-lmiss" role="note" title="{{ $unpubWhy }}" aria-label="{{ $unpubWhy }}">
                    <x-bs-admin::icon name="ri-translate-2" class="size-ic-sm shrink-0 list-lmiss-i" />
                    <span>{{ $unpubNote }}</span>
                </span>
            @endif
            @if ($missing !== [] && $note)
                @php $missLabel = __('entries.lc_missing', ['lang' => $list(array_map($langLow, $missing))]); @endphp
                <span class="list-lmiss" role="note" title="{{ $missLabel }}" aria-label="{{ $missLabel }}">
                    <x-bs-admin::icon name="ri-translate-2" class="size-ic-sm shrink-0 list-lmiss-i" />
                    <span>{{ __('entries.lc_missing_note', ['names' => implode(', ', array_map($short, $missing))]) }}</span>
                </span>
            @endif

            @if ($summary)
                @php
                    $sum = $missing === []
                        ? __('entries.lc_sum_full', ['count' => count($locales)])
                        : (count($missing) <= 2
                            ? __('entries.lc_sum_few', ['count' => count($missing), 'langs' => implode(', ', array_map($langLow, $missing))])
                            : __('entries.lc_sum_many', ['count' => count($missing)]));
                    $stText = fn (string $lc): string => __('entries.lc_st_'.$stKey($lc));
                    $sumTip = collect($locales)->map(fn (string $lc): string => __('entries.lc_tip_item', ['lang' => $langName($lc), 'state' => $stText($lc)]))->implode(' · ');
                @endphp
                <span class="list-lsw" x-show="{{ $show }}"
                    x-data="{ open: false, close(back) { this.open = false; if (back) { this.$refs.sum.focus() } } }"
                    x-on:click.outside="open = false" x-on:keydown.escape.prevent.stop="close(true)" x-on:bs-nav-start.window="open && close($el.contains(document.activeElement))">
                    <button type="button" class="list-lsum" data-ok="{{ $missing === [] ? '1' : '0' }}" x-ref="sum"
                        title="{{ $sumTip }}" aria-label="{{ __('entries.lc_sum_aria', ['title' => $name, 'sum' => $sum]) }}"
                        aria-haspopup="menu" aria-expanded="false" x-bind:aria-expanded="open.toString()"
                        x-on:click="open = ! open; open && $nextTick(() => $focus.within($refs.menu).first())">
                        <x-bs-admin::icon :name="$missing === [] ? 'ri-checkbox-circle' : 'ri-error-warning'" class="size-ic shrink-0 list-lsum-i" />
                        <span>{{ $sum }}</span>
                    </button>
                    <div class="list-menu list-lmenu" x-show="open" x-cloak>
                        <p class="list-lmh" aria-hidden="true">{{ __('entries.lc_menu_head') }}</p>
                        <div x-ref="menu" role="menu" aria-label="{{ __('entries.lc_menu_label', ['title' => $name]) }}"
                            x-on:keydown.down.prevent="$focus.within($refs.menu).wrap().next()" x-on:keydown.up.prevent="$focus.within($refs.menu).wrap().prev()"
                            x-on:keydown.home.prevent="$focus.within($refs.menu).first()" x-on:keydown.end.prevent="$focus.within($refs.menu).last()"
                            x-on:keydown.tab="window.bsMenu.leave($event, $refs.menu, () => close(true))">
                            @foreach ($locales as $lc)
                                @php $s = $state($lc); @endphp
                                @if ($run instanceof \Closure && $canEdit($lc))
                                    <button type="button" role="menuitem" class="list-mi" x-on:click="close(false); {{ $run($lc) }}">
                                        <span class="list-mi-tx">{{ $langName($lc) }} <span class="list-mi-st">{{ $stText($lc) }}</span></span>
                                        <span class="list-mi-act">{{ $s === 'empty' ? __('entries.add_translation') : __($view ? 'admin.view' : 'entries.edit_action') }}</span>
                                    </button>
                                @elseif ($canEdit($lc))
                                    <a href="{{ $href($lc) }}" wire:navigate role="menuitem" class="list-mi" x-on:click="close(false)">
                                        <span class="list-mi-tx">{{ $langName($lc) }} <span class="list-mi-st">{{ $stText($lc) }}</span></span>
                                        <span class="list-mi-act">{{ $s === 'empty' ? __('entries.add_translation') : __($view ? 'admin.view' : 'entries.edit_action') }}</span>
                                    </a>
                                @else
                                    <button type="button" role="menuitem" aria-disabled="true" class="list-mi">
                                        <span class="list-mi-tx">{{ $langName($lc) }} <span class="list-mi-st">{{ $stText($lc) }}</span></span>
                                    </button>
                                @endif
                            @endforeach
                        </div>
                        @if ($anyLocked && $why)
                            <p class="list-lmw"><x-bs-admin::icon name="ri-lock" class="size-ic-sm shrink-0 list-lmw-i" /> {{ $why }}</p>
                        @endif
                    </div>
                </span>
            @else
                <span class="list-lcg" x-bind:data-off="({{ $show }}) ? null : ''"
                    @if ($anyLocked) x-data="{ pop: null }" x-on:click.outside="pop = null" x-on:keydown.tab="pop = null" x-on:bs-nav-start.window="pop = null"
                        x-on:keydown.escape.stop="if (pop) { const c = pop; pop = null; $refs['lc_' + c].focus() }" @endif>
                    @foreach ($locales as $lc)
                        @php
                            $s = $state($lc);
                            $lang = $langLow($lc);
                        @endphp
                        @if ($canEdit($lc))
                            @php
                                $tip = $s === 'empty'
                                    ? __($isSrc($lc) ? 'entries.lc_add_tip_source' : 'entries.lc_add_tip', ['lang' => $lang])
                                    : __(($view ? 'entries.lc_view' : 'entries.lc_edit').($s === 'src' ? '_source' : ''), ['lang' => $lang]);
                                $aria = __('entries.lc_named', ['label' => $s === 'empty' ? __($isSrc($lc) ? 'entries.lc_add_source' : 'entries.lc_add', ['lang' => $lang]) : $tip, 'title' => $name]);
                            @endphp
                            @if ($run instanceof \Closure)
                                <button type="button" x-on:click="{{ $run($lc) }}" class="list-lc" data-s="{{ $s }}" @if ($s === 'empty') data-add @endif
                                    title="{{ $tip }}" aria-label="{{ $aria }}">{{ $short($lc) }}@if ($isSrc($lc))<x-bs-admin::icon name="ri-star-fill" class="size-[calc(0.75rem+var(--user-text-boost))] shrink-0 list-lc-star" />@endif</button>
                            @else
                                <a href="{{ $href($lc) }}" wire:navigate class="list-lc" data-s="{{ $s }}" @if ($s === 'empty') data-add @endif
                                    title="{{ $tip }}" aria-label="{{ $aria }}">{{ $short($lc) }}@if ($isSrc($lc))<x-bs-admin::icon name="ri-star-fill" class="size-[calc(0.75rem+var(--user-text-boost))] shrink-0 list-lc-star" />@endif</a>
                            @endif
                        @else
                            @php
                                $what = $s === 'empty'
                                    ? __($isSrc($lc) ? 'entries.lc_missing_source' : 'entries.lc_missing', ['lang' => $lang])
                                    : __($s === 'src' ? 'entries.lc_has_source' : 'entries.lc_has', ['lang' => $langName($lc)]);
                                $label = __('entries.lc_reason', ['state' => $what, 'why' => $why]);
                            @endphp
                            <button type="button" class="list-lc" data-s="{{ $s }}" x-ref="lc_{{ $lc }}"
                                title="{{ $label }}" aria-label="{{ $label }}" aria-expanded="false"
                                x-bind:aria-expanded="(pop === {{ $Js::from($lc) }}).toString()"
                                x-on:click="pop = pop === {{ $Js::from($lc) }} ? null : {{ $Js::from($lc) }}">{{ $short($lc) }}@if ($isSrc($lc))<x-bs-admin::icon name="ri-star-fill" class="size-[calc(0.75rem+var(--user-text-boost))] shrink-0 list-lc-star" />@endif</button>
                        @endif
                    @endforeach

                    @if ($anyLocked)
                        @foreach (collect($locales)->reject($canEdit) as $lc)
                            @php
                                $head = $isSrc($lc) ? __('entries.lc_pop_source', ['lang' => $langName($lc)]) : $langName($lc);
                            @endphp
                            <span class="list-menu list-pop" role="group" aria-label="{{ $head }}" x-show="pop === {{ $Js::from($lc) }}" x-cloak>
                                <span class="list-pop-h">{{ $head }}</span>
                                <span class="list-pop-t">{{ __('entries.lc_state_'.$stKey($lc)) }}</span>
                                @if ($why)
                                    <span class="list-pop-w"><x-bs-admin::icon name="ri-lock" class="size-ic-sm shrink-0 list-lmw-i" /> {{ $why }}</span>
                                @endif
                            </span>
                        @endforeach
                    @endif
                </span>
            @endif
        </span>
    </span>
@endif
