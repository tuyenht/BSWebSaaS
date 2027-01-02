{{--
    "Khi bấm nút" (the page builder design): what one block button does. $button = one view of
    ButtonActions::views(). Until it is being set ($b['editing']) it takes one line: where it leads, with «Đổi» and
    «Gỡ liên kết», or that it leads nowhere yet, with «Gắn liên kết». Being set, the kind sits in one button that opens the list of kinds; under it the
    value of that kind. Every call names the button by its path; each typed field is saved and
    checked when it is left (wire:blur), and its problem is read with the field (aria-describedby).
    A value in a call or an expression is written with Js::from, never between quotes of its own.
    The list is drawn by the server when opened (toggleButtonKinds). Closing it happens in the browser at
    once: `buttonOpen` is set back without a request of its own (the server reads it with the next one),
    the list hides and the value shows again; the value part is therefore drawn while the list is open too.
--}}
@php
    $b = $button;
    $id = ($idp ?? '').$b['id'];
    $p = $b['path'];
    $v = $b['value'];
    $err = $b['error'];
    $errId = $id.'-e';
    $hintId = $id.'-h';
    $desc = $hintId.($err !== null ? ' '.$errId : '');
    $kindLabel = __('entries.btn_kind_'.$b['kind']);
    $title = ($btnTitle ?? null) ?: match (true) {
        $b['alone'] => $b['label'] !== '' ? __('entries.btn_when_item_named', ['label' => $b['label']]) : __('entries.btn_when_item'),
        default => $b['label'] !== '' ? __('entries.btn_when_named', ['label' => $b['label']]) : __('entries.btn_when'),
    };
    $group = $b['label'] !== '' ? __('entries.btn_group_named', ['label' => $b['label']]) : __('entries.btn_group');
    $fieldEdge = $err !== null ? ' border-danger-text btn-act__in--bad' : ' border-border-input';
    // an older address says so only when it could not be matched to a page or to a kind that works, and
    // when the button has no message of its own already (a page that is gone: that message names the address)
    $unmatched = $b['auto'] && $err === null && ! match ($b['kind']) {
        'page' => ($b['page'] ?? null) !== null,
        'url' => \App\Modules\Theme\Components\ButtonLink::external((string) ($v['url'] ?? '')) !== null,
        'anchor' => \App\Modules\Theme\Components\ButtonLink::anchor((string) ($v['anchor'] ?? '')) !== null,
        'tel' => \App\Modules\Theme\Components\ButtonLink::tel((string) ($v['phone'] ?? '')) !== null,
        'zalo' => \App\Modules\Theme\Components\ButtonLink::zalo((string) ($v['phone'] ?? '')) !== null,
        'mail' => \App\Modules\Theme\Components\ButtonLink::mail((string) ($v['email'] ?? ''), null) !== null,
        default => false,
    };
