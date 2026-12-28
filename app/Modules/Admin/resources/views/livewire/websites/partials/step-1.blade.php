{{-- Step 1: what the website is for. --}}
@php
    $addressBad = $errors->first('address') ?: ($addressError ?? '');
    $nameBad = $errors->first('name');
@endphp
<div class="{{ $card }}">
    <div class="{{ $body }}">
        <h2 class="{{ $h2 }}" tabindex="-1" data-nw-focus>{{ __('admin.nw.details_title') }}</h2>
        <div class="grid grid-cols-1 items-start gap-x-4 gap-y-3.5 @min-[43.75rem]/nw:grid-cols-2">
            <div class="min-w-0">
                {{-- a website that is there already keeps its name: no field for it, but while the address is only the one this name suggests --}}
                @if ($website !== '' && $addressTyped)
                    <span class="{{ $lab }}">{{ __('admin.nw.name') }}</span>
                    <p class="m-0 text-body font-semibold text-text-strong [overflow-wrap:anywhere]" data-nw-kept>{{ $website }}</p>
                @else
                    <x-bs-admin::input id="nw-name" :label="__('admin.nw.name')" wire:model.live.debounce.500ms="name" maxlength="{{ \App\Modules\Admin\Livewire\Websites\Create::NAME_MAX }}"
                        :placeholder="__('admin.nw.name_ph')" autocomplete="off" aria-describedby="nw-name-h" required />
                @endif
                <p class="{{ $hint }} mt-1 [overflow-wrap:anywhere]" id="nw-name-h">{{ $website !== '' ? __('admin.nw.name_kept', ['name' => $website]) : __('admin.nw.name_hint') }}</p>
            </div>
            <div class="min-w-0">
                <label class="{{ $lab }}" for="nw-industry">{{ __('admin.nw.industry') }}</label>
                <select id="nw-industry" wire:model.live="industry" aria-describedby="nw-industry-h" class="field block w-full rounded border border-border-input bg-surface px-3 text-text focus:border-primary-text">
                    @foreach (array_keys(\App\Modules\Admin\Support\Sites\NewWebsitePlans::INDUSTRIES) as $key)
                        <option value="{{ $key }}">{{ __('admin.nw.ind.'.$key) }}</option>
                    @endforeach
                </select>
                <p class="{{ $hint }} mt-1" id="nw-industry-h">{{ __('admin.nw.industry_hint') }}</p>
            </div>
            @if ($website === '')
                <div class="min-w-0">
                    <label class="{{ $lab }}" for="nw-look">{{ __('admin.nw.look') }}</label>
                    <select id="nw-look" wire:model.live="lookFrom" aria-describedby="nw-look-h" class="field block w-full rounded border border-border-input bg-surface px-3 text-text focus:border-primary-text">
                        <option value="">{{ __('admin.nw.look_new') }}</option>
                        @foreach ($looks as $look)
                            <option value="{{ $look['ulid'] }}" wire:key="nw-look-{{ $look['ulid'] }}">{{ __('admin.nw.look_same', ['name' => $look['name']]) }}</option>
                        @endforeach
                    </select>
                    <p class="{{ $hint }} mt-1" id="nw-look-h">{{ __('admin.nw.look_hint') }}</p>
                </div>
            @endif
            <fieldset class="m-0 min-w-0 border-0 p-0" aria-describedby="nw-domain-h">
                <legend class="{{ $lab }} p-0">{{ __('admin.nw.domain') }}</legend>
                <div class="inline-flex max-w-full flex-wrap overflow-hidden rounded border border-border-input">
                    @foreach (['later', 'now'] as $when)
                        <label class="{{ $seg }}"><input type="radio" name="nw-domain" value="{{ $when }}" wire:model.live="domain" class="sr-only">{{ __('admin.nw.domain_'.$when) }}</label>
                    @endforeach
                </div>
                <p class="{{ $hint }} mt-1" id="nw-domain-h">{{ __('admin.nw.domain_hint_'.$domain) }}</p>
            </fieldset>
            <div class="min-w-0">
                <label class="{{ $lab }}" for="nw-address">{{ __('admin.nw.address') }}</label>
                <div class="flex min-w-0 items-stretch">
                    <input id="nw-address" type="text" wire:model.live.debounce.500ms="address" maxlength="{{ \App\Modules\Admin\Support\Sites\SiteWizard::SUB_MAX }}" required
                        autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="nw-address-base nw-address-s{{ $addressNote !== null ? ' nw-address-n' : '' }} nw-address-h" @if ($addressBad !== '') aria-invalid="true" @endif
                        class="field min-w-0 flex-1 rounded-s border border-border-input bg-surface px-3 text-text focus:border-primary-text aria-invalid:border-danger-text">
                    <span id="nw-address-base" class="flex min-w-0 items-center rounded-e border border-s-0 border-border-input bg-surface-muted px-2.5 text-small text-text-muted [overflow-wrap:anywhere]">.{{ $base }}</span>
                </div>
                <x-bs-admin::sr-live>{{ $addressBad !== '' ? $addressBad : ($address !== '' ? __('admin.nw.address_ok') : '') }}</x-bs-admin::sr-live>
                <div id="nw-address-s" class="mt-1">
                    @if ($addressBad !== '')
                        <x-bs-admin::field-error role="presentation">{{ $addressBad }}</x-bs-admin::field-error>
                    @elseif ($address !== '')
                        <p class="m-0 flex items-start gap-1.5 text-small text-success-text"><x-bs-admin::icon name="ri-check" class="mt-0.5 size-4 shrink-0" /><span>{{ __('admin.nw.address_ok') }}</span></p>
                    @endif
                </div>
                @if ($addressNote !== null)
                    <p class="m-0 mt-1 flex items-start gap-1.5 text-small text-warning-text" id="nw-address-n" data-nw-address-note><x-bs-admin::icon name="ri-information" class="mt-0.5 size-4 shrink-0" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ $addressNote }}</span></p>
                @endif
                <p class="{{ $hint }} mt-1" id="nw-address-h">{{ __('admin.nw.address_hint') }}</p>
            </div>
        </div>
    </div>
</div>
