{{-- «Mẫu trang dựng sẵn» of «Trình dựng» (board 27), opened by the card at the head of «Thêm Khối»
     (bs-tpl-pick): every template of the platform's library (PageTemplateLibrary), four to a row on a
     wide screen, each with its small picture (drawn in the browser from the kinds of its blocks when the
     dialog opens), name and what it holds, «· ⚠ có lưu ý trước khi đăng» after it when it carries a note to
     read before publishing, and «Khung: …» when it brings a page frame of its own. The chips pick what is
     listed: «Hay dùng» (first) the most picked in their places, a group, or «Tất cả». The search ignores Vietnamese marks and ranks the templates as the library's own search
     does — the whole search in the name, then every word starting a word of the name, then each word in
     the name — the groups by their best template. Every card is drawn once, here, and moved into the order
     shown (the keyboard goes as the eye does), so Livewire leaves the list alone (wire:ignore). Alpine part bsTplPick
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
    $tplCards = [];
    $tplRows = [];
    $tplThumbs = [];
    $tplLibrary = app(\App\Modules\Admin\Support\Builder\PageTemplateLibrary::class);
    foreach ($tplLibrary->templates() as $tplItem) {
        $tplGroup = array_search($tplItem['group'], $tplGroups, true);
        if ($tplGroup === false) {
            $tplGroup = count($tplGroups);
            $tplGroups[] = $tplItem['group'];
        }
        $tplCards[] = $tplItem;
        $tplRows[$tplItem['key']] = [
            \App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($tplItem['label']),
            \App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($tplItem['label'].' '.$tplItem['desc'].' '.$tplItem['group']),
            $tplGroup,
            $tplItem['hot'] ?? 0,
        ];
        $tplThumbs[$tplItem['key']] = \App\Modules\Admin\Support\Builder\PageThumbnails::outline($tplLibrary->template($tplItem['key'])['blocks'] ?? []);
    }
    $tplNames = array_map(\App\Modules\Admin\Support\Builder\PageTemplateLibrary::shortGroup(...), $tplGroups);
    $tplChips = ['hot' => __('entries.tpl.chip_hot')] + $tplNames + ['all' => __('entries.tpl.chip_all')];
    $tplSub = trim(($locale !== \App\Modules\Admin\Support\Builder\PageTemplateLibrary::LOCALE ? __('entries.tpl.sub_lang', ['lang' => $localeLabel]).' ' : '')
        .__($builder['count'] > 0 ? 'entries.tpl.sub_append' : 'entries.tpl.sub_empty'));
@endphp
@php
    $tplCfg = ['rows' => $tplRows, 'thumbs' => $tplThumbs, 'colours' => app(\App\Modules\Admin\Support\Builder\PageThumbnails::class)->colours(), 'say' => ['none' => __('entries.tpl.none'), 'hits' => __('entries.tpl.hits'), 'going' => __('entries.tpl.going'),
        // a call that did not come back, in the builder's own words (lostKey)
        'call_lost' => __('entries.pb.call_lost'), 'call_error' => __('entries.pb.call_error'), 'err_419' => __('entries.pb.err_419'),
        'err_403' => __('entries.pb.err_403', ['unit' => mb_strtolower($unit)]), 'err_404' => __('entries.pb.err_404', ['unit' => mb_strtolower($unit)]),
        'ask_title' => __('entries.tpl.ask_title'), 'ask_text' => __('entries.tpl.ask_text'), 'ask_text_some' => __('entries.tpl.ask_text_some'),
        'ask_replace' => __('entries.tpl.ask_replace'), 'ask_stale' => __('entries.tpl.ask_stale'),
        'ask_text_big' => __('entries.tpl.ask_text_big'), 'ask_text_big_some' => __('entries.tpl.ask_text_big_some')]];
@endphp
<div x-ignore wire:ignore.self data-bs-lazy="bsTplPick" x-data="bsTplPick(@js($tplCfg))" x-on:bs-tpl-pick.window="open()" data-tpl-picker>
    <x-bs-admin::modal state="tp" close="tp = false" size="xwide" :title="__('entries.tpl.title')" :subtitle="$tplSub" :close-label="__('entries.tpl.close')">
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
        <div class="pick-chips" role="group" aria-label="{{ __('entries.tpl.chips_label') }}">
            @foreach ($tplChips as $tplChip => $tplChipName)
                <button type="button" class="pick-chip" x-on:click="q = ''; chip = @js((string) $tplChip)" x-bind:aria-pressed="chip === @js((string) $tplChip) ? 'true' : 'false'" data-tpl-chip="{{ $tplChip }}">{{ $tplChipName }}</button>
            @endforeach
        </div>
        <p class="m-0 text-small text-text-muted" x-show="v.n === 0" style="display: none" x-text="none()" data-tpl-none></p>
        <div class="pick-grid pick-grid--four" wire:ignore x-effect="place($el, v.sections)" x-bind:aria-busy="busy !== null ? 'true' : 'false'">
            <h3 class="pick-grid__h" data-head="hot">{{ __('entries.tpl.quick') }}</h3>
            @foreach ($tplNames as $tplGroup => $tplName)
                <h3 class="pick-grid__h" data-head="{{ $tplGroup }}">{{ $tplName }}</h3>
            @endforeach
            @foreach ($tplCards as $tplItem)
                <button type="button" class="pick-card" x-on:click="apply(@js($tplItem['key']))" x-bind:aria-busy="busy === @js($tplItem['key']) ? 'true' : 'false'"
                        x-bind:class="busy !== null && busy !== @js($tplItem['key']) ? 'opacity-60' : ''" data-key="{{ $tplItem['key'] }}" data-tpl="{{ $tplItem['key'] }}">
                    <span class="pick-card__th pick-card__th--page" x-bind:style="pic(@js($tplItem['key']))" aria-hidden="true"></span>
                    <span class="pick-card__tx">
                        <span class="pick-card__n">{{ $tplItem['label'] }}</span>
                        <span>{{ $tplItem['desc'] }}@if ($tplItem['note'] !== null) · ⚠ {{ __('entries.tpl.note_badge') }}@endif</span>
                        @if ($tplItem['frame'] !== null)
                            <span class="pick-card__fr">{{ __('entries.tpl.frame_badge', ['name' => \App\Modules\Admin\Support\Entries\PageFrameNames::summary($tplItem['frame'])]) }}</span>
                        @endif
                        <span class="pick-card__go" x-show="busy === @js($tplItem['key'])" style="display: none">{{ __('entries.tpl.going') }}</span>
                    </span>
                </button>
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
            <template x-if="ask && ask.frame">
                <p class="m-0 mt-2 flex items-start gap-1.5 [overflow-wrap:anywhere]" data-tpl-ask-frame>
                    <x-bs-admin::icon name="ri-layout-masonry" class="mt-0.5 size-ic shrink-0" />
                    <span x-text="ask ? ask.frame : ''"></span>
                </p>
            </template>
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
