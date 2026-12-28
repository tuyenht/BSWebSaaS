@php
    // «Thương hiệu trắng» of the platform (design: settings section `p-branding`): one group. The logo opens
    // the device's own files: a real file input with the field's name, and buttons that open it. The colour
    // is a radio group of samples (native radios, so the arrow keys move inside it), its explanation
    // under it; the switch and the name keep theirs behind the (i) button.
    $logoBad = $logoError !== '';
    $logoNews = $logo === $logoInForce ? '' : __($logo === '' ? 'admin.whitelabel.logo.will_go' : 'admin.whitelabel.logo.will_show');
    $logoDescribed = trim(($logoBad ? 'wl-logo-err ' : '').'wl-logo-d');
    // a refused picture is never in the draft, and one that storage did not take may be sent again: neither
    // holds the save bar back, as a field with a wrong value does
    $wrongFields = count($errors->keys());
    $errorCount = $wrongFields + (int) $logoBad;
    $label = 'text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong';
    $note = 'rounded-lg border border-border bg-surface px-3 py-2.5 text-caption leading-relaxed text-text [overflow-wrap:break-word]';
    $infoButton = 'hit-area inline-flex size-control shrink-0 items-center justify-center rounded-md text-text-muted hover:text-primary-text aria-expanded:text-primary-text max-md:size-7';
    $glyph = 'size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))]';
    $nameBad = $errors->has('form.built_by_name');
