@php
    // Design board «Văn phong thương hiệu»: a website with no manner of writing gets one card with its two ways in;
    // else the switch, one line on how it stands, the notes, the source posts, and deleting it all. The picker keeps
    // what it lists and what is ticked in the browser: posts() gives the rows, usePosts() takes the choice.
    // `$locked` is why the website may not have AI write now: everything but the delete is then turned off.
    $say = fn (string $key, array $with = []): string => (string) __('admin.voice.'.$key, $with);
    $off = $locked !== null;
    $learning = $state['state'] === 'learning';
    $card = 'rounded-md border border-border bg-surface shadow-card';
    $head = 'flex flex-wrap items-center gap-x-2.25 gap-y-1 border-b border-border px-4 py-3';
    $row = 'flex min-h-control items-center gap-2.5 rounded border px-3 py-1.5 any-pointer-coarse:min-h-hit';
    $tone = $off ? ['warning', 'ri-error-warning'] : ['on' => ['success', 'ri-checkbox-circle'], 'failed' => ['danger', 'ri-error-warning'], 'off' => ['info', 'ri-pause-circle']][$state['state']] ?? ['info', 'ri-information'];
    $message = $locked ?? $state['message'];
    $full = count($posts) >= $max['posts'];
    // why «Học lại» does nothing now, the first reason that holds
    $why = match (true) {
        $off => null,
        ! $sees => $say('pick_barred'),
        $learning => \App\Modules\Admin\Support\Ai\AiVoiceScreen::sentence('learning'),
        $usable === 0 => \App\Modules\Admin\Support\Ai\AiVoiceScreen::sentence('posts_none'),
        $state['left'] === 0 => \App\Modules\Admin\Support\Ai\AiVoiceScreen::sentence('day_used'),
        default => null,
    };
    $relearnOff = $off || $why !== null;