@endphp
<div class="btn-act" id="{{ $id }}" data-pb-btn="{{ $p }}" wire:key="btn-act-{{ $b['fid'] }}" role="group" aria-labelledby="{{ $id }}-t"
     x-data="{ get open() { return this.$wire.buttonOpen === {{ \Illuminate\Support\Js::from($p) }}; } }">
    <span class="btn-act__title" id="{{ $id }}-t">{{ $title }}</span>
  @if (! $b['editing'])
    @if ($b['shown'] !== null)
        <div class="btn-act__card" id="{{ $id }}-pg" tabindex="-1">
            <span class="btn-act__ic"><x-bs-admin::icon :name="$b['shown']['icon']" class="btn-act__ic-glyph" /></span>
            <span class="btn-act__kt"><span class="btn-act__name">{{ $b['shown']['name'] }}</span><span class="btn-act__meta">{{ $b['shown']['meta'] }}</span></span>
        </div>
        @if ($err !== null)
            <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
        @endif
        @if ($unmatched)
            <p class="btn-act__hint btn-act__mig"><x-bs-admin::icon name="ri-information" class="btn-act__mig-ic" /><span>{{ __('entries.btn_migrated', ['raw' => $b['raw'], 'kind' => $kindLabel]) }}</span></p>
        @endif
        @if ($b['pageClosed'] ?? false)
            <p class="btn-act__hint btn-act__mig"><x-bs-admin::icon name="ri-information" class="btn-act__mig-ic" /><span>{{ __('entries.btn_page_closed') }}</span></p>
        @endif

        <div class="btn-act__row">
            <x-bs-admin::button size="sm" variant="outline" color="secondary" class="btn-act__go" id="{{ $id }}-go" wire:click="editButton({{ \Illuminate\Support\Js::from($p) }})" :aria-describedby="$id.'-t'"><x-bs-admin::icon name="ri-pencil" class="btn-act__btn-ic" />{{ __('entries.btn_change') }}</x-bs-admin::button>
            <x-bs-admin::button size="sm" variant="ghost" color="secondary" wire:click="unlinkButton({{ \Illuminate\Support\Js::from($p) }})" :aria-describedby="$id.'-t'"><x-bs-admin::icon name="ri-link-unlink-m" class="btn-act__btn-ic" />{{ __('entries.btn_unlink') }}</x-bs-admin::button>
        </div>
    @else
        <div class="btn-act__none">
            <span class="btn-act__none-t"><x-bs-admin::icon name="ri-link-unlink-m" class="btn-act__btn-ic" />{{ __('entries.btn_none') }}</span>
            <x-bs-admin::button size="sm" variant="outline" color="primary" class="btn-act__go" id="{{ $id }}-go" data-pb-unset wire:click="editButton({{ \Illuminate\Support\Js::from($p) }})" :aria-describedby="$id.'-t '.$hintId"><x-bs-admin::icon name="ri-links" class="btn-act__btn-ic" />{{ __('entries.btn_link') }}</x-bs-admin::button>
        </div>
        <p class="btn-act__hint" id="{{ $hintId }}">{{ $b['alone'] ? __('entries.btn_none_item') : __('entries.btn_none_button') }}</p>
    @endif
  @elseif (! $b['chosen'])
    <div class="btn-act__list" id="{{ $id }}-kinds" tabindex="-1" role="group" aria-label="{{ $group }}">
        @foreach (\App\Modules\Theme\Components\ButtonLink::KINDS as $kind)
            <button type="button" class="btn-act__mi" wire:click="setButtonKind({{ \Illuminate\Support\Js::from($p) }}, {{ \Illuminate\Support\Js::from($kind) }})">
                <x-bs-admin::icon :name="\App\Modules\Admin\Support\ButtonActions::ICONS[$kind]" class="btn-act__glyph" />
                <span class="btn-act__kt"><span>{{ __('entries.btn_kind_'.$kind) }}</span><span class="btn-act__meta">{{ __('entries.btn_kind_'.$kind.'_hint') }}</span></span>
            </button>
        @endforeach
    </div>
    <div class="btn-act__row">
        <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="closeButton({{ \Illuminate\Support\Js::from($p) }})">{{ __('admin.cancel') }}</x-bs-admin::button>
    </div>
  @else
    <button type="button" class="btn-act__cur" id="{{ $id }}-cur" x-on:click="open ? $wire.$set('buttonOpen', null, false) : $wire.toggleButtonKinds({{ \Illuminate\Support\Js::from($p) }})"
            aria-expanded="{{ $b['open'] ? 'true' : 'false' }}" x-bind:aria-expanded="open ? 'true' : 'false'">
        <x-bs-admin::icon :name="$b['icon']" class="btn-act__glyph" />
        <span class="btn-act__ct"><span class="sr-only">{{ __('entries.btn_doing') }} </span>{{ $kindLabel }}</span>
        @if ($b['open'])
            {{-- only an open list can be closed in the browser, so only it carries the closed look too --}}
            <span class="btn-act__chg"><span x-text="open ? {{ \Illuminate\Support\Js::from(__('entries.btn_close')) }} : {{ \Illuminate\Support\Js::from(__('entries.btn_change')) }}">{{ __('entries.btn_close') }}</span><x-bs-admin::icon name="ri-arrow-up-s" class="btn-act__chg-ic" x-show="open" /><x-bs-admin::icon name="ri-arrow-down-s" class="btn-act__chg-ic" x-show="! open" style="display: none" /></span>
        @else
            <span class="btn-act__chg">{{ __('entries.btn_change') }}<x-bs-admin::icon name="ri-arrow-down-s" class="btn-act__chg-ic" /></span>
        @endif
    </button>

    @if ($b['open'])
        <div class="btn-act__list" role="radiogroup" aria-label="{{ $group }}" x-show="open">
            @foreach (\App\Modules\Theme\Components\ButtonLink::KINDS as $kind)
                <button type="button" class="btn-act__mi" role="radio" aria-checked="{{ $kind === $b['kind'] ? 'true' : 'false' }}" wire:click="setButtonKind({{ \Illuminate\Support\Js::from($p) }}, {{ \Illuminate\Support\Js::from($kind) }})">
                    <x-bs-admin::icon :name="\App\Modules\Admin\Support\ButtonActions::ICONS[$kind]" class="btn-act__glyph" />
                    <span class="btn-act__kt"><span>{{ __('entries.btn_kind_'.$kind) }}</span><span class="btn-act__meta">{{ __('entries.btn_kind_'.$kind.'_hint') }}</span></span>
                    @if ($kind === $b['kind'])
                        <x-bs-admin::icon name="ri-check" class="btn-act__ck" />
                    @endif
                </button>
            @endforeach
        </div>
    @endif
    <div class="contents" x-show="! open" @if ($b['open']) style="display: none" @endif>
        @if ($unmatched)
            <p class="btn-act__hint btn-act__mig"><x-bs-admin::icon name="ri-information" class="btn-act__mig-ic" /><span>{{ __('entries.btn_migrated', ['raw' => $b['raw'], 'kind' => $kindLabel]) }}</span></p>
        @endif

        @switch($b['kind'])
            @case('page')
                @if (! $b['searching'])
                    <div class="btn-act__card" id="{{ $id }}-pg" tabindex="-1">
                        <span class="btn-act__ic"><x-bs-admin::icon :name="$b['page']['icon'] ?? 'ri-file-text'" class="btn-act__ic-glyph" /></span>
                        <span class="btn-act__kt"><span class="btn-act__name">{{ $b['page']['title'] ?? __('entries.btn_page_gone_name') }}</span><span class="btn-act__meta">{{ $b['page']['meta'] ?? $b['pageShown'] }}</span></span>
                    </div>
                    @if ($err !== null)
                        <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
                    @endif
                    @if ($b['pageClosed'] ?? false)
                        <p class="btn-act__hint btn-act__mig"><x-bs-admin::icon name="ri-information" class="btn-act__mig-ic" /><span>{{ __('entries.btn_page_closed') }}</span></p>
                    @endif
                    <div class="btn-act__row">
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="searchButtonPage({{ \Illuminate\Support\Js::from($p) }})"><x-bs-admin::icon name="ri-search" class="btn-act__btn-ic" />{{ __('entries.btn_page_other') }}</x-bs-admin::button>
                    </div>
                @else
                    <label class="btn-act__lbl" for="{{ $id }}-q">{{ __('entries.btn_page_search') }}</label>
                    <input id="{{ $id }}-q" type="search" class="field block w-full rounded border bg-surface px-3 text-text placeholder:text-placeholder{{ $fieldEdge }}" wire:model.live.debounce.300ms="buttonQueries.{{ $b['fid'] }}" wire:blur="touchButton({{ \Illuminate\Support\Js::from($p) }})"
                           placeholder="{{ __('entries.btn_page_search_ph') }}" autocomplete="off" aria-describedby="{{ $desc }}" aria-invalid="{{ $err !== null ? 'true' : 'false' }}">
                    @if ($err !== null)
                        <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
                    @endif
                    @if ($b['results'] !== [])
                        <div class="btn-act__list" role="radiogroup" aria-label="{{ __('entries.btn_page_results') }}">
                            @foreach ($b['results'] as $result)
                                <button type="button" class="btn-act__mi" role="radio" aria-checked="{{ ($v['page'] ?? null) === $result['ulid'] ? 'true' : 'false' }}" wire:click="pickButtonPage({{ \Illuminate\Support\Js::from($p) }}, {{ \Illuminate\Support\Js::from($result['ulid']) }})" wire:key="btn-act-{{ $b['fid'] }}-r-{{ $result['ulid'] }}">
                                    <x-bs-admin::icon :name="$result['icon']" class="btn-act__glyph" />
                                    <span class="btn-act__kt"><span>{{ $result['title'] }}</span><span class="btn-act__meta">{{ $result['meta'] }}</span></span>
                                    @if (($v['page'] ?? null) === $result['ulid'])
                                        <x-bs-admin::icon name="ri-check" class="btn-act__ck" />
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    @else
                        <div class="btn-act__empty"><x-bs-admin::icon name="ri-search" class="btn-act__empty-ic" /><span>{{ $b['query'] !== '' ? __('entries.btn_page_none_found', ['q' => $b['query']]) : __('entries.btn_page_none_yet') }}</span></div>
                    @endif
                    @if (($v['page'] ?? '') !== '' || isset($v['path']))
                        <div class="btn-act__row">
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="keepButtonPage({{ \Illuminate\Support\Js::from($p) }})"><x-bs-admin::icon name="ri-arrow-go-back" class="btn-act__btn-ic" />{{ __('entries.btn_page_keep') }}</x-bs-admin::button>
                        </div>
                    @endif
                    <p class="btn-act__hint" id="{{ $hintId }}">{{ __('entries.btn_page_hint') }}</p>
                @endif
                @break

            @case('url')
                <label class="btn-act__lbl" for="{{ $id }}-in">{{ __('entries.btn_url_label') }}</label>
                <input id="{{ $id }}-in" type="url" inputmode="url" autocomplete="url" class="field block w-full rounded border bg-surface px-3 text-text placeholder:text-placeholder{{ $fieldEdge }}" value="{{ $v['url'] ?? '' }}"
                       wire:blur="setButtonField({{ \Illuminate\Support\Js::from($p) }}, 'url', $event.target.value)" placeholder="https://" aria-invalid="{{ $err !== null ? 'true' : 'false' }}" aria-describedby="{{ $desc }}">
                @if ($err !== null)
                    <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
                @endif
                <div class="btn-act__tgt"><x-bs-admin::switch row :checked="($v['blank'] ?? true) !== false" wire:click="toggleButtonBlank({{ \Illuminate\Support\Js::from($p) }})">{{ __('entries.btn_url_new_tab') }}</x-bs-admin::switch></div>
                <p class="btn-act__hint" id="{{ $hintId }}">{{ __('entries.btn_url_hint') }}</p>
                @break

            @case('anchor')
                @if ($b['anchors'] !== [])
                    <div class="btn-act__list" role="radiogroup" aria-label="{{ __('entries.btn_anchor_group') }}">
                        @foreach ($b['anchors'] as $anchor)
                            <button type="button" class="btn-act__mi" role="radio" aria-checked="{{ ($v['anchor'] ?? null) === $anchor['id'] ? 'true' : 'false' }}" wire:click="pickButtonAnchor({{ \Illuminate\Support\Js::from($p) }}, {{ \Illuminate\Support\Js::from($anchor['id']) }})" wire:key="btn-act-{{ $b['fid'] }}-a-{{ $anchor['id'] }}">
                                <x-bs-admin::icon :name="$anchor['icon']" class="btn-act__glyph" />
                                <span class="btn-act__kt"><span>{{ $anchor['label'] }}</span><span class="btn-act__meta">{{ $anchor['meta'] }}</span></span>
                                @if (($v['anchor'] ?? null) === $anchor['id'])
                                    <x-bs-admin::icon name="ri-check" class="btn-act__ck" />
                                @endif
                            </button>
                        @endforeach
                    </div>
                    @if ($err !== null)
                        <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
                    @endif
                    <p class="btn-act__hint" id="{{ $hintId }}">{{ __('entries.btn_anchor_hint') }}</p>
                @else
                    <div class="btn-act__empty" id="{{ $hintId }}"><x-bs-admin::icon name="ri-hashtag" class="btn-act__empty-ic" /><span><b>{{ __('entries.btn_anchor_none_title') }}</b> {{ __('entries.btn_anchor_none_how') }}</span></div>
                    @if ($err !== null)
                        <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
                    @endif
                @endif
                @break

            @case('tel')
            @case('zalo')
                @php $zalo = $b['kind'] === 'zalo'; @endphp
                <label class="btn-act__lbl" for="{{ $id }}-in">{{ $zalo ? __('entries.btn_zalo_label') : __('entries.btn_tel_label') }}</label>
                <input id="{{ $id }}-in" type="{{ $zalo ? 'text' : 'tel' }}" inputmode="{{ $zalo ? 'text' : 'tel' }}" autocomplete="tel" class="field block w-full rounded border bg-surface px-3 text-text placeholder:text-placeholder{{ $fieldEdge }}" value="{{ $v['phone'] ?? '' }}"
                       wire:blur="setButtonField({{ \Illuminate\Support\Js::from($p) }}, 'phone', $event.target.value)" placeholder="{{ __('entries.btn_phone_ph') }}" aria-invalid="{{ $err !== null ? 'true' : 'false' }}" aria-describedby="{{ $desc }}">
                @if ($err !== null)
                    <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
                @endif
                @if ($b['sitePhone'] !== '' && ! $b['siteSame'])
                    <div class="btn-act__row">
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="useSitePhone({{ \Illuminate\Support\Js::from($p) }})"><x-bs-admin::icon name="ri-building" class="btn-act__btn-ic" />{{ __('entries.btn_site_phone', ['phone' => $b['sitePhone']]) }}</x-bs-admin::button>
                    </div>
                @elseif ($b['siteSame'])
                    <p class="btn-act__hint btn-act__mig"><x-bs-admin::icon name="ri-check" class="btn-act__mig-ic" /><span>{{ __('entries.btn_site_phone_same') }}</span></p>
                @endif
                <p class="btn-act__hint" id="{{ $hintId }}">{{ $zalo ? __('entries.btn_zalo_hint') : __('entries.btn_tel_hint') }}</p>
                @break

            @case('mail')
                <label class="btn-act__lbl" for="{{ $id }}-in">{{ __('entries.btn_mail_label') }}</label>
                <input id="{{ $id }}-in" type="email" inputmode="email" autocomplete="email" class="field block w-full rounded border bg-surface px-3 text-text placeholder:text-placeholder{{ $fieldEdge }}" value="{{ $v['email'] ?? '' }}"
                       wire:blur="setButtonField({{ \Illuminate\Support\Js::from($p) }}, 'email', $event.target.value)" placeholder="{{ __('entries.btn_mail_ph') }}" aria-invalid="{{ $err !== null ? 'true' : 'false' }}" aria-describedby="{{ $desc }}">
                @if ($err !== null)
                    <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
                @endif
                <label class="btn-act__lbl" for="{{ $id }}-sub">{{ __('entries.btn_mail_subject') }}</label>
                <input id="{{ $id }}-sub" type="text" class="field block w-full rounded border bg-surface px-3 text-text placeholder:text-placeholder border-border-input" value="{{ $v['subject'] ?? '' }}" maxlength="{{ \App\Modules\Theme\Components\ButtonLink::SUBJECT_MAX }}"
                       wire:blur="setButtonField({{ \Illuminate\Support\Js::from($p) }}, 'subject', $event.target.value)" placeholder="{{ __('entries.btn_mail_subject_ph') }}">
                <p class="btn-act__hint" id="{{ $hintId }}">{{ __('entries.btn_mail_hint') }}</p>
                @break

            @case('file')
                @if (($v['media'] ?? '') !== '' || ($v['file'] ?? '') !== '')
                    <div class="btn-act__card" id="{{ $id }}-pg" tabindex="-1">
                        <span class="btn-act__ic"><x-bs-admin::icon :name="$b['file']['icon'] ?? 'ri-file'" class="btn-act__ic-glyph" /></span>
                        <span class="btn-act__kt"><span class="btn-act__name">{{ $b['file']['name'] ?? __('entries.btn_file_gone_name') }}</span>@if ($b['file'] !== null)<span class="btn-act__meta">{{ $b['file']['meta'] }}</span>@endif</span>
                    </div>
                    @if ($err !== null)
                        <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
                    @endif
                    @can('media.view')
                        <div class="btn-act__row">
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" id="{{ $id }}-file" wire:click="openButtonFilePicker({{ \Illuminate\Support\Js::from($p) }})"><x-bs-admin::icon name="ri-folder-open" class="btn-act__btn-ic" />{{ __('entries.btn_file_change') }}</x-bs-admin::button>
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" icon :aria-label="__('entries.btn_file_clear')" :title="__('entries.btn_file_clear')" wire:click="clearButtonFile({{ \Illuminate\Support\Js::from($p) }})"><x-bs-admin::icon name="ri-delete-bin" class="btn-act__btn-ic" /></x-bs-admin::button>
                        </div>
                    @endcan
                @else
                    <div class="btn-act__empty"><x-bs-admin::icon name="ri-file" class="btn-act__empty-ic" /><span>{{ __('entries.btn_file_none') }}</span></div>
                    @if ($err !== null)
                        <p class="btn-act__err" id="{{ $errId }}" role="alert"><x-bs-admin::icon name="ri-error-warning" class="btn-act__err-ic" /><span>{{ $err }}</span></p>
                    @endif
                    @can('media.view')
                        <div class="btn-act__row">
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" id="{{ $id }}-file" wire:click="openButtonFilePicker({{ \Illuminate\Support\Js::from($p) }})"><x-bs-admin::icon name="ri-folder-open" class="btn-act__btn-ic" />{{ __('entries.btn_file_pick') }}</x-bs-admin::button>
                        </div>
                    @endcan
                @endif
                @break
        @endswitch
    </div>
    <div class="btn-act__row" x-show="! open" @if ($b['open']) style="display: none" @endif>
        <x-bs-admin::button size="sm" variant="outline" color="primary" wire:click="closeButton({{ \Illuminate\Support\Js::from($p) }})"><x-bs-admin::icon name="ri-check" class="btn-act__btn-ic" />{{ __('entries.filter_done') }}</x-bs-admin::button>
    </div>
  @endif
</div>
