{{--
    One branch of «Đầu trang & chân trang»: its row, and under it its fields while the row is open
    (Alpine `open`, on the page). Given: $id, $i, $b (the row's fields), $loop, and the page's classes.
--}}
@php
    $title = (string) ($b['title'][$locale] ?? '');
    $base = \App\Modules\Admin\Support\Settings\SiteChromeDraft::current($b['title'], $locale, $defaultLocale);
    $shown = trim($title) !== '' ? trim($title) : ($base !== '' ? __('admin.chrome.br_untranslated', ['name' => $base, 'lang' => $nameOf($locale)]) : __('admin.chrome.br_unnamed'));
    $where = trim((string) ($b['address'][$locale] ?? '')) !== '' ? trim($b['address'][$locale]) : trim((string) ($b['locality'][$locale] ?? ''));
    $sub = implode(' · ', array_filter([$where, trim($b['area_m2']) !== '' ? trim($b['area_m2']).' m²' : '']));
    $bad = count(array_filter($errors->keys(), static fn (string $key): bool => $key === "branches.$id" || str_starts_with($key, "branches.$id.")));
    // a refusal about something the form does not draw is said on the row
    $drawn = array_map(static fn (string $field): string => "branches.$id.$field", [...\App\Modules\Admin\Support\Settings\SiteChromeDraft::BRANCH_TEXTS, ...\App\Modules\Admin\Support\Settings\SiteChromeDraft::BRANCH_VALUES, 'image_media_id']);
    $others = array_diff(array_filter($errors->keys(), static fn (string $key): bool => $key === "branches.$id" || str_starts_with($key, "branches.$id.")), $drawn);
    $picture = ($images[$id] ?? '') !== '';
    $queryLen = mb_strlen($b['map_query']);
    $code = ['dir' => 'ltr', 'spellcheck' => 'false', 'autocapitalize' => 'off'];
@endphp
<div wire:key="ch-{{ $id }}" data-ch-row="{{ $id }}">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5" x-bind:class="open === '{{ $id }}' && 'bg-primary-soft'">
        <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-surface-hover text-caption font-bold text-text-strong" aria-hidden="true">{{ $i + 1 }}</span>
        <div class="flex min-w-0 flex-[1_1_13.75rem] flex-col gap-0.5"><b class="text-text-strong [overflow-wrap:anywhere]">{{ $shown }}</b><span class="text-small text-text-muted [overflow-wrap:anywhere]">{{ $sub !== '' ? $sub : __('admin.chrome.br_no_address') }}</span></div>
        <div class="flex flex-wrap gap-1.5">
            @if ($i < \App\Modules\Theme\Chrome\StorefrontChrome::MAX_FACTORIES)<x-bs-admin::badge color="success" soft>{{ __('admin.chrome.br_in_footer') }}</x-bs-admin::badge>@else<x-bs-admin::badge color="info" soft>{{ __('admin.chrome.br_not_in_footer') }}</x-bs-admin::badge>@endif
            @if ($b['approximate'])<x-bs-admin::badge color="warning" soft>{{ __('admin.chrome.br_approx') }}</x-bs-admin::badge>@endif
            @if ($bad > 0)<x-bs-admin::badge color="danger" soft><x-bs-admin::icon name="ri-error-warning" class="size-3.5" />{{ __('admin.chrome.br_errors', ['n' => $bad]) }}</x-bs-admin::badge>@endif
        </div>
        <div class="flex gap-2">
            <button type="button" class="{{ $act }}" wire:click="move('branches', '{{ $id }}', -1)" @disabled($i === 0) title="{{ __('admin.chrome.up') }}" aria-label="{{ __('admin.chrome.up_aria', ['name' => $shown]) }}"><x-bs-admin::icon name="ri-arrow-up" class="size-5" /></button>
            <button type="button" class="{{ $act }}" wire:click="move('branches', '{{ $id }}', 1)" @disabled($loop->last) title="{{ __('admin.chrome.down') }}" aria-label="{{ __('admin.chrome.down_aria', ['name' => $shown]) }}"><x-bs-admin::icon name="ri-arrow-down" class="size-5" /></button>
            <button type="button" class="{{ $act }}" x-on:click="open = open === '{{ $id }}' ? '' : '{{ $id }}'" x-bind:aria-expanded="open === '{{ $id }}' ? 'true' : 'false'" aria-expanded="false" aria-controls="ch-{{ $id }}-ed" title="{{ __('admin.chrome.edit') }}" aria-label="{{ __('admin.chrome.edit_aria', ['name' => $shown]) }}"><span x-show="open !== '{{ $id }}'"><x-bs-admin::icon name="ri-pencil" class="size-5" /></span><span x-show="open === '{{ $id }}'" x-cloak><x-bs-admin::icon name="ri-arrow-up-s" class="size-5" /></span></button>
            <button type="button" class="{{ $act }} text-danger-text" wire:click="remove('branches', '{{ $id }}')" title="{{ __('admin.chrome.delete') }}" aria-label="{{ __('admin.chrome.remove_aria', ['name' => $shown]) }}"><x-bs-admin::icon name="ri-delete-bin" class="size-5" /></button>
        </div>
        @if ($others !== [])<x-bs-admin::field-error class="w-full">{{ $errors->first(reset($others)) }}</x-bs-admin::field-error>@endif
    </div>
    <div id="ch-{{ $id }}-ed" x-show="open === '{{ $id }}'" x-cloak class="flex flex-col gap-3 border-t border-border px-3 pb-4 pt-3.5">
        <div class="{{ $two }}">
            @foreach (['title' => 'h', 'full_name' => 'h', 'locality' => '', 'name' => ''] as $field => $hinted)
                @php $err = $errors->first("branches.$id.$field"); @endphp
                <div>
                    <label class="{{ $lab }}" for="ch-{{ $id }}-{{ $field }}"><span>{{ __('admin.chrome.br.'.$field) }}</span>@if ($field === 'title')<span class="text-danger-text" aria-hidden="true">*</span>@endif</label>
                    <input id="ch-{{ $id }}-{{ $field }}" type="text" class="field {{ $input }}" wire:key="ch-{{ $id }}-{{ $field }}-{{ $locale }}" wire:model.live.blur="branches.{{ $id }}.{{ $field }}.{{ $locale }}" @if ($field === 'title') aria-required="true" @endif placeholder="{{ __('admin.chrome.br_ph.'.$field) }}" @if ($err !== '') aria-invalid="true" @endif @if ($err !== '' || $hinted !== '') aria-describedby="ch-{{ $id }}-{{ $field }}-d" @endif>
                    @if ($err !== '')<x-bs-admin::field-error id="ch-{{ $id }}-{{ $field }}-d" class="mt-1">{{ $err }}</x-bs-admin::field-error>@elseif ($hinted !== '')<p id="ch-{{ $id }}-{{ $field }}-d" class="{{ $hint }}">{{ __('admin.chrome.br_hint.'.$field) }}</p>@endif
                </div>
            @endforeach
        </div>
        @php $err = $errors->first("branches.$id.address"); @endphp
        <div>
            <label class="{{ $lab }}" for="ch-{{ $id }}-address">{{ __('admin.chrome.br.address') }}</label>
            <input id="ch-{{ $id }}-address" type="text" class="field {{ $input }}" wire:key="ch-{{ $id }}-address-{{ $locale }}" wire:model.live.blur="branches.{{ $id }}.address.{{ $locale }}" placeholder="{{ __('admin.chrome.br_ph.address') }}" @if ($err !== '') aria-invalid="true" aria-describedby="ch-{{ $id }}-address-d" @endif>
            @if ($err !== '')<x-bs-admin::field-error id="ch-{{ $id }}-address-d" class="mt-1">{{ $err }}</x-bs-admin::field-error>@endif
        </div>
        <div class="{{ $three }}">
            @foreach (['area_m2' => ['2000', ['inputmode' => 'numeric']], 'phone' => ['0243 000 000', ['inputmode' => 'tel', 'dir' => 'ltr']]] as $field => [$ph, $extra])
                @php $err = $errors->first("branches.$id.$field"); @endphp
                <div>
                    <label class="{{ $lab }}" for="ch-{{ $id }}-{{ $field }}">{{ __('admin.chrome.br.'.$field) }}</label>
                    <input id="ch-{{ $id }}-{{ $field }}" type="text" class="field {{ $input }}" wire:model.live.blur="branches.{{ $id }}.{{ $field }}" placeholder="{{ $ph }}" @foreach ($extra as $a => $v) {{ $a }}="{{ $v }}" @endforeach @if ($err !== '') aria-invalid="true" @endif aria-describedby="ch-{{ $id }}-{{ $field }}-d">
                    @if ($err !== '')<x-bs-admin::field-error id="ch-{{ $id }}-{{ $field }}-d" class="mt-1">{{ $err }}</x-bs-admin::field-error>@else<p id="ch-{{ $id }}-{{ $field }}-d" class="{{ $hint }}">{{ __('admin.chrome.br_hint.'.$field) }}</p>@endif
                </div>
            @endforeach
            @php $err = $errors->first("branches.$id.image_media_id"); @endphp
            <div>
                <span class="{{ $lab }}">{{ __('admin.chrome.br.image') }}</span>
                @if ($canPick)
                    <x-bs-admin::button variant="outline" color="neutral" class="w-full justify-start" wire:click="chooseImage('{{ $id }}')" wire:loading.attr="disabled" wire:target="chooseImage('{{ $id }}')" :aria-invalid="$err !== '' ? 'true' : null"><x-bs-admin::icon :name="$picture ? 'ri-image' : 'ri-image-add'" :class="$glyph" /><span>{{ __($picture ? 'admin.chrome.br_image_change' : 'admin.chrome.br_image_choose') }}</span></x-bs-admin::button>
                @else
                    <p class="m-0">{{ __($picture ? 'admin.chrome.br_image_set' : 'admin.chrome.br_image_none') }}</p>
                @endif
                @if ($err !== '')<x-bs-admin::field-error class="mt-1">{{ $err }}</x-bs-admin::field-error>@elseif ($canPick)<p class="{{ $hint }}">{{ __('admin.chrome.br_hint.image') }}</p>@endif
            </div>
        </div>
        <div class="flex flex-col gap-3 rounded-md border border-border p-3">
            <b class="text-text-strong">{{ __('admin.chrome.br_map') }}</b>
            <div class="{{ $two }}">
                @foreach ([
                    'map_url' => ['https://maps.app.goo.gl/…', ['inputmode' => 'url'] + $code],
                    'map_query' => [__('admin.chrome.br_ph.map_query'), []],
                    'lat' => ['21.1234567', ['inputmode' => 'text', 'dir' => 'ltr']],
                    'lng' => ['105.4567890', ['inputmode' => 'text', 'dir' => 'ltr']],
                ] as $field => [$ph, $extra])
                    @php $err = $errors->first("branches.$id.$field"); @endphp
                    <div>
                        <label class="{{ $lab }}" for="ch-{{ $id }}-{{ $field }}"><span>{{ __('admin.chrome.br.'.$field) }}</span>@if ($field === 'map_query')<span class="ms-auto text-caption font-normal tabular-nums {{ $queryLen > \App\Modules\Admin\Support\Settings\BranchList::MAX_MAP_QUERY ? 'text-danger-text' : 'text-text-muted' }}">{{ $queryLen }}/{{ \App\Modules\Admin\Support\Settings\BranchList::MAX_MAP_QUERY }}</span>@endif</label>
                        <input id="ch-{{ $id }}-{{ $field }}" type="text" class="field {{ $input }}" wire:model.live.blur="branches.{{ $id }}.{{ $field }}" placeholder="{{ $ph }}" @foreach ($extra as $a => $v) {{ $a }}="{{ $v }}" @endforeach @if ($err !== '') aria-invalid="true" @endif aria-describedby="ch-{{ $id }}-{{ $field }}-d">
                        @if ($err !== '')<x-bs-admin::field-error id="ch-{{ $id }}-{{ $field }}-d" class="mt-1">{{ $err }}</x-bs-admin::field-error>@else<p id="ch-{{ $id }}-{{ $field }}-d" class="{{ $hint }}">{{ __('admin.chrome.br_hint.'.$field) }}@if ($field === 'map_url' && $mapHosts !== '') {{ __('admin.chrome.br_hint.map_url_hosts', ['hosts' => $mapHosts]) }}@endif</p>@endif
                    </div>
                @endforeach
            </div>
            <label class="flex min-h-control cursor-pointer items-start gap-2.5 py-1.5"><input type="checkbox" class="tick-box mt-0.5" wire:model.live="branches.{{ $id }}.approximate"><span><b class="text-text-strong">{{ __('admin.chrome.br_approx') }}</b><span class="block text-small text-text-muted">{{ __('admin.chrome.br_hint.approximate') }}</span></span></label>
            @if ($b['approximate'])
                <div class="{{ $preview }} ms-7 flex items-start gap-1.5"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-4 shrink-0 text-warning-text" /><span>{{ __('storefront.branch_approx', [], $locale) }}</span></div>
            @endif
        </div>
    </div>
</div>