@endphp
<x-bs-admin::settings-shell active="ai-voice" card="none" :unsaved="$off ? 0 : $changes" :invalid="$noteError !== '' ? 1 : 0">
    <div class="flex max-w-220 flex-col gap-4" data-ai-voice x-data="{
        typed: '', working: false, ask: null,
        // a request that empties the note's field (added, saved) takes away only what it was sent with
        init() {
            $wire.$intercept(({ onSend, onSuccess }) => {
                let sent = '';
                onSend(() => { sent = this.typed = this.draft; });
                onSuccess(() => { if (this.typed !== sent) { $wire.draft = this.typed; } });
            });
        },
        pk: false, mode: 'load', q: '', list: [], sel: [], more: false, full: false, none: false, moreBusy: false, err: '', sending: false, seq: 0,
        max: @js($max['posts']),
        at(...ids) { setTimeout(() => { for (const id of ids) { const el = document.getElementById(id); if (el) { el.focus(); return; } } }, 60); },
        async once(act) { if (this.working) { return; } this.working = true; try { return await act(); } finally { this.working = false; } },
        get draft() { return $wire.draft ?? ''; },
        async notes() { if (! document.getElementById('sv-note')) { await $wire.write(); } this.at('sv-note'); },
        async add() {
            if (this.draft.trim() === '') { return; }
            await this.once(() => $wire.addNote(this.draft));
            document.getElementById('sv-note')?.focus();
        },
        async drop(el, kind, other, act) {
            const all = () => [...this.$root.querySelectorAll('[data-sv-drop=' + kind + ']')];
            const i = all().indexOf(el);
            await this.once(act);
            this.$nextTick(() => (all()[i] ?? document.getElementById(other))?.focus());
        },
        async again() { await this.once(() => $wire.relearn()); },
        async halt(run) { await this.once(() => $wire.stop(run)); this.at('sv-relearn', 'sv-start'); },
        asks() { this.ask = { title: @js($say('delete_ask')), ok: @js($say('delete_ok')), danger: true }; },
        keep() { if (! this.working) { this.ask = null; } },
        async wipe() {
            if (this.working) { return; }
            let gone = false;
            try { gone = await this.once(() => $wire.delete()); } finally { this.ask = null; }
            if (gone) { this.at('sv-start', 'sv-status'); }
        },
        open() { this.sel = JSON.parse(this.$refs.chosen.dataset.chosen); this.q = ''; this.err = ''; this.pk = true; this.load(); },
        async load(after = '') {
            const my = ++this.seq, had = after === '' ? [] : this.list;
            this.err = '';
            if (after === '') { this.mode = 'load'; } else { this.moreBusy = true; }
            try {
                const got = await $wire.posts(this.q, after, had.length, had.some((p) => p.long));
                if (my !== this.seq) { return; }
                const fresh = got.posts.filter((p) => ! had.some((h) => h.ulid === p.ulid));
                this.list = [...had, ...fresh]; this.more = got.more; this.full = got.full; this.none = got.none; this.mode = 'list';
                if (after !== '') { this.at('sv-pick-' + (fresh[0] ?? had[had.length - 1]).ulid, 'sv-q'); }
            } catch (e) {
                if (my !== this.seq) { return; }
                if (after === '') { this.mode = 'error'; } else { this.err = @js($say('pick_error')); }
            } finally { if (my === this.seq) { this.moreBusy = false; } }
        },
        shut(p) { return ! p.long || (this.sel.length >= this.max && ! this.sel.includes(p.ulid)); },
        flip(p) { if (this.sel.includes(p.ulid)) { this.sel = this.sel.filter((u) => u !== p.ulid); } else if (! this.shut(p)) { this.sel = [...this.sel, p.ulid]; } },
        async take() {
            if (this.sending || this.sel.length === 0) { return; }
            this.sending = true; this.err = '';
            try { this.err = await $wire.usePosts(this.sel); } catch (e) { this.err = @js($say('pick_failed')); } finally { this.sending = false; }
            if (this.err === '') { this.pk = false; this.at('sv-add'); }
        },
        get said() {
            if (! this.pk) { return ''; }
            if (this.mode === 'load') { return @js($say('pick_loading')); }
            if (this.mode === 'error') { return @js($say('pick_error')); }
            if (this.none) { return @js($say($sees ? 'pick_none' : 'pick_barred')); }
            if (this.list.length === 0) { return this.noHit; }
            return this.sel.length >= this.max ? @js($say('pick_full', ['max' => $max['posts']])) : this.count;
        },
        get noHit() { return @js($say('pick_no_hit')).replace(':q', () => this.q.trim()); },
        get count() { return @js($say('pick_count', ['max' => $max['posts']])).replace(':n', this.sel.length); },
     }">
        <span hidden x-ref="chosen" data-chosen="{{ json_encode($chosen, JSON_THROW_ON_ERROR) }}"></span>

        @unless ($empty)
            <div class="{{ $card }} flex items-center gap-3 px-4 py-3.5" wire:key="sv-use">
                <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span id="sv-use-l" class="text-[calc(0.875rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $say('use') }}</span>
                    <span id="sv-use-h" class="text-caption leading-normal text-text-muted">{{ $say($on ? 'use_on' : 'use_off') }}</span>
                </span>
                <x-bs-admin::switch :checked="$on" :locked="$off" aria-labelledby="sv-use-l" aria-describedby="{{ $off ? 'sv-status' : 'sv-use-h' }}" wire:click="toggle" />
            </div>
        @endunless

        {{-- How it stands. The box stays while its words change, so each change is read out. --}}
        <div id="sv-status" wire:key="sv-status" role="status" tabindex="-1" @class(['hidden' => $message === ''])>
            @if ($message !== '')
                <x-bs-admin::alert :color="$tone[0]" role="none" :icon="$learning && ! $off ? null : $tone[1]" data-sv-message="{{ $off ? 'locked' : $state['state'] }}">
                    <span class="flex flex-wrap items-center gap-2.5">
                        @if ($learning && ! $off)
                            <x-bs-admin::icon name="ri-loader-4" class="size-ic shrink-0 animate-spin motion-reduce:animate-none" />
                        @endif
                        <span class="min-w-0 flex-1 basis-60 [overflow-wrap:anywhere]">{{ $message }}</span>
                        @if ($learning && ! $off)
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="halt('{{ $state['run'] }}')">{{ $say('stop') }}</x-bs-admin::button>
                        @endif
                    </span>
                </x-bs-admin::alert>
            @endif
            @if ($learning && ! $off)
                <span wire:poll.3s.visible wire:key="sv-poll" class="block h-px" aria-hidden="true"></span>
            @endif
        </div>

        @if ($empty)
            <div class="{{ $card }} flex flex-col items-center gap-2.5 px-5 py-7 text-center" wire:key="sv-empty">
                <span class="inline-flex size-11 items-center justify-center rounded-full bg-primary-soft text-primary-text"><x-bs-admin::icon name="ri-quill-pen" class="size-[min(1.75rem,calc(1.25rem+var(--user-text-boost)))]" /></span>
                <h2 class="m-0 text-[calc(0.9375rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $say('empty_title') }}</h2>
                <p class="m-0 max-w-115 text-body leading-relaxed text-text-muted">{{ $say('empty_text') }}</p>
                @unless ($off)
                    <div class="flex w-full flex-wrap justify-center gap-2">
                        <x-bs-admin::button id="sv-start" x-on:click="open()"><x-bs-admin::icon name="ri-article" class="size-ic" />{{ $say('choose') }}</x-bs-admin::button>
                        <x-bs-admin::button variant="outline" color="secondary" x-on:click="notes()"><x-bs-admin::icon name="ri-sticky-note" class="size-ic" />{{ $say('write_notes') }}</x-bs-admin::button>
                    </div>
                @endunless
            </div>
        @else
            <section class="{{ $card }}" aria-labelledby="sv-notes-t" wire:key="sv-notes">
                <div class="{{ $head }}">
                    <x-bs-admin::icon name="ri-sticky-note" class="size-ic shrink-0 text-primary-text" />
                    <h2 id="sv-notes-t" class="m-0 text-[calc(0.875rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $say('notes') }}</h2>
                    <span id="sv-notes-h" class="min-w-0 flex-1 basis-55 text-caption text-text-muted">{{ $say('notes_hint', ['chars' => $max['chars']]) }}</span>
                </div>
                <div class="flex flex-col gap-2.5 px-4 py-3.5">
                    @if ($rows !== [])
                        <ul class="m-0 flex list-none flex-col gap-2.5 p-0">
                            @foreach ($rows as $note)
                                <li wire:key="sv-n-{{ $note['key'] }}" @class([$row, 'border-border' => ! ($noteError !== '' && $note['bad']), 'border-danger-text' => $noteError !== '' && $note['bad']])>
                                    <x-bs-admin::icon name="ri-chat-quote" class="size-ic shrink-0 text-text-muted" />
                                    <span class="min-w-0 flex-1 text-body leading-normal text-text [overflow-wrap:anywhere]">{{ $note['text'] }}</span>
                                    @unless ($off)
                                        <x-bs-admin::button size="sm" variant="ghost" color="secondary" icon class="shrink-0" data-sv-drop="note" :title="$say('note_drop')" :aria-label="$say('note_drop_aria', ['note' => $note['text']])"
                                            x-on:click="drop($el, 'note', 'sv-note', () => $wire.removeNote('{{ $note['key'] }}'))"><x-bs-admin::icon name="ri-close" class="size-ic" /></x-bs-admin::button>
                                    @endunless
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @unless ($off)
                        <div class="flex flex-wrap gap-2">
                            {{-- Enter adds the note; while an input method composes a word it only ends the word --}}
                            <input id="sv-note" type="text" wire:model="draft" x-on:input="typed = $el.value" maxlength="{{ $max['chars'] }}" autocomplete="off" aria-label="{{ $say('note_new') }}" placeholder="{{ $say('note_ph') }}"
                                   aria-invalid="{{ $noteError !== '' ? 'true' : 'false' }}" aria-describedby="{{ $noteError !== '' ? 'sv-note-err ' : '' }}sv-notes-h sv-notes-n"
                                   x-on:keydown.enter="if (! $event.isComposing && $event.keyCode !== 229) { $event.preventDefault(); add(); }"
                                   class="field min-w-0 flex-1 basis-55 rounded-md border bg-surface px-2.5 text-text placeholder:text-placeholder {{ $noteError !== '' ? 'border-danger-text' : 'border-border-input' }}">
                            <x-bs-admin::button variant="outline" color="secondary" aria-disabled="true" x-bind:aria-disabled="draft.trim() === '' ? 'true' : 'false'" x-on:click="add()"><x-bs-admin::icon name="ri-add" class="size-ic" />{{ $say('note_add') }}</x-bs-admin::button>
                        </div>
                    @endunless
                    @if ($noteError !== '')
                        <x-bs-admin::field-error id="sv-note-err">{{ $noteError }}</x-bs-admin::field-error>
                    @endif
                    <span id="sv-notes-n" class="text-caption text-text-muted">{{ $say('notes_count', ['n' => count($rows), 'max' => $max['notes']]) }}</span>
                </div>
            </section>

            <section class="{{ $card }}" aria-labelledby="sv-src-t" wire:key="sv-sources">
                <div class="{{ $head }}">
                    <x-bs-admin::icon name="ri-article" class="size-ic shrink-0 text-primary-text" />
                    <h2 id="sv-src-t" class="m-0 text-[calc(0.875rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $say('sources') }}</h2>
                    <span class="min-w-0 flex-1 basis-55 text-caption text-text-muted">{{ $say('sources_hint', ['max' => $max['posts'], 'words' => $max['words']]) }}</span>
                </div>
                <div class="flex flex-col gap-2.5 px-4 py-3.5">
                    @if ($posts === [])
                        <p class="m-0 text-body leading-relaxed text-text-muted">{{ $say('sources_none') }}</p>
                    @else
                        <ul class="m-0 flex list-none flex-col gap-2.5 p-0">
                            @foreach ($posts as $post)
                                <li wire:key="sv-s-{{ $post['ulid'] }}" data-sv-source="{{ $post['usable'] ? 'usable' : 'gone' }}" @class([$row, 'border-border' => $post['usable'], 'border-dashed border-border-strong bg-warning/10' => ! $post['usable']])>
                                    <x-bs-admin::icon :name="$post['usable'] ? 'ri-file-text' : 'ri-error-warning'" class="size-ic shrink-0 {{ $post['usable'] ? 'text-text-muted' : 'text-warning-text' }}" />
                                    <span class="flex min-w-0 flex-1 flex-col leading-normal [overflow-wrap:anywhere]">
                                        <span class="text-body {{ $post['usable'] ? 'text-text-strong' : 'text-text-muted' }}">{{ $post['title'] }}@if ($sees && ! $post['usable']) <x-bs-admin::badge color="warning">{{ $say('source_unusable') }}</x-bs-admin::badge>@endif</span>
                                        <span class="text-caption text-text-muted">{{ $post['meta'] }}</span>
                                    </span>
                                    @unless ($off)
                                        <x-bs-admin::button size="sm" variant="ghost" color="secondary" icon class="shrink-0" data-sv-drop="source" :title="$say('source_drop')" :aria-label="$say('source_drop_aria', ['title' => $post['title']])"
                                            x-on:click="drop($el, 'source', 'sv-add', () => $wire.removeSource('{{ $post['ulid'] }}'))"><x-bs-admin::icon name="ri-close" class="size-ic" /></x-bs-admin::button>
                                    @endunless
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($gone > 0 && $sees && ! $off)
                        <x-bs-admin::alert color="warning" role="none" icon="ri-error-warning">{{ $usable > 0 ? $say('gone_note', ['n' => $gone, 'left' => $usable]) : $say('gone_note_all', ['n' => $gone]) }}</x-bs-admin::alert>
                    @endif
                    @unless ($off)
                        <div class="flex flex-wrap gap-2 max-[599.98px]:*:flex-1">
                            <x-bs-admin::button id="sv-add" variant="outline" color="secondary" :aria-disabled="$full ? 'true' : 'false'" :aria-describedby="$full ? 'sv-src-full' : null" x-on:click="if ($el.getAttribute('aria-disabled') !== 'true') { open(); }"><x-bs-admin::icon name="ri-add" class="size-ic" />{{ $say('source_add') }}</x-bs-admin::button>
                            <x-bs-admin::button id="sv-relearn" variant="outline" color="secondary" :aria-disabled="$relearnOff ? 'true' : 'false'" :aria-describedby="$why !== null ? 'sv-why' : null" :title="$why ?? $say('relearn_tip')" x-on:click="if ($el.getAttribute('aria-disabled') !== 'true') { again(); }"><x-bs-admin::icon name="ri-refresh" class="size-ic" />{{ $say('relearn') }}</x-bs-admin::button>
                        </div>
                    @endunless
                    @if ($sourceWhy !== '')
                        <x-bs-admin::field-error>{{ $sourceWhy }}</x-bs-admin::field-error>
                    @endif
                    <span class="text-caption text-text-muted">{{ $say('sources_count', ['n' => count($posts), 'max' => $max['posts']]) }}</span>
                    @if ($full && ! $off)
                        <span id="sv-src-full" class="text-caption leading-normal text-text-muted">{{ $say('sources_full', ['max' => $max['posts']]) }}</span>
                    @endif
                    @if ($why !== null)
                        <span id="sv-why" class="inline-flex items-start gap-1 text-caption leading-normal text-text-muted"><x-bs-admin::icon name="ri-time" class="mt-0.5 size-ic-sm shrink-0" /><span class="min-w-0">{{ $why }}</span></span>
                    @endif
                </div>
            </section>

            <div class="{{ $card }} flex flex-wrap items-center gap-3 px-4 py-3.5" wire:key="sv-delete">
                <span class="min-w-0 flex-1 basis-60 text-body leading-relaxed text-text-muted">{{ $say('delete_text') }}</span>
                <x-bs-admin::button variant="outline" color="danger" x-on:click="asks()"><x-bs-admin::icon name="ri-delete-bin" class="size-ic" />{{ $say('delete') }}</x-bs-admin::button>
            </div>
        @endif

        <div wire:key="sv-ask">
            <x-bs-admin::confirm-dialog state="ask" confirm="wipe()" cancel="keep()" busy="working" :cancel-label="$say('delete_keep')">
                <x-bs-admin::confirm-line>{{ $say('delete_lines') }}</x-bs-admin::confirm-line>
            </x-bs-admin::confirm-dialog>
        </div>

        @unless ($off)
            <div wire:key="sv-picker">
                <x-bs-admin::modal state="pk" close="pk = false" size="form" :title="$say('choose')" :subtitle="$say('pick_sub', ['words' => $max['words'], 'max' => $max['posts']])" :close-label="__('admin.close')">
                    <div class="sticky -top-4 z-1 -mt-4 flex flex-col gap-2.5 bg-surface py-4">
                        <x-bs-admin::search id="sv-q" :label="$say('pick_search')" maxlength="200" autofocus x-model="q" x-on:input.debounce.300ms="load()" />
                        <template x-if="mode === 'list' && sel.length >= max">
                            <x-bs-admin::alert color="info" role="none" icon="ri-information">{{ $say('pick_full', ['max' => $max['posts']]) }}</x-bs-admin::alert>
                        </template>
                        <template x-if="err !== ''">
                            <x-bs-admin::alert color="danger" icon="ri-error-warning"><span x-text="err"></span></x-bs-admin::alert>
                        </template>
                    </div>
                    <x-bs-admin::sr-live x-text="said" />
                    <div class="flex min-h-30 flex-col gap-0.5" x-bind:aria-busy="mode === 'load' ? 'true' : 'false'">
                        <template x-if="mode === 'load'">
                            <div class="flex flex-col gap-2">
                                <p class="m-0 flex items-center gap-2 text-caption text-text-muted" aria-hidden="true"><x-bs-admin::icon name="ri-loader-4" class="size-ic-sm shrink-0 animate-spin motion-reduce:animate-none" />{{ $say('pick_loading') }}</p>
                                @for ($k = 0; $k < 4; $k++)
                                    <x-bs-admin::skeleton class="h-11 shrink-0" />
                                @endfor
                            </div>
                        </template>
                        <template x-if="mode === 'error'">
                            <div class="flex flex-col items-center gap-2 px-3 py-6 text-center text-body text-text-muted">
                                <span>{{ $say('pick_error') }}</span>
                                <x-bs-admin::button variant="outline" color="secondary" x-on:click="load(); at('sv-q')"><x-bs-admin::icon name="ri-refresh" class="size-ic" />{{ $say('pick_retry') }}</x-bs-admin::button>
                            </div>
                        </template>
                        <template x-if="mode === 'list' && none">
                            <div class="flex flex-col items-center gap-2 px-3 py-6 text-center text-body leading-relaxed text-text-muted">
                                <x-bs-admin::icon name="ri-file-search" class="size-[calc(1.5rem+var(--user-text-boost))]" />
                                <b class="text-text-strong">{{ $say($sees ? 'pick_none' : 'pick_barred') }}</b>
                                <span class="max-w-100">{{ $say($sees ? 'pick_none_text' : 'pick_barred_text', ['words' => $max['words']]) }}</span>
                                <x-bs-admin::button variant="outline" color="secondary" x-on:click="pk = false; notes()"><x-bs-admin::icon name="ri-sticky-note" class="size-ic" />{{ $say('write_notes') }}</x-bs-admin::button>
                            </div>
                        </template>
                        <template x-if="mode === 'list' && ! none && list.length === 0">
                            <div class="flex flex-col items-center gap-2 px-3 py-6 text-center text-body leading-relaxed text-text-muted">
                                <x-bs-admin::icon name="ri-search-eye" class="size-[calc(1.5rem+var(--user-text-boost))]" />
                                <span class="[overflow-wrap:anywhere]" x-text="noHit"></span>
                                <x-bs-admin::button variant="outline" color="secondary" x-on:click="q = ''; load(); at('sv-q')">{{ $say('pick_clear') }}</x-bs-admin::button>
                            </div>
                        </template>
                        <template x-if="mode === 'list' && ! none && list.length > 0">
                            <div class="flex flex-col gap-0.5">
                                <template x-for="p in list" :key="p.ulid">
                                    <label class="flex min-h-control items-start gap-2.5 rounded px-2 py-2 any-pointer-coarse:min-h-hit" x-bind:class="shut(p) ? 'cursor-not-allowed' : 'cursor-pointer hover:bg-surface-hover'">
                                        {{-- a locked one keeps its place in the keyboard's order, so its reason can be read --}}
                                        <input type="checkbox" class="tick-box mt-0.5 shrink-0 aria-disabled:cursor-not-allowed aria-disabled:opacity-60" x-bind:id="'sv-pick-' + p.ulid" x-bind:checked="sel.includes(p.ulid)"
                                               x-bind:aria-disabled="shut(p) ? 'true' : 'false'" x-bind:aria-describedby="p.long ? null : 'sv-why-' + p.ulid"
                                               x-on:click="if (shut(p)) { $event.preventDefault(); }" x-on:change="flip(p)">
                                        <span class="flex min-w-0 flex-1 flex-col gap-px leading-snug [overflow-wrap:anywhere]">
                                            <span class="text-body" x-bind:class="shut(p) ? 'text-text-muted' : 'text-text-strong'" x-text="p.title"></span>
                                            <span class="text-caption text-text-muted" x-text="p.meta"></span>
                                            <template x-if="! p.long"><span class="text-caption text-warning-text" x-bind:id="'sv-why-' + p.ulid">{{ $say('pick_short', ['words' => $max['words']]) }}</span></template>
                                        </span>
                                    </label>
                                </template>
                                <template x-if="more">
                                    <x-bs-admin::button variant="outline" color="secondary" class="my-1.5 self-center" x-bind:aria-disabled="moreBusy ? 'true' : 'false'" x-on:click="if (! moreBusy) { load(list[list.length - 1].ulid); }"><x-bs-admin::icon name="ri-arrow-down" class="size-ic" />{{ $say('pick_more') }}</x-bs-admin::button>
                                </template>
                                <template x-if="full"><p class="m-0 px-2 py-2 text-caption text-text-muted" x-text="q.trim() === '' ? @js($say('pick_capped', ['max' => $max['listed']])) : @js($say('pick_capped_q', ['max' => $max['listed']]))"></p></template>
                            </div>
                        </template>
                    </div>
                    <x-slot:footer>
                        <span class="min-w-0 text-caption text-text-muted min-[600px]:flex-1 min-[600px]:basis-40 min-[600px]:self-center" x-text="mode === 'list' ? count : ''"></span>
                        <x-bs-admin::button variant="outline" color="secondary" x-on:click="pk = false">{{ __('admin.cancel') }}</x-bs-admin::button>
                        <x-bs-admin::button x-bind:aria-disabled="sel.length === 0 || sending ? 'true' : 'false'" x-bind:aria-busy="sending ? 'true' : 'false'" x-on:click="take()"><x-bs-admin::icon name="ri-check" class="size-ic" /><span x-text="sel.length === 0 ? @js($say('pick_use_none')) : @js($say('pick_use')).replace(':n', sel.length)">{{ $say('pick_use_none') }}</span></x-bs-admin::button>
                    </x-slot:footer>
                </x-bs-admin::modal>
            </div>
        @endunless
    </div>
    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" />
</x-bs-admin::settings-shell>
