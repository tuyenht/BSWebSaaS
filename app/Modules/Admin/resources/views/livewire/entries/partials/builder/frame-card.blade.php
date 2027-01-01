{{-- «Khung trang» (board 27): what stands around this page's content. Six picture choices, each part on its
     own under «Tự chỉnh từng phần», the short names of the contents bar, and what a visitor would not get
     with the page's blocks as they are. The same value as the select of «Thuộc tính trang»; one for every
     language, so in another language it is shown and not changed (the names are this language's own). The
     header's and the footer's content is edited on one screen only, opened in a new tab. A press goes to
     the server, which judges it (EditsPageFrame). Takes $frameCard, $sharedLock and $sharedWhy. --}}
@use('Illuminate\Support\Js')
<section class="pb-card" aria-labelledby="pb-around-h" x-data="{ more: false }" data-frame-card>
    <h2 class="pb-card__h" id="pb-around-h">
        <x-bs-admin::icon name="ri-layout-top-2" class="size-[calc(1rem+var(--user-text-boost)*0.5)] shrink-0 text-primary-text" />{{ __('entries.fr.title') }}
        @if ($frameCard['custom']) <span class="pb-around__tag">{{ __('entries.fr.custom') }}</span> @endif
    </h2>
    <p class="pb-card__x">{{ __('entries.fr.only_this') }}</p>
    @if ($sharedLock) <p class="pb-card__x" id="pb-around-lock">{{ $sharedWhy }}</p> @endif
    <div class="pb-around__grid" role="group" aria-labelledby="pb-around-h">
        @foreach ($frameCard['choices'] as $choice)
            <button type="button" class="pb-around__c" wire:key="pb-around-{{ $choice['value'] }}" data-frame-pick="{{ $choice['value'] }}"
                    aria-pressed="{{ $frameCard['value'] === $choice['value'] ? 'true' : 'false' }}" @disabled($choice['off'] || $sharedLock) @if ($sharedLock) aria-describedby="pb-around-lock" @endif
                    x-on:click="$wire.pageFramePick === {{ Js::from($choice['value']) }} || $wire.pickPageFrame({{ Js::from($choice['value']) }})">
                @include('admin::livewire.entries.partials.builder.frame-pic', ['name' => $choice['value']])
                <b>{{ $choice['label'] }}</b>
                <span>{{ $choice['caption'] }}</span>
            </button>
        @endforeach
    </div>
    @foreach ($frameCard['warnings'] as $warning)
        <x-bs-admin::alert color="warning" icon="ri-error-warning" role="status" class="mt-2.5" wire:key="pb-around-w-{{ md5($warning) }}">{{ $warning }}</x-bs-admin::alert>
    @endforeach
    @error('pageFrame') <x-bs-admin::field-error id="pb-around-e">{{ $message }}</x-bs-admin::field-error> @enderror
    <button type="button" class="pb-ib pb-around__more" x-on:click="more = ! more" aria-expanded="false" x-bind:aria-expanded="more ? 'true' : 'false'" aria-controls="pb-around-parts">
        <span>{{ __('entries.fr.more') }}</span>
        <span class="inline-flex" x-bind:class="more && 'rotate-180'"><x-bs-admin::icon name="ri-arrow-down-s" class="size-5" /></span>
    </button>
    <div id="pb-around-parts" class="pb-around__rows" x-show="more" x-cloak>
        @foreach ($frameCard['parts'] as $part)
            {{-- the select follows the form's frame: «Hoàn tác» and a refused pick change it too --}}
            <label class="flex flex-col gap-1.5 text-small font-semibold text-text" wire:key="pb-around-part-{{ $part['part'] }}" x-data="{ part: {{ Js::from($part['part']) }}, now() { const v = this.$wire.pageFrame[this.part]; return typeof v === 'boolean' ? String(Number(v)) : v; } }">
                <span>{{ $part['label'] }}</span>
                <select class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text" data-frame-part="{{ $part['part'] }}" @disabled($sharedLock) @if ($sharedLock) aria-describedby="pb-around-lock" @endif
                        x-effect="$el.value = now()" x-on:input.stop x-on:change.stop="$wire.setPageFrame(part, $el.value).finally(() => { $el.value = now(); })">
                    @foreach ($part['options'] as $value => $name)
                        <option value="{{ $value }}" @selected((string) $value === $part['value'])>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach
    </div>
    @if ($frameCard['contents'] !== [])
        <div class="pb-around__rows" role="group" aria-labelledby="pb-around-names" data-frame-contents>
            <span id="pb-around-names" class="text-small font-semibold text-text">{{ __('entries.fr.names') }}</span>
            @foreach ($frameCard['contents'] as $entry)
                <div class="flex gap-1.5" wire:key="pb-around-n-{{ $entry['id'] }}-{{ $entry['index'] }}">
                    <input type="text" wire:model="blocks.{{ $entry['index'] }}.props.nav_label" maxlength="{{ \App\Modules\Theme\Components\StyleProps::NAV_LABEL_MAX }}" autocomplete="off"
                           placeholder="{{ mb_substr($entry['name'], 0, \App\Modules\Theme\Components\StyleProps::NAV_LABEL_MAX) }}" aria-label="{{ __('entries.fr.name_for', ['name' => $entry['name']]) }}"
                           class="field min-w-0 flex-1 rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text">
                    @php($hideWord = __($entry['hidden'] ? 'entries.fr.show' : 'entries.fr.hide', ['name' => $entry['name']]))
                    <button type="button" class="pb-ib pb-ib--sq shrink-0" wire:click="toggleContentsEntry({{ $entry['index'] }}, {{ Js::from($entry['id']) }})" title="{{ $hideWord }}" aria-label="{{ $hideWord }}">
                        <x-bs-admin::icon :name="$entry['hidden'] ? 'ri-eye-off' : 'ri-eye'" class="size-5" />
                    </button>
                </div>
            @endforeach
        </div>
    @endif
    @if ($frameCard['chrome'] !== null)
        <a href="{{ $frameCard['chrome'] }}" target="_blank" rel="noopener" class="pb-around__link">
            <x-bs-admin::icon name="ri-external-link" class="size-4 shrink-0" /><span>{{ __('entries.fr.chrome') }}<span class="sr-only"> {{ __('entries.pb.new_tab') }}</span></span>
        </a>
    @endif
</section>
