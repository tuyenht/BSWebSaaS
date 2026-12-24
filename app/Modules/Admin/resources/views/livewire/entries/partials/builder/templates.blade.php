{{-- «Mẫu trang dựng sẵn» of «Trình dựng» (board 27), opened by the card at the head of «Thêm Khối»
     (bs-tpl-pick): every template of the platform's library (PageTemplateLibrary), by group, two to a
     row, each with its glyph, name and what it holds, «· ⚠ có lưu ý trước khi đăng» after it when it carries
     a note to read before publishing. The search ignores Vietnamese marks and ranks the templates as the library's own search
     does — the whole search in the name, then every word starting a word of the name, then each word in
     the name — the groups by their best template (CSS order, bound as an object so Alpine merges it with x-show's
     display: a string would replace the whole style and keep hidden cards shown; every card is drawn once, here). Alpine part bsTplPick
     (admin-builder.js, loaded lazily). A card applies its template (AppliesPageTemplates::applyPageTemplate):
     on an empty page at once, the dialog closes and the builder redraws; on a page that has blocks the
     editor answers with the question, which takes the dialog's place (board 27, the shared
     confirm-dialog): «Huỷ» (focused first; Escape too) changes nothing and the focus goes back to the
     button that opened the dialog, «Thêm vào cuối trang» adds the template's blocks after the page's,
     «Thay toàn bộ N khối» puts them in place of the page's, and no block is chosen after either; each answer names the layout's version it
     was asked on, and a page changed since is asked again with its blocks counted anew. While an answer
     is on its way the three buttons are aria-busy and aria-disabled and «Đang chèn mẫu…» shows. When
     nothing was applied the dialog stays open and says why in plain words. Under the cards, «Áp nhầm? …»
     says how to take a template back (board 27). Drawn while the builder is open; takes $builder (its block count) and the
     editor's $locale / $localeLabel. --}}
@php
    $tplGroups = [];
    $tplRows = [];
    foreach (app(\App\Modules\Admin\Support\Builder\PageTemplateLibrary::class)->templates() as $tplItem) {
        $tplGroup = array_search($tplItem['group'], array_column($tplGroups, 'label'), true);
        if ($tplGroup === false) {
            $tplGroup = count($tplGroups);
            $tplGroups[] = ['label' => $tplItem['group'], 'items' => []];
        }
        $tplGroups[$tplGroup]['items'][] = $tplItem;
        $tplRows[$tplItem['key']] = [
            \App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($tplItem['label']),
            \App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($tplItem['label'].' '.$tplItem['desc'].' '.$tplItem['group']),
            $tplGroup,
        ];
    }
    $tplSub = trim(($locale !== \App\Modules\Admin\Support\Builder\PageTemplateLibrary::LOCALE ? __('entries.tpl.sub_lang', ['lang' => $localeLabel]).' ' : '')
        .__($builder['count'] > 0 ? 'entries.tpl.sub_append' : 'entries.tpl.sub_empty'));
@endphp
@php
    $tplCfg = ['rows' => $tplRows, 'say' => ['none' => __('entries.tpl.none'), 'hits' => __('entries.tpl.hits'), 'going' => __('entries.tpl.going'),
        // a call that did not come back, in the builder's own words (lostKey)
        'call_lost' => __('entries.pb.call_lost'), 'call_error' => __('entries.pb.call_error'), 'err_419' => __('entries.pb.err_419'),
        'err_403' => __('entries.pb.err_403', ['unit' => mb_strtolower($unit)]), 'err_404' => __('entries.pb.err_404', ['unit' => mb_strtolower($unit)]),
        'ask_title' => __('entries.tpl.ask_title'), 'ask_text' => __('entries.tpl.ask_text'), 'ask_text_some' => __('entries.tpl.ask_text_some'),
        'ask_replace' => __('entries.tpl.ask_replace'), 'ask_stale' => __('entries.tpl.ask_stale'),
        'ask_text_big' => __('entries.tpl.ask_text_big'), 'ask_text_big_some' => __('entries.tpl.ask_text_big_some')]];
@endphp
<div x-ignore wire:ignore.self data-bs-lazy="bsTplPick" x-data="bsTplPick(@js($tplCfg))" x-on:bs-tpl-pick.window="open()" data-tpl-picker>
    <x-bs-admin::modal state="tp" close="tp = false" size="wider" :title="__('entries.tpl.title')" :subtitle="$tplSub" :close-label="__('entries.tpl.close')">
        <div class="sticky -top-4 z-1 -mt-4 bg-surface pt-4 pb-1">
            <x-bs-admin::search id="tpl-pick-q" :label="__('entries.tpl.search_label')" :placeholder="__('entries.tpl.search_ph')" x-model="q" autofocus />
        </div>
        <x-bs-admin::sr-live x-text="tp ? live() : ''" />
        <template x-if="error !== ''">
            <x-bs-admin::alert color="danger" role="none" icon="ri-error-warning" data-tpl-error>
                <b class="block">{{ __('entries.tpl.err_title') }}</b>
                <span class="block text-small" x-text="error"></span>
            </x-bs-admin::alert>
        </template>
        <p class="m-0 text-small text-text-muted" x-show="v.n === 0" style="display: none" x-text="none()" data-tpl-none></p>
        <div class="flex flex-col gap-2" x-bind:aria-busy="busy !== null ? 'true' : 'false'">
            @foreach ($tplGroups as $gi => $tplGroup)
                <section class="flex flex-col gap-2" x-show="{{ $gi }} in v.gorder" x-bind:style="{ order: v.gorder[{{ $gi }}] }" aria-labelledby="tpl-g-{{ $gi }}">
                    <h3 class="tpl-pick__gh" id="tpl-g-{{ $gi }}">{{ $tplGroup['label'] }}</h3>
                    <div class="tpl-pick__grid">
                        @foreach ($tplGroup['items'] as $tplItem)
                            <button type="button" class="tpl-pick__card" x-show="shown(@js($tplItem['key']))" x-bind:style="{ order: v.order[@js($tplItem['key'])] }"
                                    x-on:click="apply(@js($tplItem['key']))" x-bind:aria-busy="busy === @js($tplItem['key']) ? 'true' : 'false'"
                                    x-bind:class="busy !== null && busy !== @js($tplItem['key']) ? 'opacity-60' : ''" data-tpl="{{ $tplItem['key'] }}">
                                <span class="tpl-pick__ic" aria-hidden="true"><x-bs-admin::icon :name="\Illuminate\Support\Str::beforeLast($tplItem['icon'], '-line')" class="size-[calc(1.25rem+var(--user-text-boost)*0.5)]" /></span>
                                <span class="tpl-pick__tx">
                                    <span class="tpl-pick__n">{{ $tplItem['label'] }}</span>
                                    <span class="tpl-pick__d">{{ $tplItem['desc'] }}@if ($tplItem['note'] !== null) · ⚠ {{ __('entries.tpl.note_badge') }}@endif</span>
                                    <span class="tpl-pick__go" x-show="busy === @js($tplItem['key'])" style="display: none">{{ __('entries.tpl.going') }}</span>
                                </span>
                            </button>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
        <p class="m-0 flex items-start gap-1.5 border-t border-border pt-3 text-small text-text-muted" data-tpl-undo-hint>
            <x-bs-admin::icon name="ri-information" class="mt-0.5 size-ic shrink-0" />
            <span>{{ __('entries.tpl.undo_hint') }}</span>
        </p>
        <x-slot:footer>
            <x-bs-admin::button variant="outline" color="secondary" x-on:click="tp = false">{{ __('admin.cancel') }}</x-bs-admin::button>
        </x-slot:footer>
    </x-bs-admin::modal>
    <div data-tpl-ask>
        <x-bs-admin::confirm-dialog state="ask" cancel="cancelAsk()" confirm="choose('replace')" busy="busy !== null" off="!! ask && !! ask.why" off-why="tpl-ask-why" icon="ri-layout-grid" wide>
            <p class="m-0 [overflow-wrap:anywhere]" x-text="ask ? ask.text : ''"></p>
            {{-- a page «Hoàn tác» could not bring back is not replaced: said here, «Thay toàn bộ» off (and
                 «Thêm vào cuối trang» when the page cannot hold the template either) --}}
            <template x-if="ask && ask.why">
                <x-bs-admin::alert color="danger" icon="ri-error-warning" id="tpl-ask-why" data-tpl-ask-why>
                    <span class="block text-small [overflow-wrap:anywhere]" x-text="ask ? ask.why : ''"></span>
                </x-bs-admin::alert>
            </template>
            <template x-if="ask && error !== ''">
                <x-bs-admin::alert color="danger" icon="ri-error-warning" data-tpl-ask-error>
                    {{-- the page changed since the question: the board says only that --}}
                    <b class="block" x-show="ask && error !== ask.stale">{{ __('entries.tpl.err_title') }}</b>
                    <span class="block text-small" x-text="error"></span>
                </x-bs-admin::alert>
            </template>
            <p class="m-0 inline-flex items-center gap-2 text-small text-text-muted" x-show="busy !== null" style="display: none" aria-hidden="true" data-tpl-going><x-bs-admin::icon name="ri-loader-4" class="size-4 shrink-0 animate-spin motion-reduce:animate-none" />{{ __('entries.tpl.going') }}</p>
            <x-bs-admin::sr-live x-text="busy !== null ? {{ \Illuminate\Support\Js::from(__('entries.tpl.going')) }} : ''" />
            <x-slot:alt>
                <x-bs-admin::button variant="outline" color="secondary" x-on:click="choose('append')" x-bind:aria-busy="busy !== null ? 'true' : 'false'" x-bind:aria-disabled="busy !== null || (ask && ask.both) ? 'true' : 'false'" x-bind:aria-describedby="ask && ask.both ? 'tpl-ask-why' : null" data-tpl-append>
                    <x-bs-admin::icon name="ri-add" class="size-ic" />
                    <span>{{ __('entries.tpl.ask_append') }}</span>
                </x-bs-admin::button>
            </x-slot:alt>
        </x-bs-admin::confirm-dialog>
    </div>
</div>
