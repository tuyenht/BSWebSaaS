@php
    use App\Modules\Admin\Livewire\Platform\Pricing\Index;
    use App\Modules\Billing\Support\PriceTiers;

    // board «Bậc giá» (c-gia-va-ban-hang, .gb-tdl / .gb-tdr): the price tiers of a feature sold by the unit
    $unit = $td['unit'] ?? '';
    $rows = $td['rows'] ?? [];
    $full = count($rows) >= PriceTiers::MAX_TIERS;
@endphp
<x-bs-admin::modal model="tdOpen" size="wide" :title="__('admin.pricing_td_title', ['name' => $td['name'] ?? ''])"
    :subtitle="$td === null ? null : __('admin.pricing_td_sub', ['price' => Index::money($td['price']), 'unit' => $unit])" :close-label="__('admin.pricing_dlg_close')">
    @if ($td !== null)
        {{-- the field the server names takes the focus once it is drawn: the dialog may still be opening, or the row be new --}}
        <div class="flex flex-col gap-3" wire:key="gb-td-{{ $tdKey }}"
             x-data="{ to(id, left) { const el = document.getElementById(id); if (el?.offsetParent) { el.focus(); el.select?.(); } else if (left > 0) { requestAnimationFrame(() => this.to(id, left - 1)); } } }"
             x-on:gb-td-focus.window="$nextTick(() => to($event.detail.id, 60))">
            @if ($tdTried && $td['errs'] > 0)
                <x-bs-admin::alert color="danger" icon="ri-error-warning">{{ __('admin.pricing_td_errors', ['n' => $td['errs']]) }}</x-bs-admin::alert>
            @endif
            @if ($rows === [])
                <p class="{{ $sub }}">{{ __('admin.pricing_td_empty', ['unit' => $unit, 'price' => Index::money($td['price'])]) }}</p>
            @else
                <ol class="m-0 flex list-none flex-col gap-2.5 p-0" aria-label="{{ __('admin.pricing_td_list') }}">
                    @foreach ($rows as $i => $row)
                        @php
                            $fromErr = $tdTried ? $row['fromErr'] : '';
                            $vndErr = $tdTried ? $row['vndErr'] : '';
                            $remove = __('admin.pricing_td_remove', ['unit' => $unit, 'n' => $row['from'] ?? $i + 1]);
                        @endphp
                        <li wire:key="gb-td-{{ $tdKey }}-{{ $i }}" class="flex flex-wrap items-start gap-x-3.5 gap-y-2 rounded-md border border-border px-3 py-2.5">
                            <div class="flex min-w-0 flex-[1_1_9.375rem] flex-col gap-1.5 max-[599.98px]:basis-full">
                                <label for="gb-td-f{{ $i }}" class="text-body font-medium text-text-strong">{{ __('admin.pricing_td_row_from', ['unit' => $unit]) }}</label>
                                <input id="gb-td-f{{ $i }}" type="text" inputmode="numeric" wire:model.live.blur="tdRows.{{ $i }}.from" aria-invalid="{{ $fromErr !== '' ? 'true' : 'false' }}"
                                    @if ($fromErr !== '') aria-describedby="gb-td-fe{{ $i }}" @endif class="field {{ $input }} max-w-24 text-right tabular-nums">
                                @if ($fromErr !== '')
                                    <x-bs-admin::field-error id="gb-td-fe{{ $i }}">{{ $fromErr }}</x-bs-admin::field-error>
                                @endif
                            </div>
                            <div class="flex min-w-0 flex-[1_1_9.375rem] flex-col gap-1.5">
                                <label for="gb-td-v{{ $i }}" class="text-body font-medium text-text-strong">{{ __('admin.pricing_td_row_price', ['unit' => $unit]) }}</label>
                                <span class="inline-flex items-center gap-1.5"><input id="gb-td-v{{ $i }}" type="text" inputmode="numeric" wire:model.live.blur="tdRows.{{ $i }}.vnd" aria-invalid="{{ $vndErr !== '' ? 'true' : 'false' }}"
                                    @if ($vndErr !== '') aria-describedby="gb-td-ve{{ $i }}" @endif class="field {{ $input }} text-right tabular-nums"><span aria-hidden="true">₫</span></span>
                                @if ($vndErr !== '')
                                    <x-bs-admin::field-error id="gb-td-ve{{ $i }}">{{ $vndErr }}</x-bs-admin::field-error>
                                @endif
                            </div>
                            <x-bs-admin::button id="gb-td-rm{{ $i }}" size="sm" variant="ghost" color="primary" icon class="mt-5.5" :title="$remove" :aria-label="$remove" wire:click="removeTier({{ $i }})">
                                <x-bs-admin::icon name="ri-delete-bin" class="size-4" />
                            </x-bs-admin::button>
                        </li>
                    @endforeach
                </ol>
            @endif
            @if ($full)
                <p class="{{ $sub }}">{{ __('admin.pricing_td_full', ['n' => PriceTiers::MAX_TIERS]) }}</p>
            @else
                <div>
                    <x-bs-admin::button id="gb-td-add" size="sm" variant="outline" color="secondary" wire:click="addTier">
                        <x-bs-admin::icon name="ri-add" class="size-4" />{{ __('admin.pricing_td_add') }}
                    </x-bs-admin::button>
                </div>
            @endif
            @if ($td['example'] !== null)
                <dl aria-label="{{ __('admin.pricing_td_example_aria') }}" class="m-0 w-full rounded border border-border bg-surface-muted p-3 text-body">
                    <div class="flex flex-wrap justify-between gap-x-3 gap-y-1"><dt>{{ $td['example'][0] }}</dt><dd class="m-0 font-semibold tabular-nums">{{ $td['example'][1] }}</dd></div>
                </dl>
            @endif
            <x-bs-admin::sr-live>{{ $td['example'] === null ? '' : __('admin.pricing_td_example_aria').': '.implode(' ', $td['example']) }}</x-bs-admin::sr-live>
            <p class="{{ $sub }}">{{ __('admin.pricing_td_when') }}</p>
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="applyTiers" wire:loading.attr="disabled" wire:target="applyTiers">
            <x-bs-admin::icon name="ri-check" class="size-4" />{{ __('dash.ch_apply') }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
