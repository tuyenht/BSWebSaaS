{{-- «Mã trang» of «Trình dựng» (board 27), opened by «Mã trang (chữ để dịch)» on «⋯»: a drawer from the right
     (about 540px, the whole width below 640px) over a dimmed page. «Chữ để dịch»: this version's text as
     lines to copy (the editor's pageCode, read afresh on each opening) and a box to paste the AI tool's
     answer, checked as it is typed (checkPageCode: a report in plain words, tinted when something is
     missing) and put into the unsaved form by «Áp dụng vào bản …» (applyPageCode). «Dữ liệu khối (kỹ
     thuật)»: the blocks as stored data, read-only — not offered when a prop names a picture by its
     number (§2.4). Escape, ✕ or a click outside closes it and the focus goes back to «⋯». Its state
     is the builder's `code`; the inside is Alpine part bsPageCode (admin-builder.js) and never redrawn
     by Livewire (wire:ignore). Takes $localeLabel. --}}
@php
    $pcSay = [];
    foreach (['count', 'copied', 'copy_fail', 'call_err'] as $pcKey) {
        $pcSay[$pcKey] = __('entries.code.'.$pcKey);
    }
    $pcGlyph = 'size-[calc(1rem+var(--user-text-boost)*0.5)] shrink-0';
@endphp
<div wire:ignore x-data="bsPageCode(@js(['say' => $pcSay]))" data-pb-code>
    <div class="pb-code-scrim" x-show="code" style="display: none" x-on:click="closeCode()" aria-hidden="true"></div>
    <div class="pb-code" id="pb-code" x-ref="code" x-show="code" style="display: none" role="dialog" aria-modal="true"
         aria-label="{{ __('entries.code.label') }}" aria-describedby="pb-code-sub" x-on:input.stop x-on:change.stop>
        <div class="pb-code__hd">
            <div class="min-w-0 flex-1">
                <h2 class="pb-code__t m-0">{{ __('entries.code.title', ['lang' => $localeLabel]) }}</h2>
                <p class="pb-code__s m-0" id="pb-code-sub">{{ __('entries.code.sub') }}</p>
            </div>
            <button type="button" class="pb-ib pb-ib--sq" x-ref="x" x-on:click="closeCode()" aria-label="{{ __('entries.code.close') }}" title="{{ __('entries.code.close') }}">
                <x-bs-admin::icon name="ri-close" class="size-[calc(1.125rem+var(--user-text-boost)*0.5)]" />
            </button>
        </div>

        <div class="pb-seg pb-code__tabs" role="tablist" aria-label="{{ __('entries.code.label') }}" x-show="data !== null">
            <button type="button" class="pb-seg__b" role="tab" id="pb-code-t1" aria-controls="pb-code-p1" x-on:click="tab = 'text'"
                    x-bind:aria-selected="tab === 'text' ? 'true' : 'false'" x-bind:tabindex="tab === 'text' ? '0' : '-1'"
                    x-on:keydown.right.prevent="tab = 'data'; $nextTick(() => $refs.t2.focus())" x-on:keydown.left.prevent="tab = 'data'; $nextTick(() => $refs.t2.focus())" x-ref="t1">{{ __('entries.code.tab_text') }}</button>
            <button type="button" class="pb-seg__b" role="tab" id="pb-code-t2" aria-controls="pb-code-p2" x-on:click="tab = 'data'"
                    x-bind:aria-selected="tab === 'data' ? 'true' : 'false'" x-bind:tabindex="tab === 'data' ? '0' : '-1'"
                    x-on:keydown.right.prevent="tab = 'text'; $nextTick(() => $refs.t1.focus())" x-on:keydown.left.prevent="tab = 'text'; $nextTick(() => $refs.t1.focus())" x-ref="t2">{{ __('entries.code.tab_data') }}</button>
        </div>

        <div class="pb-code__bd">
            <div id="pb-code-p1" x-bind:role="data !== null ? 'tabpanel' : null" x-bind:aria-labelledby="data !== null ? 'pb-code-t1' : null" x-show="tab === 'text' || data === null">
                <section class="pb-code__sec" aria-labelledby="pb-code-h1">
                    <div class="pb-code__sh">
                        <h3 class="pb-code__h m-0" id="pb-code-h1">{{ __('entries.code.s1') }}</h3>
                        <span class="pb-code__n" x-show="state === 'ready'" x-text="countText()"></span>
                    </div>
                    <p class="pb-code__note m-0" role="status" x-show="state === 'loading'">{{ __('entries.code.loading') }}</p>
                    <div class="pb-code__err" x-show="state === 'error'" style="display: none">
                        <p class="m-0" role="alert">{{ __('entries.code.load_err') }}</p>
                        <x-bs-admin::button size="sm" variant="outline" color="neutral" x-on:click="load()">{{ __('entries.code.retry') }}</x-bs-admin::button>
                    </div>
                    <template x-if="state === 'ready'">
                        <div class="pb-code__stack">
                            <p class="pb-code__note m-0" x-show="segs === 0">{{ __('entries.code.empty') }}</p>
                            <textarea class="pb-code__ta" x-ref="out" readonly rows="8" spellcheck="false" aria-label="{{ __('entries.code.text_label') }}" x-bind:value="text" data-pb-code-out></textarea>
                            <div class="pb-code__row">
                                <x-bs-admin::button size="sm" x-on:click="copy()" x-bind:disabled="segs === 0" data-pb-code-copy>
                                    <x-bs-admin::icon name="ri-file-copy" :class="$pcGlyph" /> {{ __('entries.code.copy') }}
                                </x-bs-admin::button>
                                <p class="pb-code__hint m-0">{{ __('entries.code.hint1') }}</p>
                            </div>
                        </div>
                    </template>
                </section>

                <section class="pb-code__sec" aria-labelledby="pb-code-h2">
                    <h3 class="pb-code__h m-0" id="pb-code-h2">{{ __('entries.code.s2', ['lang' => $localeLabel]) }}</h3>
                    <p class="pb-code__hint m-0" id="pb-code-h2s">{{ __('entries.code.hint2') }}</p>
                    <textarea class="pb-code__ta" x-ref="paste" rows="8" spellcheck="false" x-model="paste" x-on:input="typedPaste()"
                              aria-label="{{ __('entries.code.paste_label') }}" aria-describedby="pb-code-h2s pb-code-rep"
                              placeholder="{{ __('entries.code.ph') }}" data-pb-code-paste></textarea>
                    <div class="pb-code__rep" id="pb-code-rep" role="status" aria-live="polite" x-bind:data-tone="checking ? 'idle' : (report ? report.tone : 'idle')" x-bind:class="checking || report ? 'pb-code__rep--on' : ''">
                        <p class="m-0" x-show="checking">{{ __('entries.code.checking') }}</p>
                        <template x-if="!checking && report">
                            <div class="pb-code__stack">
                                <template x-for="(l, i) in report.lines" x-bind:key="i"><p class="m-0" x-text="l"></p></template>
                            </div>
                        </template>
                    </div>
                    <div class="pb-code__row">
                        <x-bs-admin::button size="sm" x-on:click="apply()" x-bind:disabled="!canApply()" x-bind:aria-busy="applying ? 'true' : 'false'" data-pb-code-apply>
                            {{ __('entries.code.apply', ['lang' => $localeLabel]) }}
                        </x-bs-admin::button>
                        <x-bs-admin::button size="sm" variant="outline" color="neutral" x-show="paste !== ''" x-on:click="clearPaste()" data-pb-code-clear>{{ __('entries.code.clear') }}</x-bs-admin::button>
                    </div>
                </section>
            </div>

            <div id="pb-code-p2" role="tabpanel" aria-labelledby="pb-code-t2" x-show="tab === 'data' && data !== null" style="display: none">
                <textarea class="pb-code__ta pb-code__ta--data" readonly rows="16" spellcheck="false" aria-label="{{ __('entries.code.data_label') }}" x-bind:value="data ?? ''"></textarea>
                <p class="pb-code__hint m-0 mt-2">{{ __('entries.code.data_note') }}</p>
            </div>
        </div>
    </div>
</div>
