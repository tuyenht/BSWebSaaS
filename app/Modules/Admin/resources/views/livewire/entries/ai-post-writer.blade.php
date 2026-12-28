@php
    // The writing panel's frame: the shared dialog in its working size, the steps under its header, one view
    // per step, one row of actions. Closed, the dialog stays in the page empty, so the way back to the button
    // that opened it is kept. The quality dialog stands beside it, not in it: Escape closes the top one only.
    $icon = 'size-(--icon-sm) shrink-0';
    // the kind «Chỉ tiêu đề & mô tả SEO» has no outline: its second step is the suggestion itself
    $seoKind = $open && $seoOnly && ! $asks; // the question about a draft stands under a post's own steps
    $steps = $seoKind ? ['brief', 'draft'] : ['brief', 'outline', 'draft', 'check'];
    $now = $seoKind && $onPair ? 'draft' : $step;
    $stepAt = array_search($now, $steps, true);
    $seoTip = $seoKind ? __('entries.write_ai.seo_tip', ['least' => $least, 'most' => $most, 'left' => \App\Modules\Admin\Support\Ai\AiSeoRun::number(max(0, $left - $most))]) : '';
    $isDraft = $open && $refusal === '' && ! $asks && $step === 'draft' && $draft !== null;
    $isCheck = $open && $refusal === '' && ! $asks && $step === 'check' && $draft !== null;
    $isBrief = $open && $refusal === '' && ! $asks && $step === 'brief';
    $isOutline = $open && $refusal === '' && ! $asks && $step === 'outline' && $order !== [];
    // a fault stands at its field; it is said on top when that field is not on the screen
    $atField = $problem !== null && match (true) {
        $isBrief => in_array($problem['field'], ['topic', 'keyword', 'further_keywords', 'notes', 'links', 'references'], true),
        $isOutline => in_array($problem['row'], $order, true),
        default => false,
    };
