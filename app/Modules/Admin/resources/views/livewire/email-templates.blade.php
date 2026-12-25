{{--
    «Mẫu thư» (design c-email-settings, the templates tab): the website's automatic mails, grouped as
    the board groups them, each with its languages and its switch or button; below, the «Hệ thống» and
    «Bắt buộc» ones in their own block. «Sửa»/«Xem» opens the editor in place of the list (the page's
    tab strip hides while it is open). The editor's text box, toolbar, variables, link box and
    unsaved-changes question are the lazy part bsEmailTpl (admin-email-template.js).
--}}
@php
    $cap = 'text-[calc(0.75rem+var(--user-text-boost))] font-bold tracking-[.04em] text-text-muted uppercase';
    $card = '@container rounded-md border border-border-strong bg-surface shadow-card';
    $sm = 'size-[min(1.25rem,calc(1rem+var(--user-text-boost)))] shrink-0';
    $xs = 'size-[min(1.5rem,calc(0.75rem+var(--user-text-boost)))] shrink-0';
    $focus = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-text';
    $gbtn = 'hit-area inline-flex min-h-control cursor-pointer items-center justify-center gap-1.5 rounded border border-border-input bg-surface px-[15px] text-[calc(0.8125rem+var(--user-text-boost))] font-semibold whitespace-nowrap text-text hover:bg-surface-hover disabled:cursor-not-allowed disabled:border-border-strong disabled:bg-surface-hover disabled:text-text-muted any-pointer-coarse:min-h-hit '.$focus;
    $editBtn = 'hit-area inline-flex min-h-control min-w-[84px] shrink-0 cursor-pointer items-center justify-center gap-1.5 rounded-md border border-border-input bg-surface px-3.5 text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-primary-text hover:bg-primary-soft any-pointer-coarse:min-h-hit '.$focus;
    $tlink = 'hit-area inline-flex shrink-0 cursor-pointer items-center gap-[5px] border-0 bg-transparent p-0 text-start text-[calc(0.75rem+var(--user-text-boost))] font-medium whitespace-nowrap text-primary-text hover:underline '.$focus;
    // the name is the one real button of the row; its ::after stretches over the name / «when» / note block (an inner control sits above it with z-10)
    $rowBtn = 'cursor-pointer border-0 bg-transparent p-0 text-start after:absolute after:inset-0 after:content-[\'\'] hover:underline '.$focus;
    $badge = [
        'sys' => ['text' => __('admin.mt_b_sys'), 'icon' => 'ri-shield-check', 'cls' => 'bg-surface-muted text-text-muted'],
        'lock' => ['text' => __('admin.mt_b_lock'), 'icon' => 'ri-lock', 'cls' => 'bg-warning-soft text-warning-text'],
    ];
    $chip = fn (bool $done): string => 'inline-flex min-w-[30px] items-center justify-center rounded px-1.5 py-0.5 text-[calc(0.75rem+var(--user-text-boost))] font-bold '
        .($done ? 'border border-success-text/35 bg-success-soft text-success-text' : 'border border-dashed border-text-faint bg-surface text-text-muted');
@endphp
{{-- The AI run (Concerns\TranslatesMailTemplates) lives on the root, so it goes on when the editor opens or
     closes: the plan, then one part after another (a template in one language each), then the stored text drawn.
     A run is drawn in one place. In the editor of the template it was started from (aiHere()): the note under the
     languages and «Dừng» in the button's place. Anywhere else: on the list by the button and under the toolbar,
     above a mail otherwise (partials/mail-ai-run).
     «Dừng» sends no further part; the one in flight is answered, counted and charged first. While the plan is still
     asked nothing is sent or charged, so the run ends at the press. A run that saved all it sent, or was stopped
     between templates, says so in a message that stays until closed; parts that were not saved, and a template left
     in part by a stop, are told in the panel instead. A template is done when all the run was to write of it is
     kept: one that misses a part is named with the languages it has, and with those it lacks only where a stop left
     it so (never where somebody else wrote it meanwhile). A part whose answer never came may have been written and
     charged: the panel says so, and the run ends. The words are the ones the server answered.
     One run at a time owns this state (aiSeq): an older one that comes back changes nothing. --}}
