@php
    use App\Modules\Admin\Livewire\Settings\Places;
    use App\Modules\Admin\Support\Locales;
    use App\Modules\Admin\Support\Settings\BranchList;

    // «Địa điểm & chi nhánh» (board c-dau-trang-chan-trang, the card «Địa điểm khác»): the frame draws the
    // section's name, note and save bar; the page holds the language of the words, then the one card with the
    // list. Its first row is the head office, which is only read here: its one place of entry is «Thông tin
    // chung». On a language that is not the main one, a line under the bar says what an empty field shows.
    $glyph = 'size-[calc(1rem+var(--user-text-boost))] shrink-0';
    $lab = 'mb-1.5 flex flex-wrap items-baseline gap-x-1.5 text-small font-semibold text-text-strong';
    $hint = 'm-0 mt-1 text-small text-text-muted';
    $input = 'block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text';
    $two = 'grid grid-cols-1 gap-x-4 gap-y-3 @min-[45rem]/pl:grid-cols-2';
    $three = 'grid grid-cols-1 gap-x-4 gap-y-3 @min-[45rem]/pl:grid-cols-2 @min-[60rem]/pl:grid-cols-3';
    $act = 'inline-flex size-control shrink-0 cursor-pointer items-center justify-center rounded border border-border-input bg-surface transition-colors hover:bg-surface-hover disabled:cursor-not-allowed disabled:opacity-45 any-pointer-coarse:size-hit';
    $many = count($langBar) > 1;
    $full = count($order) >= BranchList::MAX_ITEMS;
