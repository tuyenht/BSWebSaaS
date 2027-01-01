{{--
    One place of «Địa điểm & chi nhánh»: its row, and under it its fields while it is the open one.
    Given: $id, $i, $b (the row's fields), $loop, $sameAsOffice, and the page's classes.
--}}
@php
    use App\Modules\Admin\Support\LangName;
    use App\Modules\Admin\Support\Settings\BranchList;
    use App\Modules\Admin\Support\Settings\PlaceDraft;
    use App\Modules\Admin\Support\Settings\SiteChromeDraft;

    $isOpen = $open === $id;
    $twice = $sameAsOffice($b);
    $own = static fn (string $field): string => trim((string) ($b[$field][$locale] ?? ''));
    $base = SiteChromeDraft::current($b['title'], $locale, $defaultLocale);
    $shown = $own('title') !== '' ? $own('title') : ($base !== '' ? __('admin.places.untranslated', ['name' => $base, 'lang' => LangName::short($locale)]) : __('admin.places.unnamed'));
    // as visitors of this language read it: its own words, else the main language's
    $where = SiteChromeDraft::current($b['address'], $locale, $defaultLocale) ?: SiteChromeDraft::current($b['locality'], $locale, $defaultLocale);
    $sub = implode(' · ', array_filter([$where, trim($b['area_m2']) !== '' ? trim($b['area_m2']).' m²' : ''], static fn (string $part): bool => $part !== ''));
    $mine = array_filter($errors->keys(), static fn (string $key): bool => $key === "places.$id" || str_starts_with($key, "places.$id."));
    // a refusal about something the form does not draw is said on the row
    $drawn = array_map(static fn (string $field): string => "places.$id.$field", [...PlaceDraft::TEXTS, ...PlaceDraft::VALUES, 'image_media_id']);
    $others = array_diff($mine, $drawn);
    $find = implode(' ', array_filter(array_merge(...array_map(static fn (string $field): array => array_values($b[$field]), ['title', 'full_name', 'address', 'locality']))));
@endphp
{{-- The words of the search sit inside the element x-show is on: a redraw leaves that one's attributes as they were. --}}
<div wire:key="pl-{{ $id }}" x-show="hit($el.firstElementChild)">
    <div data-find="{{ $find }}" @class(['flex flex-wrap items-start gap-x-3 gap-y-2 px-3 py-2.5', 'bg-primary-soft' => $isOpen])>
        <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-surface-hover text-caption font-bold text-text-strong" aria-hidden="true">{{ $i + 1 }}</span>
        <div class="flex min-w-0 flex-[1_1_calc(100%-3.75rem)] flex-col gap-0.5 @min-[34rem]/pl:flex-1">
            <b class="text-text-strong [overflow-wrap:anywhere]">{{ $shown }}</b>
            <span class="text-small text-text-muted [overflow-wrap:anywhere]">{{ $sub !== '' ? $sub : __('admin.places.no_address') }}</span>
            @if ($b['approximate'] || $twice || $mine !== [])
                {{-- each on the card's own ground: their ink is too faint on the tint of the open row --}}
                <div class="mt-1 flex flex-wrap gap-1.5">
                    @if ($b['approximate'])<span class="inline-flex rounded bg-surface"><x-bs-admin::badge color="warning" soft>{{ __('admin.places.approx') }}</x-bs-admin::badge></span>@endif
                    @if ($twice)<span class="inline-flex rounded bg-surface"><x-bs-admin::badge color="warning" soft><x-bs-admin::icon name="ri-file-copy-2" class="size-3.5" />{{ __('admin.places.same_office') }}</x-bs-admin::badge></span>@endif
                    @if ($mine !== [])<span class="inline-flex rounded bg-surface"><x-bs-admin::badge color="danger" soft><x-bs-admin::icon name="ri-error-warning" class="size-3.5" />{{ __('admin.places.errors', ['count' => count($mine)]) }}</x-bs-admin::badge></span>@endif
                </div>
            @endif
        </div>
        <div class="flex w-full justify-end gap-1.5 @min-[34rem]/pl:w-auto">
            <button type="button" id="pl-{{ $id }}-up" class="{{ $act }} text-text" wire:click="move('{{ $id }}', -1)" @disabled($i === 0) title="{{ __('admin.places.up') }}" aria-label="{{ __('admin.places.up_aria', ['name' => $shown]) }}"><x-bs-admin::icon name="ri-arrow-up" class="size-5" /></button>
            <button type="button" id="pl-{{ $id }}-down" class="{{ $act }} text-text" wire:click="move('{{ $id }}', 1)" @disabled($loop->last) title="{{ __('admin.places.down') }}" aria-label="{{ __('admin.places.down_aria', ['name' => $shown]) }}"><x-bs-admin::icon name="ri-arrow-down" class="size-5" /></button>
            <button type="button" id="pl-{{ $id }}-edit" class="{{ $act }} text-text" wire:click="toggle('{{ $id }}')" aria-expanded="{{ $isOpen ? 'true' : 'false' }}" @if ($isOpen) aria-controls="pl-{{ $id }}-ed" @endif title="{{ __($isOpen ? 'admin.places.fold' : 'admin.places.edit') }}" aria-label="{{ __($isOpen ? 'admin.places.fold_aria' : 'admin.places.edit_aria', ['name' => $shown]) }}"><x-bs-admin::icon :name="$isOpen ? 'ri-arrow-up-s' : 'ri-pencil'" class="size-5" /></button>
            <button type="button" class="{{ $act }} text-danger-text" wire:click="remove('{{ $id }}')" title="{{ __('admin.places.delete') }}" aria-label="{{ __('admin.places.delete_aria', ['name' => $shown]) }}"><x-bs-admin::icon name="ri-delete-bin" class="size-5" /></button>
        </div>
        @if ($others !== [])<x-bs-admin::field-error class="w-full">{{ $errors->first(reset($others)) }}</x-bs-admin::field-error>@endif
    </div>
    @if ($isOpen)
        @php
            $picture = ($images[$id] ?? '') !== '';
            $queryLen = mb_strlen($b['map_query']);
            $geo = $byHand === $id || trim($b['lat']) !== '' || trim($b['lng']) !== '' || $errors->has("places.$id.lat") || $errors->has("places.$id.lng");
            $code = ['dir' => 'ltr', 'spellcheck' => 'false', 'autocapitalize' => 'off'];
            // field => [the hint under it, the example in it, more attributes]
            $words = ['title' => true, 'full_name' => true, 'locality' => false, 'name' => false, 'address' => false];
            $shared = ['phone' => [$sitePhone, ['inputmode' => 'tel']], 'area_m2' => [__('admin.places.ph.area_m2'), ['inputmode' => 'numeric']]];
            $onMap = ['map_url' => ['https://maps.app.goo.gl/…', ['inputmode' => 'url'] + $code], 'map_query' => [__('admin.places.ph.map_query'), []]]
                + ($geo ? ['lat' => [__('admin.places.ph.lat'), ['inputmode' => 'text', 'dir' => 'ltr']], 'lng' => [__('admin.places.ph.lng'), ['inputmode' => 'text', 'dir' => 'ltr']]] : []);
        @endphp
        <div id="pl-{{ $id }}-ed" class="flex flex-col gap-3 border-t border-border px-3 pb-4 pt-3.5">
            {{-- The reminder comes when the address field is left: said to a screen reader too, which has gone on by then. --}}
            <p role="status" class="sr-only">{{ $twice ? __('admin.places.same_office') : '' }}</p>
            @if ($twice)
                {{-- A reminder, not an error: two places can share an address, so it does not stop a save and goes by itself once the address differs. --}}
                <div wire:key="pl-{{ $id }}-twice" role="note" class="flex flex-wrap items-center gap-x-3 gap-y-0.5 rounded-md border border-s-4 border-warning-text/45 bg-warning-soft px-3 py-1.5 text-text-strong">
                    <x-bs-admin::icon name="ri-file-copy-2" class="size-5 shrink-0 text-warning-text" />
                    <span class="min-w-0 flex-[1_1_15rem] py-1.5 [overflow-wrap:anywhere]">{{ __('admin.places.same_office_note') }}</span>
                    <button type="button" class="inline-flex min-h-control cursor-pointer items-center font-semibold text-primary-text underline underline-offset-2 any-pointer-coarse:min-h-hit" wire:click="remove('{{ $id }}')" aria-label="{{ __('admin.places.delete_this') }}: {{ $shown }}">{{ __('admin.places.delete_this') }}</button>
                </div>
            @endif
            <div class="{{ $two }}">
                @foreach ($words as $field => $hinted)
                    @php
                        // an error is said in the language it is in; in another one the words on the page are right
                        $wrong = $errors->has("places.$id.$field") ? $wrongLocales($id, $field) : [];
                        $err = $wrong === [] || in_array($locale, $wrong, true) ? $errors->first("places.$id.$field") : '';
                    @endphp
                    <div @class(['col-span-full' => $field === 'address'])>
                        <label class="{{ $lab }}" for="pl-{{ $id }}-{{ $field }}"><span>{{ __('admin.places.f.'.$field) }}</span>@if ($field === 'title')<span class="text-danger-text" aria-hidden="true">*</span>@endif @if ($many)<span class="rounded border border-border-strong px-1.5 py-0.5 text-caption leading-[1.3] font-semibold text-text" title="{{ __('admin.places.per_lang') }}">{{ LangName::short($locale) }}</span>@endif</label>
                        <input id="pl-{{ $id }}-{{ $field }}" type="text" class="field {{ $input }}" wire:key="pl-{{ $id }}-{{ $field }}-{{ $locale }}" wire:model.blur.live.blur="places.{{ $id }}.{{ $field }}.{{ $locale }}" @if ($field === 'title') aria-required="true" @endif placeholder="{{ __('admin.places.ph.'.$field) }}" @if ($err !== '') aria-invalid="true" @endif @if ($err !== '' || $hinted) aria-describedby="pl-{{ $id }}-{{ $field }}-d" @endif>
                        @if ($err !== '')<x-bs-admin::field-error id="pl-{{ $id }}-{{ $field }}-d" class="mt-1">{{ $err }}</x-bs-admin::field-error>@elseif ($hinted)<p id="pl-{{ $id }}-{{ $field }}-d" class="{{ $hint }}">{{ __('admin.places.hint.'.$field) }}</p>@endif
                    </div>
                @endforeach
            </div>
            <div class="{{ $three }}">
                @foreach ($shared as $field => [$ph, $extra])
                    @php $err = $errors->first("places.$id.$field"); @endphp
                    <div>
                        <label class="{{ $lab }}" for="pl-{{ $id }}-{{ $field }}">{{ __('admin.places.f.'.$field) }}</label>
                        <input id="pl-{{ $id }}-{{ $field }}" type="text" class="field {{ $input }}" wire:model.blur.live.blur="places.{{ $id }}.{{ $field }}" placeholder="{{ $ph }}" @foreach ($extra as $a => $v) {{ $a }}="{{ $v }}" @endforeach @if ($err !== '') aria-invalid="true" @endif aria-describedby="pl-{{ $id }}-{{ $field }}-d">
                        @if ($err !== '')<x-bs-admin::field-error id="pl-{{ $id }}-{{ $field }}-d" class="mt-1">{{ $err }}</x-bs-admin::field-error>@else<p id="pl-{{ $id }}-{{ $field }}-d" class="{{ $hint }}">{{ __('admin.places.hint.'.$field) }}</p>@endif
                    </div>
                @endforeach
                @php $err = $errors->first("places.$id.image_media_id"); @endphp
                <div>
                    <span class="{{ $lab }}" id="pl-{{ $id }}-image-l">{{ __('admin.places.f.image') }}</span>
                    @if ($canPick)
                        <x-bs-admin::button variant="outline" color="neutral" class="w-full justify-start" wire:click="chooseImage('{{ $id }}')" wire:loading.attr="disabled" wire:target="chooseImage('{{ $id }}')" :aria-invalid="$err !== '' ? 'true' : null" aria-describedby="pl-{{ $id }}-image-l pl-{{ $id }}-image-d"><x-bs-admin::icon :name="$picture ? 'ri-image' : 'ri-image-add'" :class="$glyph" /><span>{{ __($picture ? 'admin.places.image_change' : 'admin.places.image_choose') }}</span></x-bs-admin::button>
                    @else
                        <p class="m-0">{{ __($picture ? 'admin.places.image_set' : 'admin.places.image_none') }}</p>
                    @endif
                    @if ($err !== '')<x-bs-admin::field-error id="pl-{{ $id }}-image-d" class="mt-1">{{ $err }}</x-bs-admin::field-error>@elseif ($canPick)<p id="pl-{{ $id }}-image-d" class="{{ $hint }}">{{ __('admin.places.hint.image') }}</p>@endif
                </div>
            </div>
            <div class="flex flex-col gap-3 rounded-md border border-border p-3">
                <b class="text-text-strong">{{ __('admin.places.map') }}</b>
                <div class="{{ $two }}">
                    @foreach ($onMap as $field => [$ph, $extra])
                        @php $err = $errors->first("places.$id.$field"); @endphp
                        <div wire:key="pl-{{ $id }}-{{ $field }}-box">
                            <label class="{{ $lab }}" for="pl-{{ $id }}-{{ $field }}"><span>{{ __('admin.places.f.'.$field) }}</span>@if ($field === 'map_query')<span class="ms-auto text-caption font-normal tabular-nums {{ $queryLen > BranchList::MAX_MAP_QUERY ? 'text-danger-text' : 'text-text-muted' }}">{{ $queryLen }}/{{ BranchList::MAX_MAP_QUERY }}</span>@endif</label>
                            <input id="pl-{{ $id }}-{{ $field }}" type="text" class="field {{ $input }}" wire:model.blur.live.blur="places.{{ $id }}.{{ $field }}" placeholder="{{ $ph }}" @foreach ($extra as $a => $v) {{ $a }}="{{ $v }}" @endforeach @if ($err !== '') aria-invalid="true" @endif aria-describedby="pl-{{ $id }}-{{ $field }}-d">
                            @if ($err !== '')<x-bs-admin::field-error id="pl-{{ $id }}-{{ $field }}-d" class="mt-1">{{ $err }}</x-bs-admin::field-error>@else<p id="pl-{{ $id }}-{{ $field }}-d" class="{{ $hint }}">{{ __('admin.places.hint.'.$field) }}@if ($field === 'map_url' && $mapHosts !== '') {{ __('admin.places.hint.map_url_hosts', ['hosts' => $mapHosts]) }}@endif</p>@endif
                        </div>
                    @endforeach
                </div>
                @unless ($geo)
                    <button type="button" class="inline-flex min-h-control cursor-pointer items-center self-start font-semibold text-primary-text underline underline-offset-2 any-pointer-coarse:min-h-hit" wire:click="typeCoordinates('{{ $id }}')">{{ __('admin.places.by_hand') }}</button>
                @endunless
                <label class="flex min-h-control cursor-pointer items-start gap-2.5 py-1.5"><input type="checkbox" class="tick-box mt-0.5" wire:model.live="places.{{ $id }}.approximate"><span><b class="text-text-strong">{{ __('admin.places.approx') }}</b><span class="block text-small text-text-muted">{{ __('admin.places.hint.approximate') }}</span></span></label>
                @if ($b['approximate'])
                    <div class="ms-7 flex items-start gap-1.5 rounded border border-dashed border-border-input bg-surface px-3 py-2.5 text-small text-text-strong [overflow-wrap:anywhere]"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-4 shrink-0 text-warning-text" /><span>{{ __('storefront.branch_approx', [], $locale) }}</span></div>
                @endif
            </div>
        </div>
    @endif
</div>