@endphp
<x-bs-admin::settings-shell active="branding" :unsaved="$changes" :invalid="$wrongFields" live-errors first-error="branding-first-error">
    <div class="@container/gs flex flex-col gap-4" data-set-form
         x-data="{ open: 'console', info: null, pickLogo() { const file = document.getElementById('wl-logo'); file.value = ''; file.click() } }"
         x-on:branding-first-error.window="open = 'console'; $nextTick(() => { const bad = $el.querySelector('[aria-invalid=true]:not([type=file])') ?? $el.querySelector('[aria-invalid=true]'); (bad?.type === 'file' ? $el.querySelector('[data-logo-pick]') : bad?.querySelector('input:checked') ?? bad?.querySelector('input') ?? bad)?.focus() })"
         x-on:branding-logo-focus.window="$nextTick(() => { if ((document.activeElement ?? document.body) === document.body) $el.querySelector('[data-logo-pick]')?.focus() })"
         x-on:keydown.escape="if (info) { const b = $el.querySelector('[aria-controls=\'' + info + '\']'); info = null; b?.focus() }">
        @if ($errorCount > 0)
            <x-bs-admin::alert color="danger" icon="ri-error-warning">{{ __('admin.gs.banner', ['count' => $errorCount]) }}</x-bs-admin::alert>
        @endif

        {{-- The preview (resources/js/admin-brand.js): the chosen colour's tokens in a style of their own, gone when
             the page is left. wire:ignore keeps what was drawn at load through the redraws. --}}
        <div hidden wire:ignore x-data="brandPreview({{ \Illuminate\Support\Js::from($tokens) }})" x-effect="paint($wire.form.color)"
             x-on:brand-saved.window="keep($event.detail.color, $event.detail.at)"></div>

        <x-bs-admin::settings-group key="console" id="wl-g-console" :title="__('admin.whitelabel.g.console')" :count="$showsBuiltBy ? 4 : 3" :bad="$errorCount"
                                    :first="true" class="flex flex-col gap-4">
            <div class="flex min-w-0 flex-col gap-1.5" wire:key="wl-f-logo">
                <label id="wl-logo-l" for="wl-logo" class="{{ $label }} self-start">{{ __('admin.whitelabel.f.logo') }}</label>
                <div class="relative">
                    <input id="wl-logo" type="file" accept="image/png,.png" wire:model="logoFile" tabindex="-1" class="sr-only"
                           aria-invalid="{{ $logoBad ? 'true' : 'false' }}" aria-describedby="{{ $logoDescribed }}">
                    @if ($logo !== '')
                        <div role="group" aria-labelledby="wl-logo-l" wire:key="wl-logo-on" class="flex flex-wrap items-center gap-3.5 rounded-lg border bg-surface p-3 {{ $logoBad ? 'border-danger-text' : 'border-border' }}">
                            @if ($logoSrc !== null)
                                <img src="{{ $logoSrc }}" alt="" class="size-[58px] shrink-0 rounded-md border border-border bg-white object-contain p-1" decoding="async">
                            @else
                                <span class="inline-flex size-[58px] shrink-0 items-center justify-center rounded-md border border-border bg-surface-muted text-text-muted"><x-bs-admin::icon name="ri-image-edit" class="size-6" /></span>
                            @endif
                            <div class="flex min-w-[8rem] flex-1 flex-col gap-0.5">
                                <span class="text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong [overflow-wrap:anywhere]">{{ __($logo === $logoInForce ? 'admin.whitelabel.logo.in_force' : 'admin.whitelabel.logo.chosen') }}</span>
                                <span class="text-caption text-text-muted">{{ $logoMeta !== '' ? $logoMeta : 'PNG' }}</span>
                            </div>
                            <div class="flex shrink-0 items-center gap-[7px]">
                                <x-bs-admin::button size="sm" variant="outline" color="secondary" data-logo-pick x-on:click="pickLogo()" wire:loading.attr="disabled" wire:target="logoFile" :aria-describedby="$logoDescribed">{{ __('admin.seoset.share_change') }}</x-bs-admin::button>
                                <x-bs-admin::tooltip :text="__('admin.seoset.share_remove')">
                                    <x-bs-admin::button size="sm" variant="outline" color="secondary" icon wire:click="removeLogo" wire:loading.attr="disabled" wire:target="logoFile" :aria-label="__('admin.seoset.share_remove')">
                                        <x-bs-admin::icon name="ri-delete-bin-6" class="size-[min(1.5rem,calc(0.9375rem+var(--user-text-boost)))]" />
                                    </x-bs-admin::button>
                                </x-bs-admin::tooltip>
                            </div>
                        </div>
                    @else
                        <button type="button" wire:key="wl-logo-off" data-logo-pick x-on:click="pickLogo()" wire:loading.attr="disabled" wire:target="logoFile" aria-labelledby="wl-logo-l wl-logo-pick" aria-describedby="{{ $logoDescribed }}"
                                class="flex min-h-control w-full items-center gap-3.5 rounded-lg border border-dashed bg-surface p-4 text-start hover:border-primary-text {{ $logoBad ? 'border-danger-text' : 'border-border-strong' }}">
                            <x-bs-admin::icon name="ri-image-add" class="size-6 shrink-0 text-text-muted" />
                            <span id="wl-logo-pick" class="min-w-0 text-[calc(0.78125rem+var(--user-text-boost))] text-text-muted">{{ __('admin.whitelabel.logo.pick') }}</span>
                        </button>
                    @endif
                </div>
                <span id="wl-logo-d" class="text-caption leading-relaxed text-text-muted">{{ __('admin.whitelabel.hint.logo') }}</span>
                {{-- What is happening to the chosen picture: read out from the one live region, shown beside it. --}}
                <x-bs-admin::sr-live>
                    <span wire:loading wire:target="logoFile">{{ __('admin.whitelabel.logo.reading') }}</span>
                    <span wire:loading.remove wire:target="logoFile">{{ $logoBad ? $logoError : $logoNews }}</span>
                </x-bs-admin::sr-live>
                <span aria-hidden="true" class="text-caption text-text" wire:loading wire:target="logoFile">{{ __('admin.whitelabel.logo.reading') }}</span>
                @if ($logoNews !== '')
                    <span aria-hidden="true" class="text-caption text-text" wire:loading.remove wire:target="logoFile">{{ $logoNews }}</span>
                @endif
                @if ($logoBad)<x-bs-admin::field-error id="wl-logo-err">{{ $logoError }}</x-bs-admin::field-error>@endif
            </div>

            <div role="radiogroup" aria-labelledby="wl-color-l" aria-describedby="wl-color-d{{ $errors->has('form.color') ? ' wl-color-err' : '' }}" aria-invalid="{{ $errors->has('form.color') ? 'true' : 'false' }}" class="flex min-w-0 flex-col gap-2">
                <span id="wl-color-l" class="{{ $label }}">{{ __('admin.whitelabel.f.color') }}</span>
                <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,10.625rem),1fr))] gap-2">
                    @foreach ($choices as $key => $sample)
                        <label wire:key="wl-color-{{ $key }}"
                               class="group flex min-h-hit min-w-0 cursor-pointer items-center gap-2.5 rounded-md border border-border-input bg-surface px-3 py-2.5 hover:border-primary-text has-[:checked]:border-primary-text has-[:checked]:bg-[color-mix(in_srgb,var(--color-primary-base)_6%,var(--color-surface))] has-[:checked]:shadow-[0_0_0_1px_var(--color-primary-text)] has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary-text">
                            <input type="radio" name="wl-color" value="{{ $key }}" wire:model.live="form.color" class="sr-only" @checked(($form['color'] ?? null) === $key)>
                            <span class="hidden shrink-0 text-primary-text group-has-[:checked]:inline-flex"><x-bs-admin::icon name="ri-checkbox-circle-fill" :class="$glyph" /></span>
                            <span class="inline-flex shrink-0 text-text-muted group-has-[:checked]:hidden"><x-bs-admin::icon name="ri-checkbox-blank-circle" :class="$glyph" /></span>
                            <span class="size-[1.375rem] shrink-0 rounded border border-border-input" style="background: {{ $sample }};" aria-hidden="true"></span>
                            <span class="min-w-0 text-[calc(0.875rem+var(--user-text-boost))] font-semibold text-text-strong [overflow-wrap:anywhere]">{{ __('admin.whitelabel.color.'.$key) }}</span>
                        </label>
                    @endforeach
                </div>
                <span id="wl-color-d" class="text-caption leading-relaxed text-text-muted">{{ __('admin.whitelabel.hint.color') }}</span>
                @error('form.color')<x-bs-admin::field-error id="wl-color-err">{{ $message }}</x-bs-admin::field-error>@enderror
            </div>

            <div class="flex min-w-0 flex-col gap-1.5" wire:key="wl-f-show">
                <div class="flex items-center gap-3">
                    <span class="flex min-w-0 flex-1 flex-wrap items-center gap-x-[7px] gap-y-1">
                        <span id="wl-show-l" class="{{ $label }}">{{ __('admin.whitelabel.f.built_by_show') }}</span>
                        <button type="button" class="{{ $infoButton }}" x-on:click="info = info === 'wl-show-info' ? null : 'wl-show-info'" x-bind:aria-expanded="info === 'wl-show-info' ? 'true' : 'false'"
                                aria-controls="wl-show-info" aria-label="{{ __('admin.gs.info_aria') }}">
                            <x-bs-admin::icon name="ri-information" class="size-ic-sm" />
                        </button>
                    </span>
                    <span class="inline-flex min-h-hit shrink-0 items-center">
                        <x-bs-admin::switch :checked="$showsBuiltBy" wire:click="toggleBuiltBy" aria-labelledby="wl-show-l" aria-describedby="wl-show-info" />
                    </span>
                </div>
                <div id="wl-show-info" role="note" x-show="info === 'wl-show-info'" x-cloak class="{{ $note }}">{{ __('admin.whitelabel.hint.built_by_show') }}</div>
                @error('form.built_by_show')<x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>@enderror
            </div>

            @if ($showsBuiltBy)
                <div class="flex min-w-0 flex-col gap-1.5" wire:key="wl-f-name">
                    <label for="wl-name" class="{{ $label }} cursor-pointer">{{ __('admin.whitelabel.f.built_by_name') }}</label>
                    <input id="wl-name" type="text" wire:model.live.blur="form.built_by_name" maxlength="{{ \App\Modules\Admin\Support\PlatformBrandSettings::MAX['built_by_name'] }}" autocomplete="off"
                           aria-invalid="{{ $nameBad ? 'true' : 'false' }}" @if ($nameBad) aria-describedby="wl-name-err" @endif
                           class="field w-full min-w-0 rounded-md border bg-surface px-2.5 text-text {{ $nameBad ? 'border-danger-text' : 'border-border-input' }}">
                    @error('form.built_by_name')
                        <span id="wl-name-err" data-ferr class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                            <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $message }}</span>
                        </span>
                    @enderror
                </div>
            @endif
        </x-bs-admin::settings-group>
    </div>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" />
</x-bs-admin::settings-shell>