@endphp
<div>
    <x-bs-admin::settings-shell active="places" card="none" place="other-places" :unsaved="$changes" :invalid="count($errors->keys())" first-error="places-first-error">
    <div class="@container/pl flex flex-col gap-3.5" x-data="bsPlaceList"
         x-on:places-first-error.window="firstError($event.detail?.asked === true)"
         x-on:places-focus.window="focusOn($event.detail.ids)"
         x-on:places-added.window="q = ''; focusOn($event.detail.ids)">
        @if ($failed)
            <x-bs-admin::state-card state="error" icon="ri-wifi-off" align="start" :title="__('admin.places.error_title')">
                <p>{{ __('admin.places.error_body') }}</p>
                <x-slot:actions>
                    <x-bs-admin::button variant="outline" color="primary" wire:click="retry" wire:loading.attr="disabled" wire:target="retry">
                        <x-bs-admin::icon name="ri-refresh" :class="$glyph" />
                        <span>{{ __('admin.pl.retry') }}</span>
                    </x-bs-admin::button>
                </x-slot:actions>
            </x-bs-admin::state-card>
        @else
            @if ($many)
                <x-bs-admin::lang-bar :langs="$langBar" :manage="route('admin.settings.languages')" pick="setLocale">
                    <x-slot:note>
                        @if ($locale !== $defaultLocale)
                            <div class="flex items-start gap-2 border-t border-border bg-info-soft px-3 py-2 text-caption leading-normal text-info-text">
                                <x-bs-admin::icon name="ri-information" class="mt-px size-ic-sm shrink-0" />
                                <span class="min-w-0">{{ __('admin.places.lang_note', ['lang' => Locales::label($locale), 'source' => Locales::label($defaultLocale)]) }}</span>
                            </div>
                        @endif
                    </x-slot:note>
                </x-bs-admin::lang-bar>
            @endif

            <section class="min-w-0 rounded-md border border-border bg-surface shadow-card" aria-labelledby="pl-h">
                <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5 border-b border-border px-4 py-3">
                    <x-bs-admin::icon name="ri-building-4" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))] shrink-0 text-primary-text" />
                    <h2 id="pl-h" class="m-0 text-[calc(0.9375rem+var(--user-text-boost))] leading-[1.4] font-semibold text-text-strong">{{ __('admin.places.h') }}</h2>
                    <x-bs-admin::badge soft>{{ __('admin.places.count', ['count' => count($order)]) }}</x-bs-admin::badge>
                    @if ($changes > 0)<x-bs-admin::badge color="warning" soft><x-bs-admin::icon name="ri-edit-2" class="size-3.5" />{{ __('admin.places.unsaved') }}</x-bs-admin::badge>@endif
                    <p class="m-0 w-full text-small text-text-muted [text-wrap:pretty]">{{ __('admin.places.desc').($inFooter ? ' '.__('admin.places.used') : '') }}</p>
                </div>
                <div class="flex flex-col gap-3.5 px-4 pb-4 pt-3.5">
                    @error('places')<x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>@enderror
                    @php $hqSub = implode(' · ', array_filter([$headOffice['address'], $headOffice['phone']])); @endphp
                    <div wire:key="pl-hq" x-show="hit($el.firstElementChild)">
                        <div data-hq data-find="{{ $headOffice['title'] }} {{ $headOffice['address'] }}" class="flex flex-wrap items-start gap-x-3 gap-y-2 rounded-md bg-surface-muted px-3 py-2.5">
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-surface-hover text-text-strong" aria-hidden="true"><x-bs-admin::icon name="ri-home-office" class="size-4" /></span>
                            <div class="flex min-w-0 flex-[1_1_calc(100%-3.75rem)] flex-col gap-0.5 @min-[34rem]/pl:flex-1">
                                <b id="pl-hq-t" class="text-text-strong [overflow-wrap:anywhere]">{{ $headOffice['title'] }}</b>
                                <span id="pl-hq-d" class="text-small text-text-muted [overflow-wrap:anywhere]">{{ $headOffice['address'] !== '' ? $hqSub : __('admin.places.hq_empty') }}</span>
                            </div>
                            <div class="flex w-full justify-end @min-[34rem]/pl:w-auto">
                                <x-bs-admin::button variant="outline" color="neutral" :href="route('admin.settings.general').'#address'" aria-describedby="pl-hq-t pl-hq-d"><x-bs-admin::icon name="ri-edit" :class="$glyph" /><span>{{ __($headOffice['address'] !== '' ? 'admin.places.hq_edit' : 'admin.places.hq_enter') }}</span></x-bs-admin::button>
                            </div>
                        </div>
                    </div>
                    @if ($order === [])
                        <div class="flex flex-col items-start gap-1.5 rounded-md border border-dashed border-border-input p-3.5"><b class="text-text-strong">{{ __('admin.places.empty') }}</b><span class="text-text-muted">{{ __('admin.places.empty_body') }}</span></div>
                    @else
                        {{-- Typing puts the open form away, so only the rows found stay. --}}
                        <div x-show="$wire.order.length > {{ Places::SEARCH_ABOVE }} || q !== ''" @if (count($order) <= Places::SEARCH_ABOVE) x-cloak @endif>
                            <x-bs-admin::search :label="__('admin.places.find')" :placeholder="__('admin.places.find_ph')" x-model="q" x-on:input="if ($wire.open !== '') { $wire.close() }" />
                        </div>
                        <p role="status" class="m-0 text-small text-text-muted empty:hidden" x-text="lost ? @js(__('admin.places.find_none')) : ''"></p>
                        <div class="flex flex-col divide-y divide-border overflow-hidden rounded-md border border-border" x-show="! none">
                            @foreach ($order as $i => $id)
                                @php $b = $rowOf($id); @endphp
                                @continue($b === null)
                                @include('admin::livewire.settings.place-row')
                            @endforeach
                        </div>
                    @endif
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <x-bs-admin::button id="pl-add" variant="outline" color="primary" wire:click="add" :disabled="$full" wire:loading.attr="disabled" wire:target="add"><x-bs-admin::icon name="ri-add" :class="$glyph" /><span>{{ __('admin.places.add') }}</span></x-bs-admin::button>
                        @if ($full)<span class="text-small text-text-muted">{{ __('admin.places.full', ['max' => BranchList::MAX_ITEMS]) }}</span>@endif
                    </div>
                </div>
            </section>

            <x-bs-admin::saved-note>{{ $savedAt !== '' && $changes === 0 ? __('admin.places.saved_at', ['time' => $savedAt]) : '' }}</x-bs-admin::saved-note>
        @endif
    </div>
    </x-bs-admin::settings-shell>
    <x-bs-admin::toast :message="$toast" :tone="$toastTone" :seq="$toastSeq" dismiss="dismissToast" :undo="$undo !== null ? 'undoRemove' : null" />
    @if (! $failed && $canPick)
        @include('admin::partials.media-picker-modal', ['pickedIds' => []])
    @endif
</div>
