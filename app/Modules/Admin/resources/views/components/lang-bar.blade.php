@props([
    'langs' => [],
    'manage' => null,
    'focus' => null,
    'pick' => null,
    'aiLines' => [],
    'busy' => false,
    'sourceNote' => null,
])
@php
    // The language bar of an editor that writes one version per language (board 07 «Bài viết / Trang —
    // trình sửa», the same bar on board 09 for products): which version is open and the state of every
    // version (App\Modules\Admin\Support\LangBar), and the way to another one.
    //
    // $langs: LangBar::items() — one per enabled language, `current` the version open. Each opens with
    // its own link (wire:navigate), so a version with unsaved changes asks first through the page's
    // shared unsaved-changes dialog, in the words of a switch (data-ud-*). $manage: the site's
    // languages settings, or null for a member who may not change them. $focus: the id of the field
    // that takes the focus when a version has been opened from this bar.
    //
    // $pick: a page that holds every language in one form (the Settings pages, board 01) switches the
    // language in place instead: each language is a button calling this Livewire method with its code,
    // and nothing is left unsaved by the switch. An item may then carry its own words: `state` (its
    // state's name) and `fields` (how much of it is filled). The `note` slot replaces the line under the
    // bar (empty: no line), the `row` slot adds to the bar's row before its count. $sourceNote: the page's
    // own sentence for that line while the source version is open (null: the bar's).
    //
    // The `actions` slot goes on the bar's right side, before the count (the content editor's «Dịch sang N
    // ngôn ngữ» and «Còn N từ AI»). A version AI made and nobody saved since is `ai` («AI vừa dịch — chưa
    // kiểm»): its line says so, and $aiLines (the report of that translation) follow it.
    //
    // The `fill` slot goes first in the panel's foot, before «Quản lý ngôn ngữ» (board 01 «Nút liên hệ nổi»:
    // «Dịch N bản còn thiếu»); it needs $manage, which draws that foot.
    //
    // The `under` slot is a line of the page's own between the bar's row and the line under it.
    //
    // $busy: the page runs «Dịch sang N ngôn ngữ» / «Dịch bản X» (board 07): its Alpine scope holds `aiPending`,
    // the languages whose part is queued or running. Each such version (never the source) shows «Đang dịch…»
    // — accent dot, that state in its tip / aria-label, aria-busy, its row in the panel, the chip when it is
    // the open one — until its part is done, failed or cancelled. Off: nothing here reads `aiPending`.
    //
    // Wide: one pill per language (a status dot, the name, a star on the source), the open version's
    // state, then how many versions are complete. When the pills do not all fit, the last ones
    // (never the source nor the open one) give way to «+N», which opens the panel of every version;
    // when even those two do not fit, below 700px of bar, or with more than ten languages, one
    // selector naming the open version opens the same panel. The panel lists every version with its
    // state and filled fields, a search box from six languages, and «Quản lý ngôn ngữ». The line
    // under the bar says what to do with the open version. Behaviour: resources/js/admin-lang-bar.js.
    $langs = array_values($langs);
    $cur = collect($langs)->firstWhere('current', true) ?? ($langs[0] ?? null);
