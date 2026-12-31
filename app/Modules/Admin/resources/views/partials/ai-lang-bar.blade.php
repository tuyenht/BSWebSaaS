{{-- The language bar of an editor in several languages, with «Dịch bằng AI» (Concerns\TranslatesWithAi):
     the content editor (board 07), the product editor (board 09) and the form editor (board 15) draw the same
     bar, run and job card.
     Takes $langBar, $langManage, $focus (the field a version opens on), $aiBar, $aiMarks, $locale, $glyph,
     $lockUnder (true: the plan's
     lock as board 15 draws it, one band under the bar; else board 09's, a band above it and a line under
     the button) and $sourceLine (the editor's own words under the bar on the source version; null: the
     bar's). --}}
@php
    $lockUnder ??= false;
    $sourceLine ??= null;
    // locked: «Xem gói nâng cấp» for a member who may take a higher plan, else whom to ask
    $planOn = ($aiBar['locked'] ?? false) && \App\Modules\Admin\Support\UpgradeInvitation::mayTake();
    // where the lock's button leads and its words, also named by the message of the locked «Dịch»
    $planWay = $planOn ? \App\Modules\Admin\Support\UpgradeInvitation::way() : null;
    // that message for who may take a plan: it names the button only where one is drawn
    $planToast = fn (string $names, string $none): string => __(($planWay['href'] ?? '') !== '' ? $names : $none, ['button' => $planWay['label'] ?? '']);
    // the lock's mark in that message: drawn here, since an icon tag written inside the button's own attribute is
    // compiled as part of the tag and breaks the button
    $lockMark = ($aiBar['locked'] ?? false) ? \Illuminate\Support\Facades\Blade::render($lockUnder ? '<x-bs-admin::icon name="ri-lock" class="size-4" />' : '<x-bs-admin::icon name="ri-lock-2" class="size-4" />') : '';
    // why «Dịch sang N ngôn ngữ» is off (Concerns\TranslatesWithAi), or null while it may run
    $aiWhy = $aiBar['why'] ?? null;
    // the button that runs (not drawn for a member who may not edit, nor while the plan locks it)
    $aiRuns = $aiBar !== [] && ! ($aiBar['locked'] ?? false);
    // no word left (never while the plan locks the assistant, whose own band says why)
    $aiOut = $aiRuns ? ($aiBar['out'] ?? null) : null;
@endphp
{{-- A run of «Dịch sang N ngôn ngữ» / «Dịch bản X» (boards 07 and 09, Concerns\TranslatesWithAi): the plan of the whole
     run first, then one part per language, `parts` at once, each version filled in as soon as it is written;
     the job card above the bar says how far it is, and «Hủy» sends no further part (what finished stays and
     is the only thing charged). «Dịch lại bản X» (a version that holds text) asks first with the editor's
     confirmation ($bsConfirm): the version's text is replaced, using the plan's words; only a confirmed
     run is sent, with `replace` and the plan's fingerprint of the version (refused once it changed). The wrapper only shares the run's state between the card and the button. --}}
<div class="contents" wire:key="ai-bar-{{ md5(($aiBar['ask']['note'] ?? '').'|'.$locale) }}" @if ($aiRuns) x-data="{
         aiBusy: false, aiAsking: false, aiAskText: '', aiAskDone: null, aiPending: [], aiStop: false, aiMany: false, aiTitle: '', aiWords: 0, aiSum: 0, aiTotal: 0, aiDone: 0, aiCharged: 0, aiLeft: null,
         aiBar: {{ Js::from(['close' => __('admin.close'), 'targets' => $aiBar['targets'] ?? [], 'names' => $aiBar['names'] ?? [], 'label' => $aiBar['label'] ?? '', 'many' => $aiBar['many'] ?? false, 'replace' => $aiBar['replace'] ?? false, 'ask' => $aiBar['ask'] ?? [], 'job' => $aiBar['job'] ?? []]) }},
         aiNum(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.') },
         aiFill(text, values) { return Object.entries(values).reduce((s, [k, v]) => s.replaceAll(':' + k, v), String(text ?? '')) },
         aiAskBox(text) {
             return new Promise((done) => {
                 this.aiAskText = text; this.aiAskDone = done; this.aiAsking = true;
                 this.$nextTick(() => this.$refs.aiAskOk && this.$refs.aiAskOk.focus());
             });
         },
         aiAskEnd(ok) { this.aiAsking = false; const done = this.aiAskDone; this.aiAskDone = null; if (done) done(ok) },
         aiBack() { this.$nextTick(() => this.$refs.aiBtn && this.$refs.aiBtn.focus()) },
         aiDrop(codes) { this.aiPending = this.aiPending.filter((c) => ! codes.includes(c)) },
         aiToast(text, error) { $dispatch('bs-toast', error ? { text, icon: 'error', stay: true, close: this.aiBar.close } : { text }) },
         aiUnit() {
             return this.aiMany
                 ? this.aiFill(this.aiBar.job.unitMany, { done: this.aiDone, total: this.aiTotal, words: this.aiNum(this.aiSum) })
                 : this.aiFill(this.aiBar.job.unitOne, { words: this.aiNum(this.aiWords) });
         },
         async aiStart() {
             if (this.aiBusy) return;
             Object.assign(this, { aiBusy: true, aiStop: false, aiMany: this.aiBar.many, aiTitle: this.$refs?.aiBtn?.getAttribute('aria-label') || this.aiBar.label, aiDone: 0, aiCharged: 0, aiLeft: null });
             let plan = null;
             try { plan = await $wire.aiTranslatePlan(this.aiBar.targets, this.aiBar.replace) } catch (e) {}
             if (! plan || ! plan.ok) { this.aiToast(plan ? plan.message : this.aiBar.job.failed, true); this.aiBusy = false; return }
             if (this.aiBar.replace) {
                 const ask = this.aiBar.ask;
                 this.aiBusy = false;
                 const text = this.aiFill(ask.text, { words: this.aiNum(plan.words) });
                 const ok = ask.panel
                     ? await this.aiAskBox(text)
                     : await $bsConfirm({ icon: 'warning', title: ask.title, text, note: ask.note, noteIcon: ask.noteIcon, confirm: ask.ok, cancel: ask.cancel }).catch(() => false);
                 this.aiBack();
                 if (! ok || this.aiBusy) return;
                 this.aiBusy = true;
             }
             this.aiWords = plan.words; this.aiTotal = plan.codes.length; this.aiSum = plan.total ?? plan.words * plan.codes.length; this.aiPending = [...plan.codes];
             if (! this.aiMany) {
                 const code = plan.codes[0];
                 this.aiToast(this.aiFill(this.aiBar.job.startOne, { lang: this.aiBar.names[code] ?? code }));
                 try { await $wire.aiTranslate(code, this.aiBar.replace, plan.version) } catch (e) {}
                 this.aiBusy = false; this.aiPending = [];
                 return;
             }
             this.aiToast(this.aiFill(this.aiBar.job.startMany, { count: this.aiTotal }));
             const queue = [...plan.codes];
             let failed = false;
             const part = async () => {
                 while (queue.length && ! this.aiStop && ! failed) {
                     const code = queue.shift();
                     let answer = null;
                     try { answer = await $wire.aiTranslatePart(code) } catch (e) {}
                     if (answer && answer.ok) {
                         this.aiDone++; this.aiCharged += answer.words;
                         this.aiLeft = this.aiLeft === null ? answer.left : Math.min(this.aiLeft, answer.left);
                         Promise.resolve($wire.aiTranslateShow(code)).catch(() => {}).finally(() => this.aiDrop([code]));
                     } else {
                         failed = true;
                         this.aiToast(answer ? answer.message : this.aiBar.job.failed, true);
                         this.aiDrop([code]);
                     }
                     if (failed || this.aiStop) this.aiDrop(queue);
                 }
             };
             await Promise.all(Array.from({ length: Math.max(1, Math.min(plan.parts, plan.codes.length)) }, part));
             const stopped = this.aiStop, charged = this.aiNum(this.aiCharged);
             this.aiBusy = false;
             if (stopped) {
                 this.aiToast(this.aiDone ? this.aiFill(this.aiBar.job.cancelSome, { done: this.aiDone, words: charged }) : this.aiBar.job.cancelNone);
             } else if (! failed) {
                 this.aiToast(this.aiFill(this.aiBar.job.doneMany, { count: this.aiDone, words: charged, left: this.aiNum(this.aiLeft ?? 0) }));
             }
             await $wire.aiTranslateShow(null);
             this.aiPending = [];
         },
     }" @endif>
    @if (($aiBar['locked'] ?? false) && ! $lockUnder)
        {{-- board 09 #spe-ai-lock: above the bar while the plan gives no AI words and no paid lot is live, what the assistant does and that the
             plan has none; «Xem gói nâng cấp» for a member who may take a higher plan (leading where every
             plan lock does), else whom to ask --}}
        <div id="spe-ai-lock" role="note" class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-surface-muted px-3 py-2 text-small leading-normal text-text" data-ai-lock-band>
            <x-bs-admin::icon name="ri-sparkling-2" :class="$glyph.' text-text-muted'" />
            <span class="min-w-0 flex-[1_1_200px]">{{ __('catalog.ai.lock_banner') }}@if (! $planOn) <span data-plan-lock-ask>{{ __('admin.plan_lock.ask') }}</span>@endif</span>
            @if ($planOn)
                <x-bs-admin::plan-lock icon="ri-vip-crown" :offer="true" data-ai-lock-plan />
            @endif
        </div>
    @endif
    @if ($aiRuns && ($aiBar['ask']['panel'] ?? false))
        {{-- board 09 «Dịch lại bản X?»: the shared `.sx-ud` dialog (admin-unsaved.css), Dịch lại / Hủy; Escape or a click outside says no --}}
        <div x-show="aiAsking" x-cloak class="sx-udw" data-pos="center" x-on:click.self="aiAskEnd(false)" x-on:keydown.escape.window="aiAsking && aiAskEnd(false)">
            <div class="sx-ud" role="alertdialog" aria-modal="true" x-trap="$drawn(aiAsking)" aria-labelledby="spe-retr-t" aria-describedby="spe-retr-d" data-ai-ask>
                <h2 id="spe-retr-t">{{ $aiBar['ask']['title'] ?? '' }}</h2>
                <p id="spe-retr-d" x-text="aiAskText"></p>
                <p>{{ $aiBar['ask']['note'] ?? '' }}</p>
                <div class="sx-ud-foot">
                    <button type="button" id="spe-retr-ok" x-ref="aiAskOk" class="sx-ud-b sx-ud-p hit-area" data-ud="p" data-ai-ask-ok x-on:click="aiAskEnd(true)">{{ $aiBar['ask']['ok'] ?? '' }}</button>
                    <button type="button" class="sx-ud-b sx-ud-s hit-area" data-ud="s" data-ai-ask-no x-on:click="aiAskEnd(false)">{{ $aiBar['ask']['cancel'] ?? '' }}</button>
                </div>
            </div>
        </div>
    @endif
    @if ($aiRuns)
        {{-- the run's job card (board 07 «.jb»): what runs, how far, «Hủy»; gone once the run ends or is cancelled --}}
        <x-bs-admin::job-card tone="wait" icon="ri-loader-4" :spin="true" x-show="aiBusy && ! aiStop" x-cloak data-ai-job>
            <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 text-body leading-[1.45] font-semibold text-text-strong">
                <span x-text="aiTitle"></span>
                <span class="text-small font-medium text-text-muted" x-text="aiUnit()"></span>
            </div>
            <p class="mt-0.5 text-small leading-normal text-pretty text-text-muted">{{ $aiBar['job']['note'] ?? '' }}</p>
            <x-slot:actions>
                <x-bs-admin::button variant="outline" color="neutral" size="sm" data-ai-cancel x-on:click="aiStop = true">
                    <x-bs-admin::icon name="ri-close" :class="$glyph" />{{ $aiBar['job']['cancel'] ?? __('admin.cancel') }}
                </x-bs-admin::button>
            </x-slot:actions>
        </x-bs-admin::job-card>
    @endif
{{-- The language bar (boards 07 and 09): the version open and the state of every other; another version
     opens in this editor with its own link, through the unsaved-changes question, its first field focused. --}}
<x-bs-admin::lang-bar :langs="$langBar" :manage="$langManage" :focus="$focus" :ai-lines="$aiMarks[$locale]['lines'] ?? []" :busy="$aiRuns" :source-note="$sourceLine">
    @if ($aiOut !== null)
        <x-slot:under>
            <x-bs-admin::ai-words-out id="lb-ai-out" wire:key="lb-ai-out" :may="$aiOut['may']" :url="$aiOut['url']" :text="$aiWhy" />
        </x-slot:under>
    @endif
    @if (($aiBar['locked'] ?? false) && $lockUnder)
        {{-- board 15 «Dịch — đang khóa»: the band under the bar says why; pressed, a message that stays until it is closed does --}}
        <x-slot:actions>
            <x-bs-admin::button variant="outline" color="secondary" size="sm" class="whitespace-nowrap" data-ai-locked
                                aria-label="{{ __('catalog.ai.lock_aria') }}" title="{{ __('catalog.ai.lock_aria') }}" aria-describedby="lb-ai-lock" aria-disabled="true"
                                x-on:click="$dispatch('bs-toast', { text: {{ Js::from($planOn ? $planToast('form_builder.ai.lock_toast', 'form_builder.ai.lock_note') : __('form_builder.ai.lock_toast_ask')) }}, icon: {{ Js::from($lockMark) }}, stay: true, close: {{ Js::from(__('admin.close')) }} })">
                <x-bs-admin::icon name="ri-lock" :class="$glyph" />{{ __('catalog.ai.short') }}
            </x-bs-admin::button>
        </x-slot:actions>
    @elseif ($aiBar['locked'] ?? false)
        {{-- board 09 «Dịch — đang khóa»: the plan gives no AI words and no paid lot is live; the line under it says so, with «Xem gói
             nâng cấp» for a member who may take a higher plan (leading where every plan lock
             does). Pressed, it says why in a message that stays until it is closed, with the lock (board 09 SG16) --}}
        <x-slot:actions>
            <span class="inline-flex min-w-0 max-w-full flex-col items-end gap-1 has-[a]:mb-2">
                <x-bs-admin::button variant="soft" color="primary" size="sm" class="whitespace-nowrap" data-ai-locked
                                    aria-label="{{ __('catalog.ai.lock_aria') }}" title="{{ $aiWhy }}" aria-describedby="lb-ai-lk" aria-disabled="true"
                                    x-on:click="$dispatch('bs-toast', { text: {{ Js::from($planOn ? $planToast('catalog.ai.lock_toast', 'catalog.ai.locked') : __('catalog.ai.lock_toast_ask')) }}, icon: {{ Js::from($lockMark) }}, stay: true, close: {{ Js::from(__('admin.close')) }} })">
                    <x-bs-admin::icon name="ri-lock-2" :class="$glyph" />{{ __('catalog.ai.short') }}
                </x-bs-admin::button>
                <span class="flex flex-col items-end text-end text-caption leading-normal text-text-muted [overflow-wrap:anywhere]" id="lb-ai-lk">
                    <span>{{ __('catalog.ai.lock_note') }}</span>
                    @if ($planWay !== null && $planWay['href'] !== '')
                        <a class="inline-flex min-h-hit items-start pt-0.5 font-semibold text-primary-text underline hover:decoration-2" href="{{ $planWay['href'] }}" @if ($planWay['plans']) wire:navigate @endif data-ai-plan>{{ $planWay['label'] }}</a>
                    @endif
                </span>
            </span>
        </x-slot:actions>
    @elseif ($aiRuns)
        {{-- «Dịch sang N ngôn ngữ» / «Dịch bản X»: «Đang dịch…» while the run lasts; off (aria-disabled, still
             focusable) says why. --}}
        <x-slot:actions>
            @if (($aiBar['quota'] ?? null) !== null)
                <span class="lb-ai-q" title="{{ $aiBar['quotaTip'] }}" @if ($aiBar['low'] ?? false) data-low @endif>
                    <x-bs-admin::icon name="ri-sparkling-2" :class="$glyph" />{{ $aiBar['quota'] }}
                </span>
            @endif
            <div class="inline-flex">
                <x-bs-admin::button variant="soft" color="primary" size="sm" data-ai-translate x-ref="aiBtn"
                                    aria-label="{{ $aiBar['label'] }}" title="{{ $aiWhy ?? $aiBar['tip'] }}" aria-describedby="{{ $aiOut !== null ? 'lb-ai-out' : 'lb-ai-why' }} lb-ai-pv"
                                    :aria-disabled="$aiWhy !== null ? 'true' : null" x-bind:aria-busy="aiBusy ? 'true' : null"
                                    x-on:click="if ($el.getAttribute('aria-disabled') === 'true') { $dispatch('bs-toast', { text: $el.title }); return } aiStart()">
                    <x-bs-admin::icon name="ri-sparkling-2" :class="$glyph" x-show="! aiBusy" />
                    <x-bs-admin::icon name="ri-loader-4" :class="$glyph.' animate-spin motion-reduce:animate-none'" x-show="aiBusy" x-cloak />
                    <span class="lb-ai-tx" x-show="! aiBusy">{{ $aiBar['label'] }}</span>
                    <span class="lb-ai-tx" x-show="aiBusy" x-cloak>{{ $aiBar['busy'] }}</span>
                </x-bs-admin::button>
                <span id="lb-ai-why" class="sr-only">{{ $aiWhy ?? $aiBar['tip'] }}</span>
                <span id="lb-ai-pv" class="sr-only">{{ $aiBar['privacy'] }}</span>
            </div>
        </x-slot:actions>
    @endif
</x-bs-admin::lang-bar>
@if (($aiBar['locked'] ?? false) && $lockUnder)
    {{-- board 15 #bm-tr-lock: what the translation does and that the plan has none, with «Xem gói nâng cấp» for a
         member who may take a higher plan (leading where every plan lock does), else whom to ask --}}
    <div id="lb-ai-lock" role="note" class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-surface-muted px-3 py-2 text-small leading-normal text-text" data-ai-lock-band>
        <x-bs-admin::icon name="ri-translate-2" :class="$glyph.' text-text-muted'" />
        <span class="min-w-0 flex-[1_1_200px]">{{ __('form_builder.ai.lock_band') }}</span>
        <x-bs-admin::plan-lock icon="ri-vip-crown" :offer="$planOn" :ask="__('admin.pu.ask_billing')" data-ai-lock-plan />
    </div>
@endif
@if (($aiBar['quota'] ?? null) !== null)
    {{-- AI is on: what the button sends, and where (the owner's privacy wording goes here) --}}
    <p class="m-0 text-caption text-text-muted">{{ $aiBar['privacy'] }}</p>
@endif
</div>
