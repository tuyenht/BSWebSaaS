@php
    // «Thương hiệu trắng» of the platform (design: settings section `p-branding`): one group. The colour
    // is a radio group of samples (native radios, so the arrow keys move inside it), its explanation
    // under it; the switch and the name keep theirs behind the (i) button.
    $errorCount = count($errors->keys());
    $label = 'text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong';
    $note = 'rounded-lg border border-border bg-surface px-3 py-2.5 text-caption leading-relaxed text-text [overflow-wrap:break-word]';
    $infoButton = 'hit-area inline-flex size-control shrink-0 items-center justify-center rounded-md text-text-muted hover:text-primary-text aria-expanded:text-primary-text max-md:size-7';
    $glyph = 'size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))]';
    $nameBad = $errors->has('form.built_by_name');
@endphp
<x-bs-admin::settings-shell active="branding" :unsaved="$changes" :invalid="$errorCount" live-errors first-error="branding-first-error">
    <div class="@container/gs flex flex-col gap-4" data-set-form
         x-data="{ open: 'console', info: null }"
         x-on:branding-first-error.window="open = 'console'; $nextTick(() => $el.querySelector('[aria-invalid=true]:not([disabled])')?.focus())"
         x-on:keydown.escape="if (info) { const b = $el.querySelector('[aria-controls=\'' + info + '\']'); info = null; b?.focus() }">
        @if ($errorCount > 0)
            <x-bs-admin::alert color="danger" icon="ri-error-warning">{{ __('admin.gs.banner', ['count' => $errorCount]) }}</x-bs-admin::alert>
        @endif

        {{-- The preview: the chosen colour's tokens in a style of their own after the printed block, gone when
             the page is left. wire:ignore keeps what was printed at load through the redraws. --}}
        <div hidden wire:ignore
             x-data="{
                 tokens: {{ \Illuminate\Support\Js::from($tokens) }},
                 printed: {{ \Illuminate\Support\Js::from($printed) }},
                 drop() { document.getElementById('wl-preview')?.remove() },
                 paint(key) {
                     this.drop();
                     if (key === this.printed || ! Object.hasOwn(this.tokens, key)) return;
                     const sheet = document.createElement('style');
                     sheet.id = 'wl-preview';
                     sheet.textContent = ':root{' + Object.entries(this.tokens[key]).map(([name, value]) => '--' + name + ':' + value + ';').join('') + '}';
                     document.head.appendChild(sheet);
                 },
                 destroy() { this.drop() },
             }"
             x-effect="paint($wire.form.color)"></div>

        <x-bs-admin::settings-group key="console" id="wl-g-console" :title="__('admin.whitelabel.g.console')" :count="$showsBuiltBy ? 3 : 2" :bad="$errorCount"
                                    :first="true" class="flex flex-col gap-4">
            <div role="radiogroup" aria-labelledby="wl-color-l" aria-describedby="wl-color-d" class="flex min-w-0 flex-col gap-2">
                <span id="wl-color-l" class="{{ $label }}">{{ __('admin.whitelabel.f.color') }}</span>
                <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,10.625rem),1fr))] gap-2">
                    @foreach ($choices as $key => $sample)
                        <label wire:key="wl-color-{{ $key }}"
                               class="group flex min-h-hit min-w-0 cursor-pointer items-center gap-2.5 rounded-md border border-border-input bg-surface px-3 py-2.5 hover:border-primary-text has-[:checked]:border-primary-text has-[:checked]:bg-[color-mix(in_srgb,var(--color-primary-base)_6%,var(--color-surface))] has-[:checked]:shadow-[0_0_0_1px_var(--color-primary-text)] has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary-text">
                            <input type="radio" name="wl-color" value="{{ $key }}" wire:model.live="form.color" class="sr-only" @checked(($form['color'] ?? null) === $key)
                                   aria-invalid="{{ $errors->has('form.color') ? 'true' : 'false' }}">
                            <span class="hidden shrink-0 text-primary-text group-has-[:checked]:inline-flex"><x-bs-admin::icon name="ri-checkbox-circle-fill" :class="$glyph" /></span>
                            <span class="inline-flex shrink-0 text-text-muted group-has-[:checked]:hidden"><x-bs-admin::icon name="ri-checkbox-blank-circle" :class="$glyph" /></span>
                            <span class="size-[1.375rem] shrink-0 rounded border border-border-input" style="background: {{ $sample }};" aria-hidden="true"></span>
                            <span class="min-w-0 text-[calc(0.875rem+var(--user-text-boost))] font-semibold text-text-strong [overflow-wrap:anywhere]">{{ __('admin.whitelabel.color.'.$key) }}</span>
                        </label>
                    @endforeach
                </div>
                <span id="wl-color-d" class="text-caption leading-relaxed text-text-muted">{{ __('admin.whitelabel.hint.color') }}</span>
                @error('form.color')<x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>@enderror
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