@endphp
@if ($cur !== null && count($langs) > 1)
    @php
        $Js = \Illuminate\Support\Js::class;
        $source = collect($langs)->firstWhere('source', true) ?? $cur;
        $full = count(array_filter($langs, fn (array $l): bool => $l['done'] >= $l['total']));
        $short = count(array_filter($langs, fn (array $l): bool => ! $l['source'] && $l['done'] < $l['total']));
        $state = fn (array $l): string => $l['state'] ?? __('admin.lb.k_'.$l['kind']);
        $fields = fn (array $l): string => $l['fields'] ?? __('admin.lb.fields', ['done' => $l['done'], 'total' => $l['total']]);
        $tip = fn (array $l, ?string $as = null): string => __('admin.lb.pill_tip', ['lang' => $l['label'], 'state' => $as ?? $state($l), 'fields' => $fields($l)])
            .($l['public'] ? '' : ' · '.__('admin.lb.not_public'));
        $wait = __('admin.lb.k_busy');
        // the languages a running AI part can be on: every version but the source
        $pend = fn (array $l): string => 'aiPending.includes('.$Js::from($l['code']).')';
        $when = fn (array $l, string $then, string $else): string => $pend($l).' ? '.$Js::from($then).' : '.$Js::from($else);
        $noteText = match ($cur['kind']) {
            'source' => $sourceNote ?? __('admin.lb.n_source', ['lang' => \App\Modules\Admin\Support\LangName::short($cur['code'])]).($short > 0 ? ' '.__('admin.lb.n_source_missing', ['count' => $short]) : ''),
            'stale' => __('admin.lb.n_stale', ['lang' => $cur['label']]),
            'ai' => __('admin.lb.n_ai', ['lang' => $cur['label'], 'source' => $source['label']]),
            'empty' => $cur['source'] ? __('admin.lb.n_partial', ['lang' => $cur['label'], 'count' => $cur['total']]) : __('admin.lb.n_empty', ['lang' => $cur['label'], 'source' => $source['label']]),
            'partial' => __('admin.lb.n_partial', ['lang' => $cur['label'], 'count' => $cur['total'] - $cur['done']]),
            default => ! $cur['public'] ? __('admin.lb.n_saved_hidden', ['lang' => $cur['label']]) : __($cur['live'] ? 'admin.lb.n_saved_live' : 'admin.lb.n_saved', ['lang' => $cur['label']]),
        };
        $tone = match ($cur['kind']) { 'stale' => 'danger', 'empty', 'partial' => 'warning', 'ai' => 'info', default => 'plain' };
        $noteIcon = match ($cur['kind']) { 'source' => 'ri-star-fill', 'stale', 'partial' => 'ri-error-warning', 'empty' => 'ri-translate-2', 'ai' => 'ri-sparkling-2', default => 'ri-checkbox-circle' };
        $aiLines = $cur['kind'] === 'ai' ? array_values(array_filter($aiLines, is_string(...))) : [];
        // A narrow bar shows the note's first part and «Xem thêm» (the board's short note).
        $noteHead = preg_match('/\s—\s|\.(\s|$)/u', $noteText, $m, PREG_OFFSET_CAPTURE) === 1 ? substr($noteText, 0, $m[0][1]) : $noteText;
        $noteFolds = trim($noteHead) !== '' && rtrim(trim($noteHead), '.') !== rtrim(trim($noteText), '.');
        $compact = count($langs) > \App\Modules\Admin\Support\LangBar::PILLS_MAX;
        $search = count($langs) >= \App\Modules\Admin\Support\LangBar::SEARCH_FROM;
        $switch = fn (array $l): array => \App\Modules\Admin\Support\LangBar::switchWords($cur['label'], $l['label']);
        // what a language does when chosen: its version's page (a link), or the switch in place ($pick)
        $go = fn (array $l, string $close): \Illuminate\View\ComponentAttributeBag => new \Illuminate\View\ComponentAttributeBag(match (true) {
            $l['current'] => ['x-on:click.prevent' => $close],
            $pick !== null => ['wire:click' => $pick.'('.$Js::from($l['code']).')', 'x-on:click' => 'close(false)'],
            default => ['wire:navigate' => true, 'x-on:click' => 'pick($el)', ...$switch($l)],
        });
        $tag = $pick !== null ? 'button' : 'a';
        $open = fn (array $l): string => $pick !== null ? 'button type="button"' : 'a href="'.e($l['href']).'"';
        $config = [
            'focus' => $focus,
            'compact' => $compact,
            'more' => __('admin.lb.more_aria', ['count' => '__N__']),
            'langs' => array_map(fn (array $l): array => ['code' => $l['code'], 'label' => $l['label']], $langs),
        ];
        $glyph = 'lb-g';
    @endphp
    <div class="lb" role="group" aria-label="{{ __('admin.lb.group') }}" data-lang-bar data-current="{{ $cur['code'] }}" @if ($compact) data-compact @endif
         x-ignore wire:ignore.self data-bs-lazy="bsLangBar" x-data="bsLangBar({{ $Js::from($config) }})"
         x-on:keydown.escape="if (open) { $event.stopPropagation(); close(true) }" x-on:click.outside="close(false)">
        <div class="lb-row">
            <span class="lb-ic" title="{{ __('admin.lb.icon_tip') }}"><x-bs-admin::icon name="ri-translate-2" class="{{ $glyph }}" /></span>
            <div class="lb-pills" x-ref="pills">
                @foreach ($langs as $l)
                    <{!! $open($l) !!} class="lb-pill" data-lb-pill="{{ $l['code'] }}" data-k="{{ $l['kind'] }}" @if ($l['source'] || $l['current']) data-keep @endif
                       title="{{ $tip($l) }}" aria-label="{{ $tip($l) }}" x-bind:hidden="cut.includes({{ $Js::from($l['code']) }})"
                       @if ($l['current']) aria-current="true" @endif
                       @if ($busy && ! $l['source'])
                           x-bind:data-k="{{ $when($l, 'busy', $l['kind']) }}" x-bind:title="{{ $when($l, $tip($l, $wait), $tip($l)) }}"
                           x-bind:aria-label="{{ $when($l, $tip($l, $wait), $tip($l)) }}" x-bind:aria-busy="{{ $pend($l) }} ? 'true' : null"
                       @endif
                       {{ $go($l, 'close(false)') }}>
                        <span class="lb-dot" data-k="{{ $l['kind'] }}" @if ($busy && ! $l['source']) x-bind:data-k="{{ $when($l, 'busy', $l['kind']) }}" @endif aria-hidden="true"></span>
                        <span class="lb-nm">{{ $l['label'] }}</span>
                        @if ($l['source'])
                            <span class="lb-star" title="{{ __('admin.lb.source_tip') }}"><x-bs-admin::icon name="ri-star-fill" class="{{ $glyph }}" /></span>
                        @endif
                    </{{ $tag }}>
                @endforeach
            </div>
            <div class="lb-anchor" x-ref="anchor" x-on:focusout="leave($event)">
                <button type="button" class="lb-sel" x-ref="sel" title="{{ __('admin.lb.sel_tip') }}" aria-label="{{ __('admin.lb.sel_aria', ['lang' => $cur['label']]) }}"
                        aria-haspopup="dialog" aria-controls="lb-panel" aria-expanded="false" x-bind:aria-expanded="open ? 'true' : 'false'"
                        x-on:click="toggle($el)" x-on:keydown.down.prevent="show($el)">
                    <span class="lb-dot" data-k="{{ $cur['kind'] }}" @if ($busy && ! $cur['source']) x-bind:data-k="{{ $when($cur, 'busy', $cur['kind']) }}" @endif aria-hidden="true"></span>
                    <span class="lb-sel-nm">{{ $cur['label'] }}</span>
                    <span class="lb-sel-cd" aria-hidden="true">{{ strtoupper($cur['code']) }}</span>
                    @if ($cur['source'])
                        <span class="lb-star" title="{{ __('admin.lb.source_tip') }}"><x-bs-admin::icon name="ri-star-fill" class="{{ $glyph }}" /></span>
                    @endif
                    <x-bs-admin::icon name="ri-arrow-down-s" class="{{ $glyph }} lb-chev" />
                </button>
                <button type="button" class="lb-more" x-ref="more" hidden x-bind:hidden="over === 0" title="{{ __('admin.lb.more_tip') }}"
                        x-bind:aria-label="moreLabel()" aria-haspopup="dialog" aria-controls="lb-panel" aria-expanded="false" x-bind:aria-expanded="open ? 'true' : 'false'"
                        x-on:click="toggle($el)" x-on:keydown.down.prevent="show($el)">
                    <span x-text="'+' + over"></span>
                    <x-bs-admin::icon name="ri-arrow-down-s" class="{{ $glyph }} lb-chev" />
                </button>
                <x-bs-admin::lang-panel class="lb-panel" id="lb-panel" :label="__('admin.lb.panel')" x-ref="panel" x-show="open" x-cloak :none="$search ? '! anyHit()' : null">
                    <div class="lb-ph">
                        <span class="lb-ph-t">{{ __('admin.lb.panel_head') }}</span>
                        <span class="lb-ph-n">{{ __('admin.lb.panel_full', ['done' => $full, 'total' => count($langs)]) }}</span>
                    </div>
                    @if ($search)
                        <label class="lb-search" data-focus-wrap>
                            <x-bs-admin::icon name="ri-search" class="{{ $glyph }}" />
                            <input type="search" class="border-0 bg-transparent p-0" x-ref="q" x-model="q" aria-label="{{ __('admin.lb.search_aria') }}" placeholder="{{ __('admin.lb.search') }}"
                                   autocomplete="off" x-on:keydown.down.prevent="step(1, true)">
                        </label>
                    @endif
                    <div class="lb-list" role="menu" aria-label="{{ __('admin.lb.menu') }}" x-ref="menu"
                         x-on:keydown.down.prevent="step(1)" x-on:keydown.up.prevent="step(-1)" x-on:keydown.home.prevent="edge(false)" x-on:keydown.end.prevent="edge(true)">
                        @foreach ($langs as $l)
                            <{!! $open($l) !!} role="menuitemradio" aria-checked="{{ $l['current'] ? 'true' : 'false' }}" tabindex="{{ $l['current'] ? '0' : '-1' }}"
                               @class(['lb-it', 'cursor-pointer text-start' => $pick !== null]) data-lb-row="{{ $l['code'] }}" x-show="hit({{ $Js::from($l['code']) }})"
                               {{ $go($l, 'close(true)') }}>
                                <span class="lb-dot" data-k="{{ $l['kind'] }}" @if ($busy && ! $l['source']) x-bind:data-k="{{ $when($l, 'busy', $l['kind']) }}" @endif aria-hidden="true"></span>
                                <span class="lb-it-tx">
                                    <span class="lb-it-nm">{{ $l['label'] }}</span>
                                    @php($sub = $l['public'] ? '' : ' · '.__('admin.lb.not_public'))
                                    <span class="lb-it-sub" @if ($busy && ! $l['source']) x-text="{{ $when($l, $wait.$sub, $state($l).$sub) }}" @endif>{{ $state($l) }}{{ $sub }}</span>
                                </span>
                                @if ($l['source'])
                                    <span class="lb-star" title="{{ __('admin.lb.source_tip') }}"><x-bs-admin::icon name="ri-star-fill" class="{{ $glyph }}" /></span>
                                @endif
                                <span class="lb-it-n" title="{{ $fields($l) }}">{{ $l['done'] }}/{{ $l['total'] }}</span>
                            </{{ $tag }}>
                        @endforeach
                    </div>
                    @if ($manage !== null)
                        <x-slot:foot>
                            <div class="lb-pf">
                                {{ $fill ?? '' }}
                                <a href="{{ $manage }}" wire:navigate class="lb-manage">
                                    <x-bs-admin::icon name="ri-settings-3" class="{{ $glyph }}" />
                                    <span>{{ __('admin.lb.manage') }}</span>
                                </a>
                            </div>
                        </x-slot:foot>
                    @endif
                </x-bs-admin::lang-panel>
            </div>
            <span class="lb-chip" data-k="{{ $cur['kind'] }}" @if ($busy && ! $cur['source']) x-bind:data-k="{{ $when($cur, 'busy', $cur['kind']) }}" @endif><span class="lb-dot" data-k="{{ $cur['kind'] }}" @if ($busy && ! $cur['source']) x-bind:data-k="{{ $when($cur, 'busy', $cur['kind']) }}" @endif aria-hidden="true"></span>@if ($busy && ! $cur['source'])<span x-text="{{ $when($cur, $wait, $state($cur)) }}">{{ $state($cur) }}</span>@else{{ $state($cur) }}@endif</span>
            {{ $row ?? '' }}
            <span class="lb-gap" aria-hidden="true"></span>
            @isset($actions)
                <div class="lb-act">{{ $actions }}</div>
            @endisset
            <span class="lb-div" aria-hidden="true"></span>
            <span class="lb-prog" title="{{ __('admin.lb.prog_tip', ['done' => $full, 'total' => count($langs)]) }}">
                <span class="lb-bar" aria-hidden="true"><span class="lb-fill" @if ($full === count($langs)) data-full @endif style="width: {{ (int) round($full / count($langs) * 100) }}%"></span></span>
                <span aria-hidden="true">{{ $full }}/{{ count($langs) }}</span>
                <span class="sr-only">{{ __('admin.lb.prog_tip', ['done' => $full, 'total' => count($langs)]) }}</span>
            </span>
        </div>
        {{ $under ?? '' }}
        @isset($note)
            {{ $note }}
        @else
        <div class="lb-note" id="lb-note" data-tone="{{ $tone }}" x-bind:data-open="noteOpen ? '' : null">
            <x-bs-admin::icon :name="$noteIcon" class="{{ $glyph }} lb-note-i" />
            <span class="lb-note-full">{{ $noteText }}@foreach ($aiLines as $line)<span class="lb-note-ln">{{ $line }}</span>@endforeach</span>
            @if ($noteFolds)
                <span class="lb-note-head">{{ $noteHead }}</span>
                <button type="button" class="lb-note-tg" aria-expanded="false" x-bind:aria-expanded="noteOpen ? 'true' : 'false'" aria-controls="lb-note" x-on:click="noteOpen = ! noteOpen">
                    <span x-show="! noteOpen">{{ __('admin.lb.note_more') }}</span>
                    <span x-show="noteOpen" x-cloak>{{ __('admin.lb.note_less') }}</span>
                </button>
            @endif
        </div>
        @endisset
    </div>
@endif
