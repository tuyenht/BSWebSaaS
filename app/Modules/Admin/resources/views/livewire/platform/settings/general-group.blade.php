{{-- One group of the platform's «Thông tin» ($group, its fields in $rows): the markup of «Thông tin chung». --}}
<x-bs-admin::settings-group :key="$group" :id="'si-g-'.$group" :title="__('admin.sysinfo.g.'.$group)" :count="count($rows[$group])" :bad="$groupErrors[$group] ?? 0"
                            :first="$first" class="grid items-start gap-x-5 gap-y-4 @min-[45rem]/gs:grid-cols-2">
    @if ($group === 'support')
        <p class="col-span-full flex items-start gap-2 rounded-md border border-info-text/30 bg-info-soft px-3 py-2.5 text-caption leading-relaxed text-info-text" role="note">
            <x-bs-admin::icon name="ri-information" class="mt-px size-ic-sm shrink-0" />
            <span class="min-w-0">{{ __('admin.sysinfo.support_note') }}</span>
        </p>
    @endif
    @foreach ($rows[$group] as $key)
        @php
            $bag = 'form.'.$key;
            $fid = 'si-'.$key;
            $hint = $hints[$key] ?? null;
            $infoId = $fid.'-info';
            $errId = $fid.'-err';
            $bad = $errors->has($bag);
            $describedBy = trim(($bad ? $errId : '').' '.($hint !== null ? $infoId : ''));
        @endphp
        <div @class(['flex min-w-0 flex-col gap-1.5', 'max-md:gap-3.5' => $hint !== null]) wire:key="si-f-{{ $key }}">
            <span class="flex min-h-control flex-wrap items-center gap-x-[7px] max-md:min-h-7 gap-y-1 text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong">
                <label for="{{ $fid }}" class="cursor-pointer">{{ __('admin.sysinfo.f.'.$key) }}</label>
                @if ($hint !== null)
                    <button type="button" class="hit-area inline-flex size-control shrink-0 items-center justify-center rounded-md text-text-muted hover:text-primary-text aria-expanded:text-primary-text max-md:size-7"
                            x-on:click="info = info === '{{ $infoId }}' ? null : '{{ $infoId }}'" x-bind:aria-expanded="info === '{{ $infoId }}' ? 'true' : 'false'"
                            aria-controls="{{ $infoId }}" aria-label="{{ __('admin.gs.info_aria') }}">
                        <x-bs-admin::icon name="ri-information" class="size-ic-sm" />
                    </button>
                @endif
            </span>
            @if ($hint !== null)
                <div id="{{ $infoId }}" role="note" x-show="info === '{{ $infoId }}'" x-cloak
                     class="rounded-lg border border-border bg-surface px-3 py-2.5 text-caption leading-relaxed text-text [overflow-wrap:break-word]">{{ $hint }}</div>
            @endif

            @if ($key === 'root_domain')
                <input id="{{ $fid }}" type="text" value="{{ $rootDomain }}" readonly aria-describedby="{{ $infoId }}"
                       class="field w-full min-w-0 rounded-md border border-border-input bg-surface px-2.5 text-text placeholder:text-placeholder {{ $readOnly }}">
            @else
                <input id="{{ $fid }}" type="{{ $types[$key] ?? 'text' }}" wire:model.live.blur="{{ $bag }}" maxlength="{{ \App\Modules\Admin\Support\PlatformBrandSettings::MAX[$key] }}" autocomplete="off"
                       aria-invalid="{{ $bad ? 'true' : 'false' }}" @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
                       class="field w-full min-w-0 rounded-md border bg-surface px-2.5 text-text placeholder:text-placeholder {{ $bad ? 'border-danger-text' : 'border-border-input' }}">
            @endif

            @error($bag)
                <span id="{{ $errId }}" data-ferr class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                    <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $message }}</span>
                </span>
            @enderror
        </div>
    @endforeach
</x-bs-admin::settings-group>