@endphp
{{-- leaving(): a draft that holds texts nobody put into the post is asked about before the panel closes, unless
     the page was found to hold already all the draft holds; the question comes after the key press that
     asked for it, or that same press would answer it. refocus(): a redraw
     that took the focused button away, or turned it off, leaves the focus at the row it
     was in (data-aw-keep), never on a button there, which may be one that is paid for; else in the panel. land(): the focus that comes
     into the panel as it opens goes on to the topic, where there is one. drawn(): the state of the draft shown at
     this moment, as a copy (an answer still on its way changes $wire.seen in place); every press that spends words
     sends it along. aim(): a press names the state shown as it goes down, and keeps it for every click it makes: a
     pointer and Space click as they come up, a held Enter goes on clicking, but never a button the focus came to meanwhile. The copy lasts until that key or pointer
     goes down anew, or a while after it came up; nothing else ends it, as a held key may go on clicking after ⌘ went
     down or the window lost the focus, and its coming up may never be told. from(): what a click made now comes
     from, said by every sign of a key or pointer and only for a while after it, as its click follows at once: a click
     with no press of its own (a screen reader's) names the state of the moment. claim(): the draft a new post takes
     along at its first save; none once the person chose to start another one, until that one is there.
     drawnCheck(): the same for a press on the checks: the mark of the checks drawn at that moment.
     atStep(): the button of a step just opened, and the top of its checks, come into sight on a small screen.
     toSuggestion(): the panel closes and the focus goes to the editor's own suggestion for Google, or to the field named.
     askSeo() and useSeo(): the kind that writes only the title and description for Google asks the editor for its own
     suggestion, and puts it in; both name what was shown. One at a time; what the editor answers is said here
     (hearSeo), or on the page once the panel is closed. An answer that never came is said too, and askSeo() names its
     press until it hears of a suggestion, so the next press shows one already charged for. What was said goes with the
     kind and the step it was said at. landSeo(): a suggestion that came in takes the focus. --}}
<div x-data="{
         wide: false, rules: false, opening: false,
         aimed: {}, by: '', since: null, at: '', row: null,
         seoBusy: false, seoSaid: '', seoLand: null, seoPress: '',
         state() { return JSON.parse(JSON.stringify($wire.seen ?? null)); },
         from(by) {
             this.by = by;
             clearTimeout(this.since);
             this.since = setTimeout(() => { this.by = ''; }, 400);
         },
         aim(event) {
             const by = event.type === 'pointerdown' ? 'pointer' : event.key;
             if (event.button || ! ['pointer', ' ', 'Enter'].includes(by)) return;
             if (event.repeat && this.aimed[by] && this.aimed[by].on !== event.target) return event.preventDefault();
             this.from(by);
             if (! event.repeat || ! this.aimed[by]) this.aimed[by] = { on: event.target, at: this.state(), mark: $wire.checked?.mark ?? null };
         },
         release(by) {
             const press = this.aimed[by];
             if (! press) return;
             if (by !== 'Enter') this.from(by);
             setTimeout(() => { if (this.aimed[by] === press) delete this.aimed[by]; }, 400);
         },
         drawn() {
             const press = this.aimed[this.by];
             return press ? press.at : this.state();
         },
         drawnCheck() {
             const press = this.aimed[this.by];
             return press ? (press.mark ?? null) : ($wire.checked?.mark ?? null);
         },
         claim() {
             if ($wire.$parent && ($wire.ulid ?? null) === null) $wire.$parent.writerDraft = $wire.asks || $wire.fresh ? null : ($wire.seen?.ulid ?? null);
         },
         async askSeo() {
             if (this.seoBusy) return;
             const at = $wire.seo?.at ?? null;
             this.seoPress = this.seoPress || Date.now().toString(36) + Math.random().toString(36).slice(2);
             const answer = await this.seoAnswer(() => $wire.$parent.suggestSeoInWriter(at, this.seoPress));
             if (! answer?.ok) return;
             this.seoPress = '';
             if (! $wire.shown) return;
             this.seoLand = at ?? '';
             if ($wire.seoBack) await $wire.$set('seoBack', false);
             setTimeout(() => this.landSeo());
         },
         async useSeo() {
             if (this.seoBusy) return;
             const saw = $wire.seo?.saw ?? '';
             const answer = await this.seoAnswer(() => $wire.$parent.acceptSeoInWriter(saw));
             if (answer?.ok && $wire.shown) this.toSuggestion('entry-seo-title');
         },
         async seoAnswer(ask) {
             this.seoBusy = true;
             this.seoSaid = '';
             let answer = null;
             try {
                 answer = await ask();
             } catch (e) {
                 if (! e?.status || e.status >= 500) answer = { ok: false, said: this.$root.dataset.lost };
             }
             this.seoBusy = false;
             this.hearSeo(answer?.said ?? '');
             return answer;
         },
         hearSeo(said) {
             if (said === '') return;
             if ($wire.shown && $wire.seoOnly) this.seoSaid = said;
             else window.dispatchEvent(new CustomEvent('bs-toast', { detail: { text: said, icon: 'error', stay: true, close: this.$root.dataset.close } }));
         },
         landSeo() {
             const pair = this.seoLand === null ? null : this.$root.querySelector('[data-aw-seo-pair]');
             if (! pair || pair.dataset.awSeoPair === this.seoLand) return;
             this.seoLand = null;
             pair.focus();
         },
         toSuggestion(field = '') {
             $wire.shown = false;
             $wire.shut().then(() => setTimeout(() => {
                 const ask = document.querySelector('[data-seo-ask]');
                 const head = document.getElementById(ask?.closest('[role=region]')?.getAttribute('aria-labelledby') ?? '');
                 if (head?.getAttribute('aria-expanded') === 'false') head.click();
                 const to = document.getElementById(field) ?? ask;
                 setTimeout(() => { to?.focus(); to?.scrollIntoView({ block: 'center' }); });
             }));
         },
         land() {
             if (! this.opening || ! document.activeElement?.closest('[role=dialog]') || ! this.$root.querySelector('[aria-current=step]')) return;
             this.opening = false;
             this.$root.querySelector('#aw-topic')?.focus({ preventScroll: true });
         },
         leaving() {
             if (! ['draft', 'check'].includes($wire.step) || $wire.seen === null || $wire.asks) return false;
             if (! $wire.checked?.busy && ($wire.inserted.length > 0 || $wire.inPage || this.$root.querySelector('[data-aw-main=close]'))) return false;
             setTimeout(() => { $wire.ask = 'close'; });
             return true;
         },
         atStep() {
             if (this.at === $wire.step) return;
             this.at = $wire.step;
             ['[aria-current=step]', '[data-aw-score]'].forEach((to) => this.$root.querySelector(to)?.scrollIntoView({ block: 'nearest', inline: 'nearest' }));
         },
         keep(at) { this.row = at.closest('[data-aw-keep]'); },
         refocus() {
             const now = document.activeElement;
             if (! $wire.shown || $wire.ask !== '' || this.rules || (now !== document.body && ! now?.disabled)) return;
             const near = this.row?.isConnected ? this.row : now?.closest('[data-aw-row]')?.querySelector('button:enabled');
             (near ?? this.$root.querySelector('[aria-current=step]'))?.focus({ preventScroll: true });
         },
     }" data-ai-writer data-close="{{ __('admin.close') }}" data-lost="{{ __('entries.write_ai.seo_lost') }}"
     x-init="$wire.$hook('morphed', () => $nextTick(() => { atStep(); refocus(); land(); landSeo(); })); ['seoOnly', 'seoBack'].forEach((at) => $wire.$watch(at, () => { seoSaid = ''; }));@if ($atOnce) $nextTick(() => { opening = true; $wire.open(); });@endif"
     x-effect="claim()"
     x-on:ai-writer-open.window="opening = true; seoSaid = ''" x-on:focusin="keep($event.target); land()"
     x-on:click.capture="keep($event.target)"
     x-on:pointerdown.window.capture="aim($event)" x-on:keydown.window.capture="aim($event)" x-on:pointercancel.window.capture="delete aimed.pointer"
     x-on:pointerup.window.capture="release('pointer')" x-on:keyup.window.capture="release($event.key)"
     x-on:keydown.window="if ($event.key === 'Enter' && ($event.ctrlKey || $event.metaKey) && ! $event.isComposing && ! $event.repeat && $wire.shown && ! rules && $wire.ask === '') { $event.preventDefault(); $wire.seoOnly ? $root.querySelector('[data-aw-seo-main]')?.click() : $wire.runStep(drawn(), $root.querySelector('[data-aw-main]')?.dataset.awMain ?? null); }">
    <x-bs-admin::modal work model="shown" dismiss="shut" hold="leaving()" :title="__('entries.write_ai.title')"
                       :subtitle="__('entries.write_ai.context', ['title' => trim($title) !== '' ? $title : __('entries.write_ai.new_post')])"
                       :close-label="__('entries.write_ai.close_label')">
        <x-slot:lead>
            <span class="flex size-8 shrink-0 items-center justify-center rounded-md bg-primary-soft text-primary-text"><x-bs-admin::icon name="ri-quill-pen" class="size-(--icon-md)" /></span>
        </x-slot:lead>
        @if ($open)
            <x-slot:tools>
                <div class="flex flex-wrap items-center gap-2 max-[599.98px]:order-last max-[599.98px]:w-full">
                    <x-bs-admin::button variant="outline" color="neutral" size="sm" x-on:click="rules = true" :title="__('entries.write_ai.quality_tip')" aria-haspopup="dialog">
                        <x-bs-admin::icon name="ri-file-shield-2" :class="$icon" />{{ __('entries.write_ai.quality') }}
                    </x-bs-admin::button>
                    <span data-aw-quota title="{{ $quota['quotaTip'] }}" @class(['inline-flex items-center gap-1 whitespace-nowrap text-caption font-semibold', 'text-text-muted' => ! $quota['low'], 'text-warning-text' => $quota['low']])>
                        <x-bs-admin::icon name="ri-sparkling-2" :class="$icon" />{{ $quota['quota'] }}<span class="sr-only">. {{ $quota['quotaTip'] }}</span>
                    </span>
                </div>
                <x-bs-admin::button variant="ghost" color="primary" icon class="max-[599.98px]:hidden" x-on:click="wide = ! wide"
                                    :title="__('entries.write_ai.widen')" x-bind:title="wide ? {{ \Illuminate\Support\Js::from(__('entries.write_ai.narrow')) }} : {{ \Illuminate\Support\Js::from(__('entries.write_ai.widen')) }}"
                                    :aria-label="__('entries.write_ai.widen')" x-bind:aria-label="wide ? {{ \Illuminate\Support\Js::from(__('entries.write_ai.narrow')) }} : {{ \Illuminate\Support\Js::from(__('entries.write_ai.widen')) }}">
                    <x-bs-admin::icon name="ri-fullscreen" class="size-5" x-show="! wide" />
                    <x-bs-admin::icon name="ri-fullscreen-exit" class="size-5" x-show="wide" x-cloak />
                </x-bs-admin::button>
            </x-slot:tools>
            <x-slot:bar>
                <nav aria-label="{{ __('entries.write_ai.steps') }}" class="shrink-0 overflow-x-auto border-b border-border bg-surface-muted px-3 py-2 min-[600px]:px-4">
                    <ol class="m-0 flex list-none items-center gap-1 p-0">
                        @foreach ($steps as $i => $name)
                            @php($can = $name !== $now && in_array($name, $reachable, true))
                            <li class="flex items-center gap-1">
                                <button type="button" wire:click="goTo('{{ $name }}')" @disabled(! $can && $name !== $now) @if ($name === $now) aria-current="step" @endif
                                        title="{{ __($seoKind && $name === 'draft' ? 'entries.write_ai.seo_part' : 'entries.write_ai.step_'.$name.'_tip') }}"
                                        @class(['hit-area inline-flex min-h-control-row items-center gap-1.5 whitespace-nowrap rounded px-2 text-caption', 'bg-primary-soft font-semibold text-primary-text' => $name === $now, 'font-medium text-text hover:bg-surface-hover' => $can, 'font-medium text-text-muted' => ! $can && $name !== $now])>
                                    <span aria-hidden="true" @class(['flex size-[calc(1.125rem+var(--user-text-boost))] items-center justify-center rounded-full font-bold', 'bg-primary text-white' => $name === $now, 'bg-success-soft text-success-text' => $i < $stepAt, 'bg-surface-hover text-text-muted' => $i > $stepAt])>{{ $i + 1 }}</span>{{ __('entries.write_ai.step_'.$name) }}
                                </button>
                                @if (! $loop->last)<x-bs-admin::icon name="ri-arrow-right-s" class="size-(--icon-sm) shrink-0 text-text-muted" />@endif
                            </li>
                        @endforeach
                    </ol>
                </nav>
                {{-- here, where no scrolling hides it: a poll out of sight does not run --}}
                @if ($polls)
                    <span wire:poll.2500ms.visible="poll" wire:key="aw-poll" class="block h-px shrink-0" aria-hidden="true"></span>
                @endif
            </x-slot:bar>
            <x-slot:footer>
                @includeWhen($refusal === '' && ! $asks, 'admin::livewire.entries.partials.ai-writer.'.($seoKind ? 'seo-foot' : 'foot'))
            </x-slot:footer>

            @if ($notice !== '' && ! $atField)
                <x-bs-admin::alert :color="$told ? 'success' : 'warning'" :icon="$told ? 'ri-checkbox-circle' : 'ri-error-warning'" :role="$told ? 'status' : 'alert'" data-aw-notice>{{ $problem !== null && $problem['row'] === null ? $problem['text'] : $notice }}</x-bs-admin::alert>
            @endif
            @include('admin::livewire.entries.partials.ai-writer.card')
            @if ($isBrief && $seoKind)
                <x-bs-admin::alert color="warning" icon="ri-error-warning" x-show="seoSaid !== ''" x-cloak data-aw-seo-said wire:key="aw-seo-said"><span x-text="seoSaid"></span></x-bs-admin::alert>
            @endif
            @if ($isBrief && $seoKind && $onPair)
                @include('admin::livewire.entries.partials.ai-writer.seo')
            @elseif ($isBrief)
                @include('admin::livewire.entries.partials.ai-writer.brief')
            @elseif ($isOutline)
                @include('admin::livewire.entries.partials.ai-writer.outline')
            @elseif ($isDraft)
                @include('admin::livewire.entries.partials.ai-writer.draft')
            @elseif ($isCheck)
                @include('admin::livewire.entries.partials.ai-writer.check')
            @endif
        @endif
    </x-bs-admin::modal>
    @includeWhen($isDraft || $isCheck, 'admin::livewire.entries.partials.ai-writer.dialogs')
    @include('admin::livewire.entries.partials.ai-writer.quality')
</div>
