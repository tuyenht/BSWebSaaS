@php
    use Illuminate\Support\Js;

    $in = 'block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text';
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $head = 'flex flex-wrap items-center gap-2 border-b border-border px-4 py-3';
    $h2 = 'm-0 min-w-0 flex-auto text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong';
    $lab = 'mb-1.5 flex flex-wrap items-center gap-1.5 text-small font-semibold text-text-strong';
    $hint = 'm-0 mt-1.5 text-small text-text-muted [overflow-wrap:anywhere]';
    $err = fn (string $key): ?string => $shown[$key]['msg'] ?? null;
    $last = count($fields) - 1;
    // Another language than the main one: its texts only; what every language shares is locked («Chung»),
    // an empty text shows the main language's words as its example and in the preview.
    $src = $sourceTexts;
    $or = fn (string $text, string $fallback): string => trim($text) !== '' ? trim($text) : trim($fallback);
    $shownName = $translating ? $or($name, $src['name']) : trim($name);
@endphp
{{-- After «Lên»/«Xuống» (`back`) the moved rows are put in again and lose the focus: it goes back to the button,
     or to what the member entered since. A focus that was not lost stays (the search of the top bar). Some
     browsers give a pressed button or box no focus, so the press counts too. --}}
<div class="flex flex-col gap-4" x-data="{ at: null, seen(el) { this.at = el.closest('button, a, input, select, textarea') ?? this.at } }"
     x-on:focusin="seen($event.target)" x-on:click="seen($event.target)"
     x-on:bm-focus.window="requestAnimationFrame(() => { const to = document.getElementById($event.detail.id); if (! $event.detail.back) { to?.focus() } else if (document.activeElement === document.body) { (at?.isConnected ? at : to)?.focus() } })"
     x-on:bm-first-error.window="$wire.openFirstError()">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        {{-- the way back sits on its own line on a phone, beside the title from 640 --}}
        <div class="basis-full sm:basis-auto">
            <x-bs-admin::button variant="ghost" color="secondary" :href="route('admin.form-builder.index')" wire:navigate>
                <x-bs-admin::icon name="ri-arrow-left" class="size-4" /> {{ __('form_builder.title') }}
            </x-bs-admin::button>
        </div>
        <div class="flex min-w-0 flex-auto items-start gap-2">
            <h1 class="m-0 min-w-0 flex-auto text-[calc(1.25rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]">{{ $title }}</h1>
            @if ($ulid !== null)
                @php $formName = $translating ? $src['name'] : trim($saved['name']); @endphp
                <x-bs-admin::list.actions head name="" :label="__('admin.list.more_for', ['name' => __('form_builder.editing_form')])" :title="__('form_builder.more_aria', ['name' => $formName])">
                    <x-slot:menu>
                        @if ($pagePath !== null)
                            <x-bs-admin::list.menu-item icon="ri-external-link" :href="$pagePath" target="_blank" rel="noopener">{{ __('form_builder.view_page') }}</x-bs-admin::list.menu-item>
                        @else
                            {{-- the «Đặt biểu mẫu vào trang» card below says how --}}
                            <x-bs-admin::list.menu-item icon="ri-layout-masonry" x-on:click="$dispatch('bm-focus', { id: 'bm-s4-h' })">{{ __('form_builder.place_on_page') }}</x-bs-admin::list.menu-item>
                        @endif
                        @if ($canDelete)
                            @include('admin::livewire.forms.partials.delete-item', ['ulid' => $ulid])
                        @endif
                    </x-slot:menu>
                </x-bs-admin::list.actions>
            @endif
        </div>
    </div>

    @if (count($langBar) > 1)
        {{-- The language bar (board 15, the editors' shared bar): the language open and how far every other is
             written; another opens in this editor with its own link, through the unsaved-changes question. With
             «Dịch sang N ngôn ngữ» / «Dịch bản X», or «Dịch — đang khóa» and its band under the bar. --}}
        @include('admin::partials.ai-lang-bar', ['focus' => 'bm-name', 'planOn' => $langManage !== null, 'glyph' => 'size-[1.15em] shrink-0', 'lockUnder' => true, 'sourceLine' => $aiSourceLine])
    @endif

    <div class="flex flex-wrap items-start gap-4">
        <div class="flex min-w-0 flex-[999_1_520px] flex-col gap-4">
            {{-- Thông tin chung --}}
            <section class="{{ $card }}" aria-labelledby="bm-s1">
                <div class="{{ $head }}"><h2 id="bm-s1" class="{{ $h2 }}">{{ __('form_builder.card_general') }}</h2></div>
                <div class="flex min-w-0 flex-col gap-4 p-4">
                    <div>
                        <label for="bm-name" class="{{ $lab }}">{{ __('form_builder.name_label') }} <span class="text-danger-text" aria-hidden="true">*</span>@if ($multiLocale)<x-bs-admin::lang-chip :code="$locale" class="ms-auto" />@endif</label>
                        <input id="bm-name" type="text" class="field {{ $in }}" wire:model.blur="name" maxlength="200" dir="{{ $textDir }}" lang="{{ $locale }}" @unless ($translating) required @endunless
                            placeholder="{{ $translating ? $src['name'] : __('form_builder.name_placeholder') }}" @if ($err('name')) aria-invalid="true" @endif
                            aria-describedby="@if ($err('name'))bm-name-e @endif bm-name-h" @if ($isNew && $ulid === null) autofocus @endif>
                        @if ($err('name'))
                            <x-bs-admin::field-error id="bm-name-e" class="mt-1.5">{{ $err('name') }}</x-bs-admin::field-error>
                        @endif
                        <p id="bm-name-h" class="{{ $hint }}">{{ __('form_builder.name_hint') }}</p>
                    </div>
                    <div class="flex min-h-hit items-center gap-3">
                        <div class="min-w-0 flex-auto">
                            <b id="bm-active-l" class="block font-semibold text-text-strong">{{ __('form_builder.active_label') }} · {{ $active ? __('form_builder.on') : __('form_builder.off') }}</b>
                            <span id="bm-active-h" class="text-small text-text-muted">{{ $active ? __('form_builder.active_on_hint') : __('form_builder.active_off_hint') }}</span>
                        </div>
                        @if ($translating)
                            <x-bs-admin::shared-chip :why="$sharedWhy" />
                        @endif
                        <button type="button" role="switch" class="switch hit-area" aria-checked="{{ $active ? 'true' : 'false' }}"
                            aria-label="{{ __('form_builder.active_label') }}" aria-describedby="bm-active-h" @if ($translating) disabled title="{{ $sharedWhy }}" @else wire:click="$toggle('active')" @endif></button>
                    </div>
                </div>
            </section>

            {{-- Các ô khách cần điền --}}
            <section class="{{ $card }}" aria-labelledby="bm-s2">
                <div class="{{ $head }}">
                    <h2 id="bm-s2" class="{{ $h2 }}">{{ __('form_builder.card_fields') }}</h2>
                    <span class="text-small text-text-muted">{{ trans_choice('form_builder.fields_n', count($fields) + 1, ['n' => count($fields) + 1]) }}</span>
                </div>
                <div class="flex min-w-0 flex-col gap-4 p-4">
                    {{-- always on the page, so a screen reader hears what is put into it; a new element each move --}}
                    <p class="sr-only" role="status" aria-live="polite" data-moved>@if ($said !== '')<span wire:key="bm-said-{{ $saidSeq }}">{{ $said }}</span>@endif</p>
                    <p class="m-0 text-small text-text-muted">{{ __('form_builder.fields_hint_drag') }} <x-bs-admin::icon name="ri-draggable" class="inline size-4 align-text-bottom" /> {{ __('form_builder.fields_hint_rest', ['n' => count($kinds)]) }}</p>
                    @if ($translating)
                        <p class="m-0 flex items-start gap-1.5 text-small text-text-muted"><x-bs-admin::icon name="ri-lock" class="mt-0.5 size-4 shrink-0" />{{ __('form_builder.shared_fields_hint') }}</p>
                    @endif
                    <div class="flex flex-col overflow-hidden rounded-md border border-border" role="list" aria-label="{{ __('form_builder.fields_label') }}" @unless ($translating) wire:sort="sortField" @endunless>
                        @foreach ($fields as $i => $f)
                            @php
                                $key = $f['key'];
                                $open = $openKey === $key;
                                $label = $translating ? ($or($f['label'], $src['labels'][$key] ?? '') ?: __('form_builder.field_unnamed')) : (trim($f['label']) !== '' ? $f['label'] : __('form_builder.field_unnamed'));
                                $missing = $translating && trim($f['label']) === '';
                                $fe = $err('f:'.$key);
                                $labelBad = $fe !== null && ($shown['f:'.$key]['id'] ?? '') === 'bm-l-'.$key;
                                $choicesBad = $fe !== null && ! $labelBad;
                                $keepErr = $err('k:'.$key);
                                $rowErr = $fe ?? $keepErr;
                            @endphp
                            <div role="listitem" wire:key="bm-f-{{ $key }}" @unless ($translating) wire:sort:item="{{ $key }}" @endunless @class(['flex flex-col bg-surface', 'border-t border-border' => $i > 0])>
                                <div class="flex min-h-13 flex-wrap items-center gap-2 py-1.5 pe-2 ps-1">
                                    <span @unless ($translating) wire:sort:handle @endunless @class(['inline-flex h-11 w-8 shrink-0 items-center justify-center text-text-muted', 'cursor-grab' => ! $translating, 'opacity-50' => $translating]) title="{{ __('form_builder.drag') }}" aria-hidden="true">
                                        <x-bs-admin::icon name="ri-draggable" class="size-5" />
                                    </span>
                                    <div class="flex min-w-0 flex-[1_1_200px] flex-col">
                                        <b class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $label }}</b>
                                        <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-caption text-text-muted">
                                            <span class="inline-flex items-center gap-1"><x-bs-admin::icon :name="$icons[$f['type']] ?? 'ri-text'" class="size-4" /> {{ __('form_builder.type.'.$f['type']) }}</span>
                                            @if ($f['required'])<span class="font-semibold text-danger-text">* {{ __('form_builder.required') }}</span>@endif
                                            @if ($missing)<span class="inline-flex items-center gap-1 text-warning-text"><span class="lb-dot" data-k="partial" aria-hidden="true"></span>{{ __('form_builder.field_missing_lang', ['lang' => $langName]) }}</span>@endif
                                            @if ($rowErr !== null && ! $open)<span class="inline-flex items-center gap-1 text-danger-text"><x-bs-admin::icon name="ri-error-warning" class="size-4 shrink-0" />{{ $rowErr }}</span>@endif
                                        </span>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-1" wire:sort:ignore>
                                        <x-bs-admin::button size="sm" variant="outline" color="secondary" id="bm-up-{{ $key }}" wire:click="move({{ Js::from($key) }}, -1)" data-repeat :disabled="$translating"
                                            :aria-disabled="$i === 0 ? 'true' : 'false'" class="aria-disabled:opacity-50"
                                            :aria-label="__('form_builder.up_aria', ['label' => $label])" :title="__('form_builder.up_aria', ['label' => $label])">
                                            <x-bs-admin::icon name="ri-arrow-up" class="size-4" /><span class="max-[599.98px]:sr-only">{{ __('form_builder.up') }}</span>
                                        </x-bs-admin::button>
                                        <x-bs-admin::button size="sm" variant="outline" color="secondary" id="bm-dn-{{ $key }}" wire:click="move({{ Js::from($key) }}, 1)" data-repeat :disabled="$translating"
                                            :aria-disabled="$i === $last ? 'true' : 'false'" class="aria-disabled:opacity-50"
                                            :aria-label="__('form_builder.down_aria', ['label' => $label])" :title="__('form_builder.down_aria', ['label' => $label])">
                                            <x-bs-admin::icon name="ri-arrow-down" class="size-4" /><span class="max-[599.98px]:sr-only">{{ __('form_builder.down') }}</span>
                                        </x-bs-admin::button>
                                        <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="toggleField({{ Js::from($key) }})"
                                            aria-expanded="{{ $open ? 'true' : 'false' }}" aria-controls="bm-fe-{{ $key }}">
                                            <x-bs-admin::icon :name="$open ? 'ri-arrow-up-s' : 'ri-pencil'" class="size-4" /> {{ $open ? __('form_builder.collapse') : __('form_builder.edit') }}
                                        </x-bs-admin::button>
                                    </div>
                                </div>
                                @if ($open)
                                    <div id="bm-fe-{{ $key }}" class="flex flex-col gap-3 border-t border-dashed border-border-strong bg-surface-muted px-4 pb-4 pt-3" wire:sort:ignore>
                                        <div class="grid gap-4 min-[600px]:grid-cols-2">
                                            <div>
                                                <label for="bm-l-{{ $key }}" class="{{ $lab }}">{{ __('form_builder.field_label') }} <span class="text-danger-text" aria-hidden="true">*</span>@if ($multiLocale)<x-bs-admin::lang-chip :code="$locale" class="ms-auto" />@endif</label>
                                                <input id="bm-l-{{ $key }}" type="text" class="field {{ $in }}" wire:model.blur="fields.{{ $i }}.label" maxlength="200" dir="{{ $textDir }}" lang="{{ $locale }}" @unless ($translating) required @endunless
                                                    placeholder="{{ $translating ? ($src['labels'][$key] ?? '') : __('form_builder.field_label_placeholder') }}" @if ($labelBad) aria-invalid="true" aria-describedby="bm-l-{{ $key }}-e" @endif>
                                                @if ($labelBad)
                                                    <x-bs-admin::field-error id="bm-l-{{ $key }}-e" class="mt-1.5">{{ $fe }}</x-bs-admin::field-error>
                                                @endif
                                            </div>
                                            <div>
                                                <label for="bm-t-{{ $key }}" class="{{ $lab }}">{{ __('form_builder.field_type') }}@if ($translating)<x-bs-admin::shared-chip :why="$sharedWhy" class="ms-auto" />@endif</label>
                                                <select id="bm-t-{{ $key }}" class="field {{ $in }} disabled:opacity-60" wire:model.live="fields.{{ $i }}.type" @disabled($translating)>
                                                    @foreach ($icons as $kind => $icon)
                                                        @continue(! isset($kinds[$kind]) && ! ($kind === 'file' && isset($fileRows[$key])))
                                                        <option value="{{ $kind }}">{{ __('form_builder.type.'.$kind) }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>
                                        @if ($f['type'] === 'file')
                                            {{-- «Tệp đính kèm»: which files it takes (the platform's kinds; one this field
                                                 already has stays listed), how many, and the size note. --}}
                                            <fieldset class="m-0 min-w-0 border-0 p-0">
                                                <legend class="{{ $lab }} p-0">{{ __('form_builder.file_accept') }}</legend>
                                                <div class="flex flex-col gap-2">
                                                    @foreach (array_values(array_unique([...$fileKinds, $f['accept']])) as $acc)
                                                        @php $accOn = $f['accept'] === $acc; @endphp
                                                        <label @class(['flex min-h-hit cursor-pointer items-start gap-2.5 rounded-md border px-3 py-2.5', 'border-border-strong' => ! $accOn, 'border-primary-text bg-[color-mix(in_srgb,var(--color-primary-text)_6%,transparent)]' => $accOn])>
                                                            <input type="radio" name="bm-a-{{ $key }}" value="{{ $acc }}" class="mt-0.5 size-4.5 shrink-0 accent-primary-text" wire:model.live="fields.{{ $i }}.accept" @disabled($translating)>
                                                            <span class="flex min-w-0 flex-col gap-1 text-body text-text-strong [overflow-wrap:anywhere]">
                                                                <span>{{ __('form_builder.file_kind.'.$acc) }}</span>
                                                                @if ($accOn)
                                                                    <small class="text-small text-text-muted">{{ __('form_builder.file_ext', ['ext' => implode(' · ', array_map(fn (string $e): string => '.'.$e, \App\Modules\Forms\Support\LeadFileKinds::KINDS[$acc] ?? []))]) }}</small>
                                                                @endif
                                                            </span>
                                                        </label>
                                                    @endforeach
                                                </div>
                                            </fieldset>
                                            <div class="grid gap-4 min-[600px]:grid-cols-2">
                                                <div>
                                                    <label for="bm-m-{{ $key }}" class="{{ $lab }}">{{ __('form_builder.file_max') }}</label>
                                                    <select id="bm-m-{{ $key }}" class="field {{ $in }} disabled:opacity-60" wire:model.live="fields.{{ $i }}.max_files" @disabled($translating)>
                                                        @for ($n = 1; $n <= \App\Modules\Forms\Support\FormFieldTypes::MAX_FILES; $n++)
                                                            <option value="{{ $n }}">{{ trans_choice('form_builder.file_max_n', $n, ['n' => $n]) }}</option>
                                                        @endfor
                                                    </select>
                                                </div>
                                            </div>
                                            <div class="flex items-start gap-2 text-body text-text">
                                                <x-bs-admin::icon name="ri-information" class="mt-0.5 size-ic shrink-0 text-info-text" />
                                                <p class="m-0 flex min-w-0 flex-col gap-1">
                                                    <b class="font-semibold">{{ __('form_builder.file_size', ['mb' => $fileMaxMb]) }}</b>
                                                    <span class="text-small text-text-muted">{{ __('form_builder.file_bigger') }}</span>
                                                </p>
                                            </div>
                                            @if (isset($cvPeriods[$key]))
                                                {{-- «Thời hạn giữ CV»: never chosen for the member. Once one is chosen, picking the empty
                                                     line again puts the chosen one back (the server takes the four periods only). The
                                                     select grows with the member's text size so its words are not cut. --}}
                                                <div class="flex flex-col gap-1.5"
                                                    x-on:change.capture="if ($event.target.value === '') { $event.stopPropagation(); $event.target.value = $wire.fields[{{ $i }}]?.keep_months ?? '' }">
                                                    <label for="bm-k-{{ $key }}" class="{{ $lab }}">{{ __('form_builder.cv_keep_label') }} <span class="text-danger-text" aria-hidden="true">*</span></label>
                                                    <select id="bm-k-{{ $key }}" class="field {{ $in }} max-w-[calc(16rem+var(--user-text-boost)*12)] disabled:opacity-60" wire:model.live="fields.{{ $i }}.keep_months" wire:blur="touchPeriod({{ Js::from($key) }})" @disabled($translating)
                                                        aria-required="true" aria-describedby="{{ $keepErr !== null ? 'bm-kh-'.$key.' ' : '' }}bm-kh2-{{ $key }}" @if ($keepErr !== null) aria-invalid="true" @endif>
                                                        <option value="">{{ __('form_builder.cv_keep_choose') }}</option>
                                                        @foreach (\App\Modules\Forms\Support\CvKeepingPeriod::MONTHS as $months)
                                                            <option value="{{ $months }}">{{ trans_choice('form_builder.cv_keep_n', $months, ['count' => $months]) }}</option>
                                                        @endforeach
                                                    </select>
                                                    @if ($keepErr !== null)
                                                        <x-bs-admin::field-error id="bm-kh-{{ $key }}">{{ $keepErr }}</x-bs-admin::field-error>
                                                    @endif
                                                    <p id="bm-kh2-{{ $key }}" class="{{ $hint }}">{{ __('form_builder.cv_keep_hint') }}</p>
                                                    {{-- said politely by the live line, which is there from the start; the drawn one is for the eye --}}
                                                    <x-bs-admin::sr-live>{{ $cvPeriods[$key] ? __('form_builder.cv_keep_changed') : '' }}</x-bs-admin::sr-live>
                                                    @if ($cvPeriods[$key])
                                                        <p aria-hidden="true" class="m-0 flex items-start gap-1.5 text-small text-info-text"><x-bs-admin::icon name="ri-information" class="mt-0.5 size-4 shrink-0" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ __('form_builder.cv_keep_changed') }}</span></p>
                                                    @endif
                                                </div>
                                            @endif
                                        @endif
                                        @if (\App\Modules\Forms\Support\FormFieldTypes::isChoice($f['type']))
                                            <div>
                                                <label for="bm-o-{{ $key }}" class="{{ $lab }}">{{ __('form_builder.choices_label') }}@if ($multiLocale)<x-bs-admin::lang-chip :code="$locale" class="ms-auto" />@endif</label>
                                                <textarea id="bm-o-{{ $key }}" rows="4" class="{{ $in }} py-2 text-body" wire:model.blur="fields.{{ $i }}.choices" dir="{{ $textDir }}" lang="{{ $locale }}"
                                                    placeholder="{{ $translating ? ($src['choices'][$key] ?? '') : __('form_builder.choices_placeholder') }}" @if ($choicesBad) aria-invalid="true" aria-describedby="bm-o-{{ $key }}-e" @endif></textarea>
                                                @if ($choicesBad)
                                                    <x-bs-admin::field-error id="bm-o-{{ $key }}-e" class="mt-1.5">{{ $fe }}</x-bs-admin::field-error>
                                                @endif
                                            </div>
                                        @endif
                                        <label class="flex min-h-hit cursor-pointer items-center gap-2.5 text-body text-text">
                                            <input type="checkbox" class="size-4 shrink-0 accent-primary-text" wire:model.live="fields.{{ $i }}.required" @disabled($translating)>
                                            <span>{{ __('form_builder.required_check') }}</span>
                                        </label>
                                        <x-bs-admin::button size="sm" variant="outline" color="danger" class="self-start" wire:click="removeField({{ Js::from($key) }})" :disabled="$translating">
                                            <x-bs-admin::icon name="ri-delete-bin-6" class="size-4" /> {{ __('form_builder.remove_field') }}
                                        </x-bs-admin::button>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                        {{-- The consent box: the platform's sentence, required, always last; never edited here. --}}
                        <div role="listitem" @class(['flex items-start gap-2.5 bg-surface-muted p-3', 'border-t border-border' => $fields !== []])>
                            <x-bs-admin::icon name="ri-lock" class="mt-0.5 size-5 shrink-0 text-text-muted" />
                            <div class="flex min-w-0 flex-col gap-1.5">
                                <b class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $consentText }} <span class="text-primary-text underline">{{ __('form_builder.privacy') }}</span></b>
                                <span class="flex flex-wrap gap-1.5">
                                    <span class="inline-flex min-h-5.5 items-center gap-1 rounded-full bg-danger-soft px-2 py-0.5 text-caption font-semibold text-danger-text"><x-bs-admin::icon name="ri-checkbox" class="size-3.5" />{{ __('form_builder.consent_chip_required') }}</span>
                                    <span class="inline-flex min-h-5.5 items-center gap-1 rounded-full bg-surface-hover px-2 py-0.5 text-caption font-semibold text-text"><x-bs-admin::icon name="ri-lock" class="size-3.5" />{{ __('form_builder.consent_chip_locked') }}</span>
                                </span>
                                <small class="text-small text-text-muted">{{ __('form_builder.consent_note') }}</small>
                            </div>
                        </div>
                    </div>
                    @if (isset($shown['fields']))
                        <x-bs-admin::field-error id="bm-add-err" tabindex="-1">{{ $shown['fields']['msg'] }}</x-bs-admin::field-error>
                    @endif
                    @if ($translating)
                        <x-bs-admin::button variant="outline" color="secondary" id="bm-add" class="self-start" disabled :title="$sharedWhy">
                            <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('form_builder.add_field') }} <x-bs-admin::icon name="chevron-down" class="size-4" />
                        </x-bs-admin::button>
                    @elseif (count($fields) < \App\Modules\Forms\Support\FormDraft::MAX_FIELDS)
                        <x-bs-admin::dropdown class="self-start">
                            <x-slot:trigger>
                                <x-bs-admin::button variant="outline" color="secondary" id="bm-add" :aria-describedby="isset($shown['fields']) ? 'bm-add-err' : null">
                                    <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('form_builder.add_field') }} <x-bs-admin::icon name="chevron-down" class="size-4" />
                                </x-bs-admin::button>
                            </x-slot:trigger>
                            @foreach ($kinds as $kind => $icon)
                                <button type="button" class="w-full gap-2.5 px-3 text-start text-text hover:bg-surface-hover" x-on:click="open = false" wire:click="addField({{ Js::from($kind) }})">
                                    <x-bs-admin::icon :name="$icon" class="size-4 text-text-muted" />{{ __('form_builder.type.'.$kind) }}
                                </button>
                            @endforeach
                        </x-bs-admin::dropdown>
                    @else
                        <p class="m-0 text-small text-text-muted">{{ __('form_builder.fields_max', ['max' => \App\Modules\Forms\Support\FormDraft::MAX_FIELDS]) }}</p>
                    @endif
                </div>
            </section>

            {{-- Sau khi khách gửi --}}
            <section class="{{ $card }}" aria-labelledby="bm-s3">
                <div class="{{ $head }}"><h2 id="bm-s3" class="{{ $h2 }}">{{ __('form_builder.card_after') }}</h2></div>
                <div class="flex min-w-0 flex-col gap-4 p-4">
                    {{-- Khách thấy gì sau khi gửi: the thank-you sentence on the page, or a page of the website --}}
                    <fieldset class="m-0 min-w-0 border-0 p-0">
                        <legend class="{{ $lab }} p-0">{{ __('form_builder.after_label') }}@if ($translating)<x-bs-admin::shared-chip :why="$sharedWhy" class="ms-auto" />@endif</legend>
                        <div class="flex flex-col gap-2">
                            @foreach ([[false, 'after_msg', 'after_msg_hint'], [true, 'after_page', 'after_page_hint']] as [$mode, $optLabel, $optHint])
                                <label @class(['flex min-h-hit items-start gap-2.5 rounded-md border px-3 py-2.5', 'cursor-pointer' => ! $translating, 'border-border-strong' => $afterPage !== $mode, 'border-primary-text bg-[color-mix(in_srgb,var(--color-primary-text)_6%,transparent)]' => $afterPage === $mode])>
                                    <input type="radio" name="bm-after" class="mt-0.5 size-4.5 shrink-0 accent-primary-text" @checked($afterPage === $mode) wire:click="$set('afterPage', {{ $mode ? 'true' : 'false' }})" @disabled($translating)>
                                    <span class="flex min-w-0 flex-col gap-1 text-body text-text-strong [overflow-wrap:anywhere]">
                                        <span>{{ __('form_builder.'.$optLabel) }}</span>
                                        <small class="text-small text-text-muted">{{ __('form_builder.'.$optHint) }}</small>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    @if ($afterPage && $thanks !== null)
                        <div>
                            <label for="bm-thp" class="{{ $lab }}">{{ __('form_builder.thanks_page_label') }} <span class="text-danger-text" aria-hidden="true">*</span>@if ($translating)<x-bs-admin::shared-chip :why="$sharedWhy" class="ms-auto" />@endif</label>
                            @if ($thanks['search'] === null)
                                <select id="bm-thp" class="field {{ $in }} disabled:opacity-60" wire:model.live="thanksPage" wire:blur="touchThanksPage" @disabled($translating) aria-required="true"
                                    @if ($thpDescribed = trim(($err('redirect') ? 'bm-thp-e ' : '').($thanks['state'] === 'live' && $thanks['path'] !== null ? 'bm-thp-h' : ''))) aria-describedby="{{ $thpDescribed }}" @endif
                                    @if ($err('redirect')) aria-invalid="true" @endif>
                                    <option value="" disabled @selected(trim($thanksPage) === '')>{{ __('form_builder.thanks_page_choose') }}</option>
                                    @foreach ($thanks['options'] as $page)
                                        <option value="{{ $page['ulid'] }}" @disabled($page['disabled']) @selected(trim($thanksPage) === $page['ulid'])>{{ $page['title'] }}</option>
                                    @endforeach
                                </select>
                            @else
                                @include('admin::livewire.forms.partials.thanks-search', ['search' => $thanks['search']])
                            @endif
                            @if ($err('redirect'))
                                <x-bs-admin::field-error id="bm-thp-e" class="mt-1.5">{{ $err('redirect') }}</x-bs-admin::field-error>
                            @endif
                            @if ($thanks['state'] === 'off' || $thanks['state'] === 'gone')
                                <x-bs-admin::alert color="warning" icon="ri-alert" role="status" class="mt-2">
                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                    <span class="min-w-0 flex-[1_1_15rem] text-small [overflow-wrap:anywhere]">{{ $thanks['state'] === 'off' ? __($thanks['shut'] ? 'form_builder.thanks_page_shut' : 'form_builder.thanks_page_off', ['title' => $thanks['title']]) : __('form_builder.thanks_page_gone') }}</span>
                                    @if ($thanks['state'] === 'off' && $pagesHref !== null)
                                        <x-bs-admin::button size="sm" variant="outline" color="secondary" :href="$pagesHref" target="_blank" rel="noopener">
                                            <x-bs-admin::icon name="ri-external-link" class="size-4" /> {{ __('form_builder.thanks_page_open') }}
                                        </x-bs-admin::button>
                                    @endif
                                    </div>
                                </x-bs-admin::alert>
                            @endif
                            @if ($thanks['state'] === 'live' && $thanks['path'] !== null)
                                <p id="bm-thp-h" class="{{ $hint }}">
                                    {{ $multiLocale ? __('form_builder.thanks_page_go_lang', ['lang' => $langName]) : __('form_builder.thanks_page_go') }}
                                    <a href="{{ $thanks['path'] }}" target="_blank" rel="noopener" class="font-semibold text-primary-text underline underline-offset-2 [overflow-wrap:anywhere]">{{ $thanks['path'] }}</a>.
                                    {{ __('form_builder.thanks_page_only') }}
                                </p>
                            @endif
                            @if ($thanks['state'] === 'live' && $thanks['missing'])
                                <p class="{{ $hint }} flex items-start gap-1.5 text-warning-text"><x-bs-admin::icon name="ri-translate-2" class="mt-0.5 size-4 shrink-0" />{{ __('form_builder.thanks_page_no_tr', ['title' => $thanks['title'], 'lang' => $langName]) }}</p>
                            @endif
                        </div>
                    @endif
                    <div>
                        <label for="bm-thx" class="{{ $lab }}">{{ $afterPage ? __('form_builder.success_label_fallback') : __('form_builder.success_label') }}@if ($multiLocale)<x-bs-admin::lang-chip :code="$locale" class="ms-auto" />@endif</label>
                        <textarea id="bm-thx" rows="3" class="{{ $in }} py-2 text-body" wire:model.blur="success" maxlength="1000" dir="{{ $textDir }}" lang="{{ $locale }}"
                            placeholder="{{ $translating && $src['success'] !== '' ? $src['success'] : __('form_builder.success_placeholder') }}" @if ($err('success')) aria-invalid="true" aria-describedby="bm-thx-e" @endif></textarea>
                        @if ($err('success'))
                            <x-bs-admin::field-error id="bm-thx-e" class="mt-1.5">{{ $err('success') }}</x-bs-admin::field-error>
                        @endif
                        @if ($afterPage)
                            <p class="{{ $hint }}">{{ in_array($thanks['state'] ?? '', ['off', 'gone'], true) ? __('form_builder.success_fallback_active') : __('form_builder.success_fallback_hint') }}</p>
                        @endif
                    </div>
                    <div>
                        <span id="bm-em-l" class="{{ $lab }}">{{ __('form_builder.notify_label') }}@if ($translating)<x-bs-admin::shared-chip :why="$sharedWhy" class="ms-auto" />@endif</span>
                        <div class="flex flex-wrap items-center gap-1.5" role="list" aria-labelledby="bm-em-l">
                            @forelse ($emails as $j => $email)
                                <span role="listitem" wire:key="bm-em-{{ $j }}-{{ md5($email) }}" class="inline-flex min-h-8 max-w-full items-center gap-1 rounded-full bg-surface-hover pe-1 ps-2.5 text-small text-text-strong [overflow-wrap:anywhere]">
                                    {{ $email }}
                                    <button type="button" class="hit-area inline-flex size-6 shrink-0 items-center justify-center rounded-full text-text-muted hover:bg-surface hover:text-text"
                                        aria-label="{{ __('form_builder.email_remove', ['email' => $email]) }}" title="{{ __('form_builder.email_remove', ['email' => $email]) }}" wire:click="removeEmail({{ \Illuminate\Support\Js::from($j) }})" @disabled($translating)>
                                        <x-bs-admin::icon name="ri-close" class="size-4" />
                                    </button>
                                </span>
                            @empty
                                <span role="listitem" class="inline-flex items-start gap-1.5 text-small text-warning-text"><x-bs-admin::icon name="ri-alert" class="mt-0.5 size-4 shrink-0" />{{ __('form_builder.notify_none') }}</span>
                            @endforelse
                        </div>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <input type="email" inputmode="email" autocomplete="off" class="field {{ $in }} min-w-0 flex-[1_1_14rem] disabled:opacity-60" wire:model="newEmail" @disabled($translating)
                                wire:keydown.enter.prevent="addEmail" aria-label="{{ __('form_builder.notify_input') }}" placeholder="{{ __('form_builder.notify_placeholder') }}"
                                @if ($emailError !== '') aria-invalid="true" aria-describedby="bm-em-e" @endif>
                            <x-bs-admin::button variant="outline" color="secondary" wire:click="addEmail" :disabled="$translating">
                                <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('form_builder.notify_add') }}
                            </x-bs-admin::button>
                        </div>
                        @if ($emailError !== '')
                            <x-bs-admin::field-error id="bm-em-e" class="mt-1.5">{{ $emailError }}</x-bs-admin::field-error>
                        @endif
                        <p class="{{ $hint }}">{{ __('form_builder.notify_hint') }}</p>
                    </div>
                </div>
            </section>

            {{-- Đặt biểu mẫu vào trang: how a form reaches the website, and where it is already --}}
            <section id="bm-s4" class="{{ $card }} scroll-mt-4" aria-labelledby="bm-s4-h">
                <div class="{{ $head }}"><h2 id="bm-s4-h" tabindex="-1" class="{{ $h2 }}">{{ __('form_builder.place_title') }}</h2></div>
                <div class="flex min-w-0 flex-col items-start gap-3 p-4">
                    <p class="m-0 text-body text-text [overflow-wrap:anywhere]">{{ __('form_builder.place_text', ['name' => $translating ? $src['name'] : (trim($name) !== '' ? trim($name) : trim($saved['name']))]) }}</p>
                    @if ($pagePath !== null)
                        <p class="{{ $hint }} mt-0">{{ __('form_builder.place_on') }}
                            <a href="{{ $pagePath }}" target="_blank" rel="noopener" class="font-semibold text-primary-text underline underline-offset-2">{{ $pagePath }}</a></p>
                    @endif
                    @if ($pagesHref !== null)
                        <x-bs-admin::button variant="outline" color="secondary" :href="$pagesHref" wire:navigate>
                            <x-bs-admin::icon name="ri-layout-masonry" class="size-4" /> {{ __('form_builder.place_open') }}
                        </x-bs-admin::button>
                    @endif
                </div>
            </section>
        </div>

        {{-- Xem trước — khách thấy: the draft as the visitor will see it; nothing in it can be pressed. --}}
        <aside class="min-w-0 flex-[1_1_300px] lg:sticky lg:top-[calc(var(--topbar-height)+var(--support-bar-h,0px)+1rem)]" aria-labelledby="bm-pv-h">
            <section class="{{ $card }}">
                <div class="{{ $head }}">
                    <h2 id="bm-pv-h" class="{{ $h2 }}">{{ __('form_builder.preview_title') }}</h2>
                    <x-bs-admin::button size="sm" variant="ghost" color="primary" aria-pressed="{{ $showThanks ? 'true' : 'false' }}" wire:click="$toggle('showThanks')">
                        {{ $showThanks ? __('form_builder.preview_form') : __('form_builder.preview_thanks') }}
                    </x-bs-admin::button>
                </div>
                <div class="flex flex-col gap-3 bg-surface-muted p-4" dir="{{ $textDir }}" inert>
                    <b class="text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $shownName }}</b>
                    @if ($showThanks && ($thanks['state'] ?? '') === 'live')
                        <div class="flex gap-2 rounded-md bg-success-soft p-4 text-success-text">
                            <x-bs-admin::icon name="ri-external-link" class="size-5 shrink-0" />
                            <span class="flex min-w-0 flex-col gap-1 [overflow-wrap:anywhere]">
                                <span>{{ __('form_builder.preview_redirect', ['title' => $thanks['title']]) }}</span>
                                @if ($thanks['path'] !== null)
                                    <a href="{{ $thanks['path'] }}" target="_blank" rel="noopener" class="font-semibold underline underline-offset-2">{{ __('form_builder.preview_redirect_open', ['path' => $thanks['path']]) }}</a>
                                @endif
                            </span>
                        </div>
                    @elseif ($showThanks)
                        <div class="flex gap-2 rounded-md bg-success-soft p-4 text-success-text">
                            <x-bs-admin::icon name="ri-checkbox-circle" class="size-5 shrink-0" /><span class="[overflow-wrap:anywhere]">{{ trim($success) !== '' ? trim($success) : ($translating && $src['success'] !== '' ? $src['success'] : $thanksDefault) }}</span>
                        </div>
                    @else
                        @foreach ($fields as $f)
                            @php $pl = (($translating ? $or($f['label'], $src['labels'][$f['key']] ?? '') : trim($f['label'])) ?: __('form_builder.field_unnamed')).($f['required'] ? ' *' : ''); @endphp
                            @if ($f['type'] === 'checkbox')
                                <span class="flex items-start gap-2 text-small font-semibold text-text-strong"><span class="mt-0.5 size-4 shrink-0 rounded-sm border border-border-input bg-surface"></span><span class="[overflow-wrap:anywhere]">{{ $pl }}</span></span>
                            @elseif ($f['type'] === 'file')
                                <span class="flex flex-col gap-1 text-small font-semibold text-text-strong">
                                    <span class="[overflow-wrap:anywhere]">{{ $pl }}</span>
                                    <span class="flex min-h-9 items-center gap-2 rounded border border-dashed border-border-input bg-surface px-3 py-2 text-small font-normal text-text-muted [overflow-wrap:anywhere]"><x-bs-admin::icon name="ri-attachment-2" class="size-4 shrink-0" /><span>{{ __('form_builder.file_preview', ['types' => __('form_builder.file_types.'.($f['accept'] !== '' ? $f['accept'] : 'cad'))]) }}</span></span>
                                </span>
                            @else
                                <span class="flex flex-col gap-1 text-small font-semibold text-text-strong">
                                    <span class="[overflow-wrap:anywhere]">{{ $pl }}</span>
                                    <span @class(['rounded border border-border-input bg-surface', 'min-h-18' => $f['type'] === 'textarea', 'min-h-9' => $f['type'] !== 'textarea'])></span>
                                </span>
                            @endif
                        @endforeach
                        <span class="flex items-start gap-2 text-small font-semibold text-text-strong"><span class="mt-0.5 size-4 shrink-0 rounded-sm border border-border-input bg-surface"></span><span class="[overflow-wrap:anywhere]">{{ $consentText }} <u>{{ $privacyLabel }}</u> *</span></span>
                        <span class="inline-flex min-h-10 items-center self-start rounded bg-primary px-4.5 font-semibold text-white">{{ $sendLabel }}</span>
                    @endif
                </div>
            </section>
        </aside>
    </div>

    <x-bs-admin::save-bar :changes="$changes" :invalid="$invalid" :confirm="$unchecked" live first-error="bm-first-error" />
    <x-bs-admin::unsaved-dialog :count="$changes" :label="$title" save="save" discard="resetChanges" :body="$leave"
        :save-label="__('form_builder.leave_save')" :discard-label="__('form_builder.leave_discard')" />
    <x-bs-admin::toast :message="$toastMsg" :tone="$toastTone" :seq="$toastSeq" :sticky="$toastTone === 'info'" dismiss="closeToast" :undo="$removed !== null || $switchUndo !== null ? 'undoLast' : null" />
    @if ($ulid !== null)
        @include('admin::livewire.forms.partials.delete-dialog')
    @endif
</div>