<div class="flex flex-col gap-3.5" x-data="{
    aiBusy: false, aiStop: false, aiDone: 0, aiTotal: 0, aiRes: null,
    aiKey: null, aiNote: null, aiParts: 0, aiKept: 0, aiSeq: 0, aiEnd: false, aiMade: [],
    aiTexts: {{ \Illuminate\Support\Js::from([
        'failed' => __('entries.ai.err_failed'), 'lost' => __('admin.mt_ai_no_reply'), 'done' => __('admin.mt_ai_done'), 'unsaved' => __('entries.ai.err_unsaved'),
        'busy' => __('entries.ai.busy'), 'run' => __('admin.mt_ai_run'),
        'stopped' => __('admin.mt_ai_stopped'), 'stoppedNone' => __('admin.mt_ai_stopped_none'), 'stoppedHalf' => __('admin.mt_ai_stopped_half'), 'stoppedMore' => __('admin.mt_ai_stopped_more'),
        'spent' => __('admin.mt_ai_spent'), 'spentLost' => __('admin.mt_ai_spent_lost'), 'one' => __('entries.ai.to_one'), 'again' => __('admin.mt_ai_stopped_again'), 'read' => __('admin.mt_ai_read'),
        'stopping' => __('admin.mt_ai_stopping'), 'stoppingSaid' => __('admin.mt_ai_stopping_said'), 'edRun' => __('admin.mt_ai_ed_run'), 'edStopping' => __('admin.mt_ai_ed_stopping'), 'edDone' => __('admin.mt_ai_ed_done'),
        'resDone' => __('admin.mt_ai_res_done'), 'resHalf' => __('admin.mt_ai_res_half'), 'resPart' => __('admin.mt_ai_res_part'), 'resMissing' => __('admin.mt_ai_res_missing'), 'resLost' => __('admin.mt_ai_res_lost'),
    ]) }},
    {{-- the result stays until closed too: it says the mails use the translation at once, and a phone shows that nowhere else --}}
    aiToast(text, error) { $dispatch('bs-toast', { text, icon: error ? 'error' : undefined, stay: true, close: {{ \Illuminate\Support\Js::from(__('admin.close')) }} }) },
    aiNum(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.') },
    aiFill(text, values) { return text.replace(/:([a-z]+)/g, (all, name) => name in values ? values[name] : all) },
    aiHere() { return this.aiKey !== null && $wire.editing === this.aiKey },
    {{-- the list counts templates, the editor of the running template the languages kept --}}
    aiRunText() {
        if (! this.aiTotal) return this.aiTexts.busy;
        if (this.aiHere()) return this.aiFill(this.aiStop ? this.aiTexts.edStopping : this.aiTexts.edRun, { done: this.aiKept, total: this.aiParts });
        return this.aiFill(this.aiStop ? this.aiTexts.stopping : this.aiTexts.run, { done: this.aiDone, total: this.aiTotal });
    },
    {{-- what a screen reader hears: the run, then what the editor's note says of it --}}
    aiSaid() { return this.aiBusy ? this.aiRunText() : (this.aiTelling() ? [this.aiNow().title, ...this.aiLines(this.aiNow())].join(' ') : '') },
    {{-- the editor's note holds until the server's text is taken again: a save, «Về mẫu gốc», another language or template --}}
    aiNow() { return this.aiNote?.version === $wire.version ? this.aiNote : null },
    aiNoteKind() { return this.aiBusy ? 'run' : this.aiNow()?.kind },
    aiTelling() { return this.aiHere() && (this.aiBusy || !! this.aiNow()) },
    {{-- the lines under a result. After a stop in the middle of a template (`next`) they lead to what is left: to the button
         on screen where it translates that (the list's after a run of the list, the editor's while the language the run
         was started from is open), else to the button of each language left, by its name --}}
    aiLines(out) {
        const next = out?.next;
        if (! next) return out?.lines ?? [];
        const here = next.run === null ? $wire.editing === null : $wire.editing === next.run && $wire.lang === next.at;
        return [...out.lines, here ? this.aiTexts.again : next.buttons, this.aiTexts.read];
    },
    {{-- a template was saved in a language (`lang`) or put back (null; '*': all of them). The panel that calls that very
         version missing, or that template translated in part, drops the sentence and keeps the reasons of the others. While
         a run goes on it is remembered, so its outcome calls no such version missing --}}
    aiStored({ key, lang }) {
        if (this.aiBusy) { this.aiMade.push({ key, lang }); return }
        const next = this.aiRes?.next;
        if (! next || (key !== '*' && (key !== next.key || (lang !== null && ! next.rest.includes(lang))))) return;
        this.aiRes = this.aiRes.lines.length ? { ...this.aiRes, title: '', next: null } : null;
    },
    aiStopPress() {
        {{-- every part is answered and the page is being drawn: nothing is left to stop --}}
        if (this.aiEnd) return;
        if (this.aiStop) { $dispatch('bs-toast', { text: this.aiTexts.stoppingSaid }); return }
        this.aiStop = true;
        if (this.aiParts) return;
        this.aiSeq++;
        this.aiBusy = false;
        this.aiBack();
        this.aiToast(this.aiTexts.stoppedNone, false);
    },
    aiDirty() { const el = $root.querySelector('[data-mt-editor]'); return el ? !! window.Alpine.$data(el).dirty : false },
    {{-- the button and the run row take each other's place: the keyboard goes along, unless it is elsewhere on the page.
         x-show draws an element on the next frame (a timer in a tab out of sight), so the focus waits for the same --}}
    aiFocus(...selectors) {
        const at = document.activeElement;
        if (at && at !== document.body && ! at.closest('[data-mt-ai-box], [data-mt-ai-run], [data-mt-ai-result]')) return;
        $nextTick(() => (document.visibilityState === 'visible' ? requestAnimationFrame : setTimeout)(() => selectors.map((s) => $root.querySelector(s)).find(Boolean)?.focus({ preventScroll: true })));
    },
    {{-- a template with no translate button takes the keyboard to its way back --}}
    aiBack() { this.aiFocus('[data-mt-ai]', '[data-mt-back]') },
    aiClose() { this.aiBack(); this.aiRes = null },
    {{-- a member saved this version, or put it back, while the run went on --}}
    aiByHand(key, lang) { return this.aiMade.some((made) => ['*', key].includes(made.key) && [null, lang].includes(made.lang)) },
    {{-- the languages of the plan a template still lacks --}}
    aiRest(key, kept, plan) { return plan.jobs.filter((job) => job.key === key && ! kept[key].includes(job.lang) && ! this.aiByHand(key, job.lang)).map((job) => job.lang) },
    {{-- what was kept: how many templates are done, and each one kept in part (`open`: the templates that miss a part)
         with its languages. A stop names what the first of them has and lacks; one somebody else wrote meanwhile
         (`changed`) is only said to have what this run kept. Words stand beside the templates they were used for
         (`used`, by template), or are told as the total after all of them; a lost connection leaves the total unknown,
         so only the answers that came are counted, and it is said that way. --}}
    aiTold(how, kept, open, used, plan, changed) {
        const t = this.aiTexts, keys = Object.keys(kept);
        const sum = (list) => this.aiNum(list.reduce((words, k) => words + used[k], 0));
        const said = (codes) => codes.map((code) => plan.langs?.[code] ?? code).join(', ');
        const finished = keys.filter((k) => ! open.has(k)), done = finished.length;
        const parts = keys.filter((k) => open.has(k)).map((k) => ({
            name: plan.names?.[k] ?? k, langs: said(kept[k]), words: sum([k]),
            rest: changed.has(k) ? '' : said(this.aiRest(k, kept, plan)),
        }));
        const each = (text) => parts.map((part) => this.aiFill(text, part));
        const half = how === 'stopped' ? parts.findIndex((part) => part.rest) : -1;
        let all;
        if (half >= 0) {
            const first = parts.splice(half, 1)[0];
            all = [...each(t.resPart), this.aiFill(done ? t.stoppedMore : t.stoppedHalf, { ...first, done, words: sum(keys) })];
        } else if (how === 'lost') {
            all = [done ? this.aiFill(t.resLost, { count: done }) : '', ...each(t.resPart), keys.length ? this.aiFill(t.spentLost, { words: sum(keys) }) : ''];
        } else if (how === 'stopped' && ! done) {
            all = parts.length ? [...each(t.resPart), this.aiFill(t.spent, { words: sum(keys) })] : [t.stoppedNone];
        } else {
            all = [done ? this.aiFill(how === 'stopped' ? t.stopped : t.resDone, { done, count: done, words: sum(finished) }) : '', ...each(t.resHalf)];
        }
        {{-- the reminder to read the mails ends several of these sentences: it stays on the last one --}}
        return all.map((text, n) => all.slice(n + 1).some((later) => later.includes(t.read)) ? text.replace(t.read, '').trim() : text).filter(Boolean).join(' ');
    },
    async aiRun(key, lang) {
        if (this.aiBusy) return;
        if (this.aiDirty()) { this.aiToast(this.aiTexts.unsaved, true); return }
        const seq = ++this.aiSeq;
        Object.assign(this, { aiBusy: true, aiStop: false, aiDone: 0, aiTotal: 0, aiRes: null, aiNote: null, aiKey: key, aiParts: 0, aiKept: 0, aiEnd: false, aiMade: [] });
        this.aiFocus(this.aiHere() ? '[data-mt-ai-ed-stop]' : '[data-mt-ai-stop]');
        const at = $wire.lang, filled = [], kept = {}, used = {}, missed = new Set(), changed = new Set(), lines = [];
        let words = 0, left = 0, plan = null, lost = false, ended = false, i = 0;
        try { plan = await $wire.aiPlan(key, lang) } catch (e) {}
        {{-- stopped while the plan was asked: that run is over --}}
        if (seq !== this.aiSeq) return;
        const jobs = plan && plan.ok ? plan.jobs : [];
        this.aiParts = jobs.length;
        this.aiTotal = new Set(jobs.map((job) => job.key)).size;
        for (; i < jobs.length && ! this.aiStop && ! ended; i++) {
            const job = jobs[i];
            let part = null;
            try { part = await $wire.aiPart(job.key, job.lang) } catch (e) {}
            if (! part) { lost = ended = true; break }
            if (part.ok) {
                filled.push(job.lang); (kept[job.key] ??= []).push(job.lang); used[job.key] = (used[job.key] ?? 0) + part.words; words += part.words; left = part.left ?? 0;
                this.aiKept = filled.length;
            } else {
                {{-- the answer that ends the run holds for the parts never sent too, and names no template itself --}}
                const out = [...new Set((part.stop ? jobs.slice(i) : [job]).map((j) => j.key))];
                out.forEach((k) => missed.add(k));
                if (part.changed) changed.add(job.key);
                lines.push(part.stop ? out.map((k) => plan.names?.[k] ?? k).join(', ') + ': ' + part.message : part.message);
                ended = part.stop;
            }
            if (jobs[i + 1]?.key !== job.key) this.aiDone++;
        }
        this.aiEnd = true;
        const stopped = this.aiStop && ! ended && i < jobs.length;
        const open = new Set([...missed, ...jobs.slice(i).map((job) => job.key)]);
        const half = stopped ? Object.keys(kept).find((k) => open.has(k) && ! changed.has(k) && this.aiRest(k, kept, plan).length) : undefined;
        {{-- a stop that left languages out keeps the source open: the button there translates them --}}
        const show = half === undefined && key !== null && $wire.editing === key && $wire.lang === at && filled.length && ! filled.includes(at) ? filled[0] : null;
        try { await (this.aiDirty() ? $wire.$refresh() : $wire.aiShow(show)) } catch (e) {}
        if (seq !== this.aiSeq) return;
        this.aiBusy = false;
        this.aiBack();
        if (! plan || ! plan.ok) {
            this.aiToast(plan ? plan.message : this.aiTexts.failed, true);
            return;
        }
        let out = null, next = null;
        if (half !== undefined) {
            const rest = this.aiRest(half, kept, plan);
            if (rest.length) next = { key: half, rest, run: key, at, buttons: (plan.names?.[half] ?? half) + ': ' + rest.map((code) => this.aiFill(this.aiTexts.one, { lang: plan.langs?.[code] ?? code })).join(', ') };
        }
        if (lost) {
            out = { kind: 'err', title: this.aiTold('lost', kept, open, used, plan, changed), lines: [...lines, this.aiTexts.lost] };
        } else if (missed.size || next) {
            {{-- counted as without a translation: nothing of it kept, and nobody else wrote it meanwhile --}}
            const none = [...missed].filter((k) => ! kept[k] && ! changed.has(k) && ! jobs.some((job) => job.key === k && this.aiByHand(k, job.lang))).length;
            out = { kind: 'warn', title: [this.aiTold(stopped ? 'stopped' : 'ended', kept, open, used, plan, changed), none ? this.aiFill(this.aiTexts.resMissing, { count: none }) : ''].filter(Boolean).join(' '), lines, next };
        } else if (stopped) {
            this.aiToast(this.aiTold('stopped', kept, open, used, plan, changed), false);
            return;
        }
        {{-- the editor of the running template says it in its note; anywhere else the panel, or a message when all is well --}}
        const values = { words: this.aiNum(words), left: this.aiNum(left) };
        if (this.aiHere()) {
            this.aiNote = { ...(out ?? { kind: 'ok', title: this.aiFill(this.aiTexts.edDone, { count: filled.length, ...values }), lines: [] }), version: $wire.version };
        } else if (out) {
            this.aiRes = out;
        } else {
            this.aiToast(this.aiFill(this.aiTexts.done, { count: Object.keys(kept).length, ...values }), false);
        }
    },
}" x-on:email-tpl-stored.window="aiStored($event.detail)">
    {{-- a screen reader hears this line; the drawn words of the run are hidden from it, so they are read once --}}
    <div wire:ignore wire:key="mt-ai-live" class="contents"><x-bs-admin::sr-live x-text="aiSaid()" /></div>
    @if ($editor !== null)
        @include('admin::livewire.partials.mail-ai-run', ['place' => 'top'])
        @include('admin::livewire.partials.mail-ai-result', ['place' => 'top', 'class' => ''])
    @endif
    @if ($editor === null)
        {{-- The list --}}
        <section class="{{ $card }} overflow-hidden" aria-label="{{ __('admin.em_tab_tpl') }}" x-data="{
            q: '',
            fold(s) { return String(s || '').normalize('NFC').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd').trim(); },
            hit(el) { const q = this.fold(this.q); return q === '' || this.fold(el.dataset.hay).includes(q); },
            asked() { return this.fold(this.q) !== ''; },
            {{-- the filter changes on the server, after this data was set: read which empty state is drawn --}}
            emptyLine() { const line = $root.querySelector('[data-empty=both]') ? @js(__('admin.mt_empty_both', ['q' => ':q'])) : @js(__('admin.mt_empty_q', ['q' => ':q'])); return line.replace(':q', () => this.q.trim()); },
            none() { return this.asked() && ! Array.from($el.querySelectorAll('[data-hay]')).some((r) => this.hit(r)); },
            anyIn(g) { return Array.from(g.querySelectorAll('[data-hay]')).some((r) => this.hit(r)); },
        }">
            <div class="flex flex-wrap items-center gap-3 border-b border-border px-4 py-3.5">
                @if ($showSearch)
                    <label class="flex min-h-control min-w-0 flex-[1_1_260px] items-center gap-2 rounded-md border border-border-strong bg-surface px-3 focus-within:outline-2 focus-within:outline-offset-1 focus-within:outline-primary-text any-pointer-coarse:min-h-hit">
                        <x-bs-admin::icon name="ri-search" class="{{ $sm }} text-text-muted" />
                        <span class="sr-only">{{ __('admin.mt_search_aria') }}</span>
                        <input type="search" x-model="q" placeholder="{{ __('admin.mt_search') }}" autocomplete="off"
                               class="min-w-0 flex-1 self-stretch border-0 bg-transparent p-0 text-[calc(0.84375rem+var(--user-text-boost))] text-text outline-none placeholder:text-placeholder"> {{-- focus-ring-ok: the search box draws the ring (focus-within) --}}
                    </label>
                @endif
                <div role="group" aria-label="{{ __('admin.mt_filter_aria') }}" class="me-auto inline-flex min-w-0 max-w-full flex-wrap overflow-hidden rounded-md border border-border-strong">
                    @foreach (\App\Modules\Admin\Livewire\EmailTemplates::FILTERS as $f)
                        <button type="button" wire:key="tf-{{ $f }}" wire:click="setFilter(@js($f))" aria-pressed="{{ $filter === $f ? 'true' : 'false' }}"
                                class="hit-area min-h-control cursor-pointer border-0 border-e border-border-strong bg-surface px-[13px] text-[calc(0.78125rem+var(--user-text-boost))] font-medium whitespace-nowrap text-text-muted last:border-e-0 hover:bg-surface-hover aria-pressed:bg-primary aria-pressed:font-semibold aria-pressed:text-on-primary any-pointer-coarse:min-h-hit focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-text">
                            {{ __('admin.mt_f_'.$f) }} {{ $counts[$f] }}
                        </button>
                    @endforeach
                </div>
                @if ($ai !== null)
                    <span class="w-px shrink-0 self-stretch bg-border-strong @max-[58.125rem]:hidden" aria-hidden="true"></span>
                    <div class="flex max-w-full min-w-0 flex-wrap items-center gap-[9px]">
                        @if ($ai['quota'] !== null)
                            <span title="{{ $ai['quotaTip'] }}" @class(['inline-flex max-w-full items-center gap-[5px] text-[calc(0.75rem+var(--user-text-boost))] leading-[1.4] font-medium', 'text-danger-text' => $ai['out'], 'text-warning-text' => $ai['low'] && ! $ai['out'], 'text-text-muted' => ! $ai['low'] && ! $ai['out']])>
                                <x-bs-admin::icon name="ri-sparkling-2" class="{{ $xs }}" />{{ $ai['quota'] }}
                            </span>
                        @endif
                        @include('admin::livewire.partials.mail-ai-button', ['ai' => $ai, 'run' => 'aiRun(null, null)', 'editorStop' => false])
                        @include('admin::livewire.partials.mail-ai-run', ['place' => 'list'])
                    </div>
                @endif
            </div>
            @include('admin::livewire.partials.mail-ai-result', ['place' => 'list', 'class' => 'mx-4 mt-3'])

            @if ($groups !== [])
                <div x-show="! none()" class="grid grid-cols-[20px_minmax(0,1fr)_108px_152px] gap-3 border-t border-border bg-surface-muted px-[18px] pt-2 pb-[7px] @max-[35rem]:hidden" aria-hidden="true">
                    <span></span>
                    <span class="{{ $cap }}">{{ __('admin.mt_col_tpl') }}</span>
                    <span class="{{ $cap }} text-center">{{ __('admin.mt_col_lang') }}</span>
                    <span class="{{ $cap }} text-end">{{ __('admin.mt_col_act') }}</span>
                </div>
            @endif

            @foreach ($groups as $g)
                <div wire:key="tg-{{ $filter }}-{{ $loop->index }}" x-show="anyIn($el)" role="group" aria-labelledby="tg-l-{{ $loop->index }}">
                    <div id="tg-l-{{ $loop->index }}" class="{{ $cap }} px-[18px] pt-3 pb-1.5">{{ $g['label'] }}</div>
                    @foreach ($g['items'] as $t)
                        <div wire:key="tr-{{ $t['key'] }}" data-hay="{{ $t['name'] }} {{ $t['when'] }}" x-show="hit($el)" class="grid grid-cols-[20px_minmax(0,1fr)_108px_152px] items-center gap-3 border-t border-border px-[18px] py-[13px] @max-[35rem]:flex @max-[35rem]:flex-wrap @max-[35rem]:py-3">
                            <x-bs-admin::icon :name="$t['icon']" @class(['size-[min(1.5rem,calc(1.1875rem+var(--user-text-boost)))] shrink-0', 'text-text-muted' => $t['on'], 'text-text-faint' => ! $t['on']]) />
                            <div class="relative flex min-w-0 flex-col items-start gap-0.5 @max-[35rem]:flex-[1_1_calc(100%-31px)]">
                                <span class="flex flex-wrap items-center gap-2">
                                    <button type="button" wire:click="open(@js($t['key']))"
                                            @class([$rowBtn.' text-[calc(0.875rem+var(--user-text-boost))] font-semibold', 'text-text-strong' => $t['on'], 'text-text-muted' => ! $t['on']])>{{ $t['name'] }}</button>
                                    @if ($t['edited'])
                                        {{-- one badge a row: words an AI wrote that nobody saved since come before «Đã sửa» --}}
                                        @if ($t['ai'] !== [])
                                            <span class="inline-flex min-w-0 items-center gap-1.5 text-[calc(0.75rem+var(--user-text-boost))] font-semibold text-warning-text" data-mt-ai-mark><span class="size-[7px] shrink-0 rounded-full bg-warning-text" aria-hidden="true"></span>{{ __('admin.lb.k_ai') }}</span>
                                        @else
                                            <span class="inline-flex items-center gap-1.5 text-[calc(0.75rem+var(--user-text-boost))] font-semibold whitespace-nowrap text-primary-text"><span class="size-[7px] shrink-0 rounded-full bg-primary-text" aria-hidden="true"></span>{{ __('admin.mt_b_edited') }}</span>
                                        @endif
                                        <span class="text-[calc(0.75rem+var(--user-text-boost))] text-text-muted" aria-hidden="true">·</span>
                                        <button type="button" class="{{ $tlink }} z-10" wire:click="askReset(@js($t['key']))"
                                                title="{{ __('admin.mt_undo_tip', ['name' => $t['name']]) }}" aria-label="{{ __('admin.mt_undo_tip', ['name' => $t['name']]) }}">
                                            <x-bs-admin::icon name="ri-arrow-go-back" class="{{ $xs }}" />{{ __('admin.mt_undo') }}
                                        </button>
                                    @endif
                                </span>
                                <span class="text-[calc(0.75rem+var(--user-text-boost))] leading-[1.45] text-text-muted">{{ $t['when'] }}</span>
                                @if ($t['note'] !== null)
                                    <span class="inline-flex min-w-0 items-start gap-1.5 text-[calc(0.75rem+var(--user-text-boost))] leading-[1.45] text-text-muted"><x-bs-admin::icon name="ri-error-warning" class="{{ $xs }} mt-px shrink-0" /><span>{{ $t['note'] }}</span></span>
                                @endif
                            </div>
                            <div @class(['flex flex-wrap items-center justify-center gap-[5px] @max-[35rem]:order-3 @max-[35rem]:ms-[34px] @max-[35rem]:justify-start', 'grayscale' => ! $t['on']])>
                                @foreach ($t['langs'] as $l)
                                    <span class="{{ $chip($l['done']) }}" title="{{ __($l['done'] ? 'admin.mt_lang_done' : 'admin.mt_lang_missing', ['lang' => \App\Modules\Admin\Support\LangName::short($l['code'])]) }}">
                                        {{ \App\Modules\Admin\Support\LangName::short($l['code']) }}<span class="sr-only"> — {{ __($l['done'] ? 'admin.mt_lang_done' : 'admin.mt_lang_missing', ['lang' => \App\Modules\Admin\Support\LangName::short($l['code'])]) }}</span>
                                    </span>
                                @endforeach
                            </div>
                            <div class="flex items-center justify-end gap-2.5 @max-[35rem]:order-3 @max-[35rem]:ms-auto">
                                <button type="button" class="switch hit-area" role="switch" aria-checked="{{ $t['on'] ? 'true' : 'false' }}"
                                        wire:click="toggle(@js($t['key']))"
                                        aria-label="{{ __($t['on'] ? 'admin.mt_sw_off' : 'admin.mt_sw_on', ['name' => $t['name']]) }}"
                                        title="{{ __($t['on'] ? 'admin.mt_sw_off' : 'admin.mt_sw_on', ['name' => $t['name']]) }}"></button>
                                <button type="button" class="{{ $editBtn }}" wire:click="open(@js($t['key']))" aria-label="{{ __('admin.mt_edit') }} — {{ $t['name'] }}">
                                    <x-bs-admin::icon name="ri-pencil" class="{{ $sm }}" />{{ __('admin.mt_edit') }}
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endforeach

            @if ($groups === [])
                <div x-show="! asked()" class="px-9 py-8 text-center text-[calc(0.84375rem+var(--user-text-boost))] leading-relaxed text-text-muted">
                    {{ __('admin.mt_empty_filter') }}<br>
                    <button type="button" class="{{ $tlink }} mt-[9px] text-[calc(0.8125rem+var(--user-text-boost))] font-semibold" wire:click="setFilter('all')">
                        <x-bs-admin::icon name="ri-close-circle" class="{{ $xs }}" />{{ __('admin.mt_clear_filter') }}
                    </button>
                </div>
            @endif

            {{-- A screen reader hears the empty result too (the shared live line). --}}
            <x-bs-admin::sr-live x-text="none() ? emptyLine() : ''" />
            @if ($filter === 'all')
                <div wire:key="tpl-empty-q" x-show="none()" x-cloak class="px-9 py-9 text-center text-[calc(0.84375rem+var(--user-text-boost))] leading-relaxed text-text-muted" data-empty="q">
                    <span x-text="@js(__('admin.mt_empty_q', ['q' => ':q'])).replace(':q', () => q.trim())">{{ __('admin.mt_empty_q', ['q' => '']) }}</span>
                </div>
            @else
                <div wire:key="tpl-empty-both" x-show="none()" x-cloak class="px-9 py-8 text-center text-[calc(0.84375rem+var(--user-text-boost))] leading-relaxed text-text-muted" data-empty="both">
                    <span x-text="@js(__('admin.mt_empty_both', ['q' => ':q'])).replace(':q', () => q.trim())">{{ __('admin.mt_empty_both', ['q' => '']) }}</span><br>
                    <button type="button" class="{{ $tlink }} mt-[9px] text-[calc(0.8125rem+var(--user-text-boost))] font-semibold" wire:click="setFilter('all')">
                        <x-bs-admin::icon name="ri-close-circle" class="{{ $xs }}" />{{ __('admin.mt_clear_filter_keep_q') }}
                    </button>
                </div>
            @endif

            @if ($editedCount > 0)
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-border bg-surface-muted px-[18px] py-3">
                    <span class="min-w-0 text-[calc(0.78125rem+var(--user-text-boost))] leading-normal text-text-muted">{{ __('admin.mt_edited_summary', ['n' => $editedCount]) }}</span>
                    <button type="button" class="{{ $gbtn }}" wire:click="askReset('*')">
                        <x-bs-admin::icon name="ri-arrow-go-back" class="{{ $sm }}" />{{ __('admin.mt_reset_all') }}
                    </button>
                </div>
            @endif
        </section>

        {{-- Mẫu hệ thống & bắt buộc --}}
        <section class="{{ $card }}" x-data="{ open: false }">
            <h2 class="m-0">
                <button type="button" x-on:click="open = !open" x-bind:aria-expanded="open ? 'true' : 'false'" aria-expanded="false" aria-controls="tpl-locked"
                        class="hit-area flex w-full cursor-pointer flex-wrap items-center gap-2.5 rounded-md border-0 bg-transparent px-[18px] py-3.5 text-start focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-text">
                    <x-bs-admin::icon name="ri-shield-check" class="{{ $sm }} text-text-muted" />
                    <span class="text-[calc(0.84375rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('admin.mt_locked_title') }}</span>
                    <span class="text-[calc(0.78125rem+var(--user-text-boost))] text-text-muted">{{ __('admin.mt_locked_count', ['n' => count($locked)]) }}</span>
                    <x-bs-admin::icon name="ri-arrow-down-s" class="ms-auto {{ $sm }} text-text-muted transition-transform motion-reduce:transition-none" x-bind:class="open && 'rotate-180'" />
                </button>
            </h2>
            <div id="tpl-locked" x-show="open" x-cloak>
                @foreach ($locked as $t)
                    @php $b = $badge[$t['kind'] === \App\Modules\Admin\Support\Mail\MailTemplateCatalog::SYSTEM ? 'sys' : 'lock']; @endphp
                    <div wire:key="tl-{{ $t['key'] }}" class="flex items-center gap-2.5 border-t border-border px-[18px] py-3 @max-[35rem]:flex-wrap">
                        <x-bs-admin::icon :name="$t['icon']" class="size-[min(1.5rem,calc(1.1875rem+var(--user-text-boost)))] shrink-0 text-text-muted" />
                        <div class="relative flex min-w-0 flex-1 flex-col gap-px">
                            <span class="flex flex-wrap items-center gap-2">
                                <button type="button" wire:click="open(@js($t['key']))" class="{{ $rowBtn }} text-[calc(0.875rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $t['name'] }}</button>
                            </span>
                            <span class="text-[calc(0.75rem+var(--user-text-boost))] leading-[1.45] text-text-muted">{{ $t['when'] }}</span>
                        </div>
                        @if ($t['ai'] !== [])
                            <span class="inline-flex min-w-0 items-center gap-[5px] rounded bg-warning-soft px-[9px] py-0.5 text-[calc(0.75rem+var(--user-text-boost))] font-semibold text-warning-text" title="{{ __('admin.mt_ai_mark_row_tip') }}" data-mt-ai-mark>
                                <x-bs-admin::icon name="ri-sparkling-2" class="{{ $xs }}" />{{ __('admin.lb.k_ai') }}
                            </span>
                        @endif
                        <span class="inline-flex items-center gap-[5px] rounded-[20px] px-[9px] py-0.5 text-[calc(0.75rem+var(--user-text-boost))] font-semibold whitespace-nowrap {{ $b['cls'] }}">
                            <x-bs-admin::icon :name="$b['icon']" class="{{ $xs }}" />{{ $b['text'] }}
                        </span>
                        <button type="button" wire:click="open(@js($t['key']))" title="{{ __('admin.mt_view_tip') }}" aria-label="{{ __('admin.mt_view_tpl', ['name' => $t['name']]) }}"
                                class="hit-area inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-md border-0 bg-transparent text-text-muted hover:bg-primary-soft hover:text-primary-text {{ $focus }}">
                            <x-bs-admin::icon name="ri-eye" class="{{ $sm }}" />
                        </button>
                    </div>
                @endforeach
            </div>
        </section>
    @else
        @php
            $cfg = [
                'subject' => $editor['subject'],
                'body' => $editor['body'],
                'editable' => $editor['editable'],
                'required' => $editor['required'],
                'vars' => array_column($editor['vars'], 'token'),
                'links' => array_values(array_column(array_filter($editor['vars'], static fn (array $v): bool => $v['link']), 'token')),
                'langs' => array_column($editor['languages'], 'code'),
                'preview' => $editor['preview'],
                'texts' => [
                    'guardLang' => __('admin.mt_guard_body_lang', ['name' => $editor['name']]),
                    'guardBack' => __('admin.mt_guard_body_back', ['name' => $editor['name']]),
                    'linkBad' => __('admin.mt_link_bad'),
                    'linkTextReq' => __('admin.mt_link_text_req'),
                ],
            ];
        @endphp
        <div wire:key="tpl-ed-{{ $editor['key'] }}-{{ $lang }}-{{ $version }}" data-mt-editor x-ignore wire:ignore.self data-bs-lazy="bsEmailTpl" data-bs-lazy-keep
             x-data="bsEmailTpl({{ \Illuminate\Support\Js::from($cfg) }})" class="flex flex-col gap-3.5">
            <p data-bs-lazy-wait x-show="false" class="m-0 text-caption text-text-muted">{{ __('admin.mt_loading') }}</p>
            <x-bs-admin::alert color="danger" icon="ri-wifi-off" data-bs-lazy-error x-show="false">
                <div class="flex flex-wrap items-center gap-2.5">
                    {{ __('admin.mt_load_failed') }}
                    <x-bs-admin::button size="sm" variant="outline" color="primary" data-bs-lazy-retry><x-bs-admin::icon name="ri-refresh" class="size-4" />{{ __('admin.em_sig_retry') }}</x-bs-admin::button>
                </div>
            </x-bs-admin::alert>

            {{-- Head: back, the template's name, its switch, «Về mẫu gốc», «Lưu mẫu» --}}
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex min-w-0 flex-wrap items-center gap-3">
                    <button type="button" data-mt-back x-on:click="leave(() => $wire.close())" aria-label="{{ __('admin.mt_back') }}" title="{{ __('admin.mt_back') }}"
                            class="hit-area inline-flex size-[34px] shrink-0 cursor-pointer items-center justify-center rounded-md border border-border-strong bg-surface text-text hover:bg-surface-hover {{ $focus }}">
                        <x-bs-admin::icon name="ri-arrow-left" class="{{ $sm }}" />
                    </button>
                    <h2 class="m-0 text-[calc(1.125rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $editor['name'] }}</h2>
                    @if ($editor['edited'])
                        <span class="rounded bg-surface-muted px-[9px] py-0.5 text-[calc(0.75rem+var(--user-text-boost))] font-semibold text-text-muted">{{ __('admin.mt_you_edited') }}</span>
                    @endif
                    @if ($editor['aiMark'])
                        <span class="inline-flex min-w-0 items-center gap-[5px] rounded bg-warning-soft px-[9px] py-0.5 text-[calc(0.75rem+var(--user-text-boost))] font-semibold text-warning-text" title="{{ __('admin.mt_ai_mark_tip', ['lang' => $editor['langName']]) }}" data-mt-ai-mark>
                            <x-bs-admin::icon name="ri-sparkling-2" class="{{ $xs }}" />{{ __('admin.lb.k_ai') }}
                        </span>
                    @endif
                    @if ($editor['kind'] === \App\Modules\Admin\Support\Mail\MailTemplateCatalog::REQUIRED)
                        <button type="button" class="switch hit-area" role="switch" aria-checked="true" disabled aria-label="{{ __('admin.mt_lock_ed_aria') }}" title="{{ __('admin.mt_lock_tip') }}"></button>
                    @elseif ($editor['kind'] === \App\Modules\Admin\Support\Mail\MailTemplateCatalog::SWITCH)
                        <button type="button" class="switch hit-area" role="switch" aria-checked="{{ $editor['on'] ? 'true' : 'false' }}" wire:click="toggle(@js($editor['key']))"
                                aria-label="{{ __('admin.mt_toggle_aria') }}" title="{{ __('admin.mt_toggle_tip') }}"></button>
                    @endif
                </div>
                @if ($editor['editable'])
                    <div class="flex flex-wrap items-center gap-2.5">
                        <button type="button" class="{{ $gbtn }}" wire:click="askReset(@js($editor['key']))" @disabled(! $editor['edited'])
                                title="{{ $editor['edited'] ? __('admin.mt_reset_tip') : __('admin.mt_reset_none') }}">
                            <x-bs-admin::icon name="ri-arrow-go-back" class="{{ $sm }}" />{{ __('admin.mt_reset') }}
                        </button>
                        <span x-show="dirty" x-cloak class="inline-flex items-center gap-1.5 text-[calc(0.78125rem+var(--user-text-boost))] font-semibold whitespace-nowrap text-warning-text">
                            <span class="size-2 rounded-full bg-warning-base" aria-hidden="true"></span>{{ __('admin.mt_unsaved') }}
                        </span>
                        <x-bs-admin::button type="button" x-on:click="save()" x-bind:disabled="busy" x-bind:aria-busy="busy ? 'true' : 'false'">
                            <x-bs-admin::icon name="ri-save-3" class="{{ $sm }}" />
                            <span x-text="busy ? @js(__('admin.mt_saving')) : @js(__('admin.mt_save'))">{{ __('admin.mt_save') }}</span>
                        </x-bs-admin::button>
                    </div>
                @endif
            </div>

            @if ($editor['kind'] === \App\Modules\Admin\Support\Mail\MailTemplateCatalog::SWITCH && ! $editor['on'])
                <x-bs-admin::alert color="warning" icon="ri-error-warning" role="status">{!! __('admin.mt_off_warn', ['off' => '<b>'.e(__('admin.mt_off_word')).'</b>']) !!}</x-bs-admin::alert>
            @endif

            {{-- Languages, or why there is one --}}
            @if (! $editor['editable'])
                <p class="m-0 flex min-w-0 items-center gap-2 text-[calc(0.78125rem+var(--user-text-boost))] leading-normal text-text-muted">
                    <x-bs-admin::icon name="ri-shield-check" class="{{ $sm }}" /><span>{{ __($editor['platformSent'] ? 'admin.mt_sys_note_secure' : ($editor['i18n'] ? 'admin.mt_sys_note_i18n' : 'admin.mt_sys_note')) }}</span>
                </p>
            @elseif (! $editor['i18n'])
                <p class="m-0 flex min-w-0 items-center gap-2 text-[calc(0.78125rem+var(--user-text-boost))] leading-normal text-text-muted">
                    <x-bs-admin::icon name="ri-user-received-2" class="{{ $sm }}" /><span>{{ __('admin.mt_no_i18n') }}</span>
                </p>
            @elseif (count($editor['languages']) > 1)
                <div class="flex flex-wrap items-center gap-3.5">
                <div role="group" aria-label="{{ __('admin.mt_langs_aria') }}" class="flex flex-wrap items-center gap-1.5">
                    @foreach ($editor['languages'] as $lg)
                        <button type="button" wire:key="tl-{{ $lg['code'] }}" x-on:click="pickLang(@js($lg['code']))" aria-pressed="{{ $lg['code'] === $lang ? 'true' : 'false' }}"
                                title="{{ $lg['title'] }}"
                                class="hit-area inline-flex min-h-control cursor-pointer items-center gap-1.5 rounded-md border border-border-strong bg-surface-muted px-3.5 text-[calc(0.8125rem+var(--user-text-boost))] font-medium whitespace-nowrap text-text-muted hover:bg-surface-hover aria-pressed:border-primary-text aria-pressed:bg-surface aria-pressed:font-semibold aria-pressed:text-text-strong any-pointer-coarse:min-h-hit {{ $focus }}">
                            <span @class(['size-2 shrink-0 rounded-full', 'bg-success-base' => in_array($lg['kind'], ['src', 'ok'], true), 'bg-warning-base' => $lg['kind'] === 'partial', 'border border-dashed border-text-faint' => $lg['kind'] === 'empty']) aria-hidden="true"></span>
                            {{ $lg['name'] }}
                            @if ($lg['source'])
                                <x-bs-admin::icon name="ri-star-fill" class="{{ $xs }} text-warning-text" /><span class="sr-only">({{ __('admin.mt_src_lang') }})</span>
                            @endif
                        </button>
                    @endforeach
                </div>
                @if ($editor['ai'] !== null)
                    @include('admin::livewire.partials.mail-ai-button', ['ai' => $editor['ai'], 'run' => 'aiRun('.\Illuminate\Support\Js::from($editor['key']).', '.\Illuminate\Support\Js::from($editor['ai']['target']).')', 'editorStop' => true])
                @endif
                </div>
                @if ($editor['langNote'] !== null)
                    <p @class(['m-0 -mt-1.5 flex items-start gap-2 rounded px-[11px] py-[7px] text-[calc(0.75rem+var(--user-text-boost))] leading-normal', match ($editor['langNote']['tone']) {
                        'danger' => 'bg-danger-soft text-danger-text',
                        'warning' => 'bg-warning-soft text-warning-text',
                        'success' => 'bg-success-soft text-success-text',
                        default => 'bg-primary-soft text-text-muted',
                    }]) x-show="! aiTelling()" data-mt-lang-note>
                        <x-bs-admin::icon :name="$editor['langNote']['icon']" class="{{ $xs }} mt-0.5" /><span class="min-w-0">{{ $editor['langNote']['text'] }}</span>
                    </p>
                @endif
                {{-- the run started here, and what came of it, in the note's place; written by the browser --}}
                <div wire:ignore wire:key="mt-ai-ed-note" x-show="aiTelling()" x-cloak data-mt-ai-note
                     class="-mt-1.5 flex items-start gap-2 rounded px-[11px] py-[7px] text-[calc(0.75rem+var(--user-text-boost))] leading-normal"
                     x-bind:class="{ run: 'bg-primary-soft text-text-muted', ok: 'bg-success-soft text-success-text', warn: 'bg-warning-soft text-warning-text', err: 'bg-danger-soft text-danger-text' }[aiNoteKind()]">
                    @foreach (['run' => 'ri-loader-4', 'ok' => 'ri-checkbox-circle', 'warn' => 'ri-error-warning', 'err' => 'ri-wifi-off'] as $kind => $icon)
                        <span x-show="aiNoteKind() === '{{ $kind }}'" class="mt-0.5 inline-flex shrink-0"><x-bs-admin::icon :name="$icon" class="{{ $xs }}" /></span>
                    @endforeach
                    <div class="min-w-0 [overflow-wrap:anywhere]">
                        <span x-text="aiBusy ? aiRunText() : aiNow()?.title"></span>
                        <ul class="m-0 mt-1 list-disc ps-[18px]" x-show="! aiBusy && aiLines(aiNow()).length">
                            <template x-for="(line, n) in aiLines(aiNow())" :key="n"><li x-text="line"></li></template>
                        </ul>
                    </div>
                </div>
            @endif
            @if ($editor['fromDefault'])
                <x-bs-admin::alert color="info" icon="ri-information" role="status">{{ __('admin.mt_from_default', ['lang' => $editor['langName'], 'default' => $editor['defaultName']]) }}</x-bs-admin::alert>
            @endif

            @if ($editor['editable'])
                <div role="tablist" aria-label="{{ __('admin.mt_modes_aria') }}" class="flex items-end gap-1 border-b border-border-strong">
                    @foreach (['edit' => ['ri-edit-2', __('admin.mt_mode_edit')], 'preview' => ['ri-eye', __('admin.mt_mode_preview')]] as $m => [$icon, $label])
                        <button type="button" role="tab" id="tpl-mode-{{ $m }}" aria-controls="tpl-pane-{{ $m }}" x-on:click="setMode(@js($m))"
                                aria-selected="{{ $m === 'edit' ? 'true' : 'false' }}" x-bind:aria-selected="mode === @js($m) ? 'true' : 'false'"
                                class="hit-area -mb-px inline-flex min-h-control cursor-pointer items-center gap-[7px] border-0 border-b-2 border-transparent bg-transparent px-4 text-[calc(0.84375rem+var(--user-text-boost))] font-semibold text-text-muted aria-selected:border-primary-text aria-selected:text-primary-text any-pointer-coarse:min-h-hit focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-text">
                            <x-bs-admin::icon :name="$icon" class="{{ $sm }}" />{{ $label }}
                        </button>
                    @endforeach
                </div>

                {{-- Soạn thảo --}}
                <div id="tpl-pane-edit" role="tabpanel" aria-labelledby="tpl-mode-edit" x-show="mode === 'edit'" class="flex flex-col gap-3">
                    <div>
                        <div class="flex items-center gap-2.5 rounded-md border border-border-strong bg-surface px-3.5 py-[11px] focus-within:outline-2 focus-within:outline-offset-1 focus-within:outline-primary-text">
                            <span id="tpl-subj-l" class="shrink-0 text-[calc(0.78125rem+var(--user-text-boost))] text-text-muted">{{ __('admin.mt_subject') }}</span>
                            <div wire:ignore x-ref="subj" contenteditable="true" role="textbox" aria-labelledby="tpl-subj-l" aria-label="{{ __('admin.mt_subject_aria') }}"
                                 data-ph="{{ __('admin.mt_subject_ph') }}" x-on:focus="focusIn('subj')" x-on:input="changed()" x-on:keyup="keep()" x-on:mouseup="keep()" x-on:keydown.enter.prevent x-on:paste="pastePlain($event)"
                                 {{-- focus-ring-ok: the subject box draws the ring (focus-within) --}} class="min-w-0 flex-1 text-[calc(0.90625rem+var(--user-text-boost))] font-medium text-text-strong outline-none [overflow-wrap:anywhere] empty:before:text-text-muted empty:before:content-[attr(data-ph)] [&_.em-var]:mx-px [&_.em-var]:inline-block [&_.em-var]:rounded [&_.em-var]:border [&_.em-var]:border-border [&_.em-var]:bg-surface-muted [&_.em-var]:px-[7px] [&_.em-var]:text-[.92em] [&_.em-var]:font-semibold [&_.em-var]:max-w-full [&_.em-var]:[overflow-wrap:anywhere] [&_.em-var]:text-primary-text"></div>
                            <span class="shrink-0 font-mono text-text-muted" aria-hidden="true">{ }</span>
                        </div>
                        @error('tplSubject')<x-bs-admin::field-error id="tpl-subj-err" class="mt-1.5">{{ $message }}</x-bs-admin::field-error>@enderror
                    </div>

                    <div>
                        <div class="overflow-hidden rounded-md border border-border-strong bg-surface">
                            @php
                                $tool = 'hit-area inline-flex min-h-[calc(1.875rem+var(--user-text-boost))] cursor-pointer items-center justify-center gap-[5px] rounded border-0 bg-transparent px-2 text-[calc(0.8125rem+var(--user-text-boost))] whitespace-nowrap text-text-muted hover:bg-surface-hover hover:text-text-strong focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-primary-text';
                                $tools = [
                                    ['ri-bold', 'bold', __('admin.mt_t_bold'), false, false],
                                    ['ri-italic', 'italic', __('admin.mt_t_italic'), false, false],
                                    ['ri-underline', 'underline', __('admin.mt_t_underline'), false, false],
                                    ['ri-align-left', 'justifyLeft', __('admin.mt_t_left'), true, false],
                                    ['ri-align-center', 'justifyCenter', __('admin.mt_t_center'), false, false],
                                    ['ri-align-right', 'justifyRight', __('admin.mt_t_right'), false, false],
                                    ['ri-list-unordered', 'insertUnorderedList', __('admin.mt_t_ul'), true, false],
                                    ['ri-list-ordered-2', 'insertOrderedList', __('admin.mt_t_ol'), false, false],
                                    ['ri-link', 'link', __('admin.mt_t_link'), false, false],
                                    ['ri-cursor', 'button', __('admin.mt_t_button'), false, true],
                                    ['ri-format-clear', 'removeFormat', __('admin.mt_t_clear'), false, false],
                                ];
                            @endphp
                            <div role="toolbar" aria-label="{{ __('admin.mt_tools_aria') }}" aria-controls="tpl-body"
                                 class="flex flex-wrap items-center gap-0.5 border-b border-border bg-surface-muted px-2.5 py-2">
                                @foreach ($tools as [$icon, $cmd, $label, $sep, $withText])
                                    @if ($sep)<span class="mx-1 h-5 w-px shrink-0 bg-border-strong" aria-hidden="true"></span>@endif
                                    <button type="button" class="{{ $tool }}" title="{{ $label }}" @if (! $withText) aria-label="{{ $label }}" @endif
                                            x-on:mousedown.prevent x-on:click="tool(@js($cmd))">
                                        <x-bs-admin::icon :name="$icon" class="{{ $sm }}" />@if ($withText)<span>{{ $label }}</span>@endif
                                    </button>
                                @endforeach
                            </div>
                            <div class="bg-surface-muted px-[18px] py-5 @max-[35rem]:px-2.5">
                                <div wire:ignore id="tpl-body" x-ref="body" contenteditable="true" role="textbox" aria-multiline="true" aria-label="{{ __('admin.mt_body_aria') }}"
                                     data-ph="{{ __('admin.mt_body_ph') }}" x-on:focus="focusIn('body')" x-on:input="changed()" x-on:keyup="keep()" x-on:mouseup="keep()" x-on:paste="paste($event)"
                                     class="mx-auto min-h-60 max-w-[600px] rounded border border-border bg-surface p-6 font-[Arial,Helvetica,sans-serif] text-[calc(1rem+var(--user-text-boost))] leading-normal text-text [overflow-wrap:anywhere] focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-primary-text empty:before:text-text-muted empty:before:content-[attr(data-ph)] @max-[35rem]:p-4 [&_a]:text-primary-text [&_a]:underline [&_ol]:list-decimal [&_ol]:ps-6 [&_p]:mb-4 [&_ul]:list-disc [&_ul]:ps-6 [&_.em-var]:mx-px [&_.em-var]:inline-block [&_.em-var]:rounded [&_.em-var]:border [&_.em-var]:border-border [&_.em-var]:bg-surface-muted [&_.em-var]:px-[7px] [&_.em-var]:text-[.92em] [&_.em-var]:font-semibold [&_.em-var]:max-w-full [&_.em-var]:[overflow-wrap:anywhere] [&_.em-var]:text-primary-text [&_p.em-cta>a]:inline-block [&_p.em-cta>a]:rounded [&_p.em-cta>a]:bg-[var(--tpl-brand)] [&_p.em-cta>a]:px-5 [&_p.em-cta>a]:py-2.5 [&_p.em-cta>a]:font-semibold [&_p.em-cta>a]:text-[var(--tpl-ink)] [&_p.em-cta>a]:no-underline"
                                     style="--tpl-brand: {{ $brand['color'] }}; --tpl-ink: {{ $brand['text'] }};"></div>
                                <p class="mx-auto mt-2 mb-0 max-w-[600px] text-[calc(0.75rem+var(--user-text-boost))] leading-normal text-text-muted">{{ __('admin.mt_body_hint') }}</p>
                            </div>
                        </div>
                        @error('tplBody')<x-bs-admin::field-error id="tpl-body-err" class="mt-1.5">{{ $message }}</x-bs-admin::field-error>@enderror
                    </div>

                    {{-- Biến --}}
                    <div class="overflow-hidden rounded-md border border-border-strong bg-surface" x-data="{ vg: 'all', vq: '' }">
                        <div class="flex flex-wrap items-center gap-1.5 px-3.5 pt-2.5">
                            <span class="font-mono text-text-muted" aria-hidden="true">{ }</span>
                            <div role="group" aria-label="{{ __('admin.mt_var_groups_aria') }}" class="flex flex-wrap gap-1">
                                @foreach ([['key' => 'all', 'label' => __('admin.mt_vg_all')], ...$editor['varGroups']] as $vg)
                                    <button type="button" x-on:click="vg = @js($vg['key'])" aria-pressed="{{ $vg['key'] === 'all' ? 'true' : 'false' }}" x-bind:aria-pressed="vg === @js($vg['key']) ? 'true' : 'false'"
                                            class="hit-area min-h-[calc(2rem+var(--user-text-boost))] cursor-pointer rounded-md border-0 bg-transparent px-3 text-[calc(0.78125rem+var(--user-text-boost))] font-semibold whitespace-nowrap text-text-muted hover:bg-surface-hover aria-pressed:bg-primary-soft aria-pressed:text-primary-text {{ $focus }}">{{ $vg['label'] }}</button>
                                @endforeach
                            </div>
                            <label class="ms-auto flex min-h-control items-center gap-1.5 rounded-md border border-border-strong px-2.5 focus-within:outline-2 focus-within:outline-offset-1 focus-within:outline-primary-text any-pointer-coarse:min-h-hit">
                                <x-bs-admin::icon name="ri-search" class="{{ $xs }} text-text-muted" />
                                <span class="sr-only">{{ __('admin.mt_var_search_aria') }}</span>
                                <input type="search" x-model="vq" {{-- focus-ring-ok: the search box draws the ring (focus-within) --}} placeholder="{{ __('admin.mt_var_search') }}" class="w-[110px] border-0 bg-transparent p-0 text-[calc(0.78125rem+var(--user-text-boost))] text-text outline-none placeholder:text-placeholder">
                            </label>
                        </div>
                        <div class="flex flex-wrap gap-2 px-3.5 py-3">
                            @foreach ($editor['vars'] as $v)
                                @php $tip = __('admin.mt_var_tip', ['desc' => $v['desc'], 'sample' => $v['sample'] !== '' ? $v['sample'] : $v['token']]); @endphp
                                <span class="inline-flex items-stretch overflow-hidden rounded-2xl border border-border bg-surface-muted hover:border-primary-text"
                                      x-show="(vg === 'all' || vg === @js($v['group'])) && (vq.trim() === '' || @js(mb_strtolower($v['token'].' '.$v['desc'])).includes(vq.trim().toLowerCase()))">
                                    <button type="button" x-on:mousedown.prevent x-on:click="variable(@js($v['token']))" title="{{ $tip }}" aria-label="{{ $v['token'] }} — {{ $tip }}"
                                            class="hit-area cursor-pointer border-0 bg-transparent py-1.5 ps-3 pe-1 font-mono text-[calc(0.75rem+var(--user-text-boost))] font-semibold whitespace-nowrap text-primary-text focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-text">{{ $v['token'] }}</button>
                                    @php $copyTip = __($v['link'] ? 'admin.mt_var_copy_link' : 'admin.mt_var_copy', ['token' => $v['token']]); @endphp
                                    <button type="button" x-on:click="copy(@js($v['token']))" title="{{ $copyTip }}" aria-label="{{ $copyTip }}"
                                            class="hit-area inline-flex w-7 cursor-pointer items-center justify-center border-0 border-s border-border bg-transparent text-text-muted hover:bg-primary-soft hover:text-primary-text focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-text"
                                            x-bind:class="copied === @js($v['token']) && 'text-success-text'">
                                        <x-bs-admin::icon name="ri-file-copy" class="{{ $xs }}" x-show="copied !== {{ \Illuminate\Support\Js::from($v['token']) }}" />
                                        <x-bs-admin::icon name="ri-check" class="{{ $xs }}" x-show="copied === {{ \Illuminate\Support\Js::from($v['token']) }}" x-cloak />
                                    </button>
                                </span>
                            @endforeach
                        </div>
                        <p class="m-0 px-3.5 pb-3 text-[calc(0.75rem+var(--user-text-boost))] leading-normal text-text-muted">{{ __('admin.mt_var_hint') }}</p>
                    </div>
                </div>
            @endif

            {{-- Xem trước (a «Hệ thống» template shows only this) --}}
            <div id="tpl-pane-preview" @if ($editor['editable']) role="tabpanel" aria-labelledby="tpl-mode-preview" x-show="mode === 'preview'" x-cloak @endif
                 class="rounded-md border border-border-strong bg-bg p-7 @max-[35rem]:p-3">
                <div class="mx-auto max-w-[600px] overflow-hidden rounded-md border border-border-strong bg-surface shadow-card">
                    <div class="border-b border-border bg-surface-muted px-[26px] py-3.5 @max-[35rem]:px-4">
                        <div class="text-[calc(0.8125rem+var(--user-text-boost))] text-text-muted [overflow-wrap:anywhere]">{{ __('admin.mt_from') }} <span class="font-semibold text-text-strong">{{ $fromName }}</span>@if ($editor['fromAddress'] !== '') &lt;{{ $editor['fromAddress'] }}&gt;@endif</div>
                        <div class="mt-[3px] text-[calc(0.84375rem+var(--user-text-boost))] font-semibold text-text-strong [overflow-wrap:anywhere]" x-text="pv.subject">{{ $editor['preview']['subject'] ?? '' }}</div>
                    </div>
                    {{-- the mail opens with the website's logo (or its name) centred above its card, as it is sent --}}
                    <div class="flex justify-center border-b border-border bg-bg px-[26px] py-5 @max-[35rem]:px-4">
                        @if ($brand['logo'] !== null)
                            <img src="{{ $brand['logo']['url'] }}" alt="{{ $brand['name'] }}" width="{{ $brand['logo']['width'] }}" height="{{ $brand['logo']['height'] }}" class="max-w-full">
                        @else
                            <p class="m-0 text-center font-[Arial,Helvetica,sans-serif] text-[calc(1.1875rem+var(--user-text-boost))] font-bold text-text-strong [overflow-wrap:anywhere]">{{ $brand['name'] }}</p>
                        @endif
                    </div>
                    <div class="p-[26px] font-[Arial,Helvetica,sans-serif] text-[calc(1rem+var(--user-text-boost))] leading-normal text-text [overflow-wrap:anywhere] @max-[35rem]:p-4 [&_ol]:list-decimal [&_ol]:ps-6 [&_p]:mb-4 [&_ul]:list-disc [&_ul]:ps-6">
                        <p x-show="pvState === 'wait'" x-cloak class="text-text-muted">{{ __('admin.mt_preview_loading') }}</p>
                        <x-bs-admin::alert color="danger" icon="ri-error-warning" x-show="pvState === 'error'" x-cloak>{{ __('admin.mt_preview_failed') }}</x-bs-admin::alert>
                        <div x-show="pvState === 'ok'" x-html="pv.html">{!! $editor['preview']['html'] ?? '' !!}</div>
                    </div>
                    @if ($brand['signature'] !== '')
                        <div class="border-t border-border bg-surface-muted px-[26px] py-[18px] text-[calc(0.78125rem+var(--user-text-boost))] leading-relaxed text-text-muted @max-[35rem]:px-4">{!! $brand['signature'] !!}</div>
                    @endif
                </div>
                <p class="mt-4 mb-0 text-center text-[calc(0.75rem+var(--user-text-boost))] text-text-muted">
                    {{ __('admin.mt_preview_note') }}
                    <button type="button" class="{{ $tlink }} font-semibold" x-on:click="test()" x-bind:disabled="testing">{{ __('admin.mt_test') }}</button>
                </p>
            </div>

            {{-- The link / button box --}}
            <x-bs-admin::modal state="dlg" close="closeDlg()" size="md">
                <x-slot:heading><span x-text="dlg && (dlg.mode === 'button' ? (dlg.edit ? @js(__('admin.mt_btn_edit_title')) : @js(__('admin.mt_btn_insert_title'))) : (dlg.edit ? @js(__('admin.mt_link_edit_title')) : @js(__('admin.mt_link_insert_title'))))">{{ __('admin.mt_link_insert_title') }}</span></x-slot:heading>
                    <div x-show="dlg && dlg.needText" class="flex flex-col gap-1.5">
                        <label for="tpl-link-text" class="text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong"
                               x-text="dlg && dlg.mode === 'button' ? @js(__('admin.mt_btn_text')) : @js(__('admin.mt_link_text'))">{{ __('admin.mt_link_text') }}</label>
                        <input id="tpl-link-text" type="text" x-model="dlgText" placeholder="{{ __('admin.mt_link_text_ph') }}"
                               class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder">
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="tpl-link-url" class="text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong">{{ __('admin.mt_link_url') }}</label>
                        <input id="tpl-link-url" type="text" inputmode="url" x-model="dlgUrl" x-on:keydown.enter.prevent="applyDlg()"
                               x-bind:aria-invalid="dlgError ? 'true' : 'false'" aria-describedby="tpl-link-err"
                               placeholder="{{ __('admin.mt_link_url_ph', ['token' => $cfg['links'][0] ?? '{site_url}']) }}"
                               class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder aria-invalid:border-danger-text">
                        <x-bs-admin::field-error id="tpl-link-err" x-show="dlgError" x-cloak><span x-text="dlgError"></span></x-bs-admin::field-error>
                    </div>
                    @if ($cfg['links'] !== [])
                        <div>
                            <p id="tpl-link-tokens" class="mt-0 mb-2 text-[calc(0.75rem+var(--user-text-boost))] leading-normal text-text-muted">{{ __('admin.mt_link_tokens') }}</p>
                            <div role="group" aria-labelledby="tpl-link-tokens" class="flex flex-wrap gap-2">
                                @foreach ($editor['vars'] as $v)
                                    @if ($v['link'])
                                        <button type="button" x-on:click="dlgUrl = @js($v['token'])" title="{{ $v['desc'] }}" aria-pressed="false" x-bind:aria-pressed="dlgUrl === @js($v['token']) ? 'true' : 'false'"
                                                class="hit-area cursor-pointer rounded-2xl border border-border bg-surface-muted px-3 py-1.5 font-mono text-[calc(0.75rem+var(--user-text-boost))] font-semibold text-primary-text hover:border-primary-text aria-pressed:border-primary-text aria-pressed:bg-primary-soft {{ $focus }}">{{ $v['token'] }}</button>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endif
                    <p x-show="dlg && dlg.mode === 'button'" class="m-0 flex items-start gap-2 text-[calc(0.75rem+var(--user-text-boost))] leading-normal text-text-muted">
                        <x-bs-admin::icon name="ri-palette" class="{{ $xs }} mt-px" />
                        <span>{!! __('admin.mt_btn_color_note', ['tab' => '<b>'.e(__('admin.em_tab_sign')).'</b>']) !!}</span>
                    </p>
                <x-slot:footer>
                    <button type="button" x-show="dlg && dlg.edit" class="{{ $gbtn }} me-auto border-danger-text/45 text-danger-text" x-on:click="removeLink()">
                        <x-bs-admin::icon name="ri-link-unlink" class="{{ $sm }}" /><span x-text="dlg && dlg.mode === 'button' ? @js(__('admin.mt_btn_remove')) : @js(__('admin.mt_link_remove'))">{{ __('admin.mt_link_remove') }}</span>
                    </button>
                    <button type="button" class="{{ $gbtn }}" x-on:click="closeDlg()">{{ __('admin.cancel') }}</button>
                    <x-bs-admin::button type="button" x-on:click="applyDlg()">
                        <x-bs-admin::icon name="ri-link" class="{{ $sm }}" /><span x-text="dlg && dlg.edit ? @js(__('admin.mt_link_update')) : @js(__('admin.mt_link_apply'))">{{ __('admin.mt_link_apply') }}</span>
                    </x-bs-admin::button>
                </x-slot:footer>
            </x-bs-admin::modal>

            {{-- Unsaved changes before another language or the list --}}
            <div x-show="guard" x-cloak class="sx-udw" x-on:click.self="guard = null" x-on:keydown.escape.stop="guard = null">
                <div class="sx-ud" role="dialog" aria-modal="true" aria-labelledby="tpl-ud-t" aria-describedby="tpl-ud-d" x-trap.noscroll="$drawn(guard)">
                    <h2 id="tpl-ud-t">{{ __('admin.mt_guard_title') }}</h2>
                    <p id="tpl-ud-d" x-text="guard && guard.text"></p>
                    <div class="sx-ud-foot">
                        <button type="button" class="sx-ud-b sx-ud-p" x-on:click="guardSave()" x-bind:aria-busy="busy ? 'true' : 'false'">{{ __('admin.mt_guard_save') }}</button>
                        <button type="button" class="sx-ud-b sx-ud-s" x-on:click="guard = null">{{ __('admin.mt_guard_stay') }}</button>
                        <button type="button" class="sx-ud-b sx-ud-x" x-on:click="guardDiscard()"><x-bs-admin::icon name="ri-error-warning" class="size-[1.15em] shrink-0" />{{ __('admin.mt_guard_discard') }}</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- «Về mẫu gốc» --}}
    <x-bs-admin::confirm-dialog model="resetAsk" :title="$resetAsk === '*' ? __('admin.mt_reset_all_ask') : __('admin.mt_reset_ask', ['name' => $resetAsk !== null && $resetAsk !== '*' ? __('admin.mt_n_'.$resetAsk) : ''])"
                                icon="ri-arrow-go-back" :warning="true" :danger="true" ok-icon="ri-arrow-go-back" :ok="__('admin.mt_reset')" confirm="doReset" cancel="cancelReset">
        <x-bs-admin::confirm-line>{{ $resetAsk === '*' ? __('admin.mt_reset_all_body', ['n' => $editedCount]) : __('admin.mt_reset_body') }}</x-bs-admin::confirm-line>
    </x-bs-admin::confirm-dialog>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" />
</div>
