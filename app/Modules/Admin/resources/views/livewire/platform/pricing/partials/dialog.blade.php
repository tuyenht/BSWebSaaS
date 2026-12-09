@php
    use App\Modules\Admin\Livewire\Platform\Pricing\Index;
    use App\Modules\Admin\Support\Pricing\PricingBoard;

    $num = fn (int $n): string => \Illuminate\Support\Number::format($n, locale: app()->getLocale());
    $isPlan = $dlgKind === 'plan';
    $isNew = $dlgKind === 'add' && $dlgCode === '';
    $item = $dlgCode === '' ? null : ($board[$dlgCode] ?? null);
    $d = $dlg;
    $first = $d === null ? null : ($d['errs'][0] ?? null);
    $showErr = $d !== null && ($dlgFail !== '' || ($dlgTried && $first !== null));
    $errText = $dlgFail !== '' ? $dlgFail : match ($first) {
        'money' => Index::moneyText('shape'),
        'max' => Index::moneyText('max'),
        'n_shape' => Index::countText('shape'),
        'n_max' => Index::countText('max'),
        'price' => __('admin.pricing_err_price'),
        'round' => __('admin.pricing_err_round'),
        'ym' => __('admin.pricing_err_ym'),
        'name' => __('admin.pricing_err_name'),
        'n' => __('admin.pricing_err_n'),
        'retail' => __('admin.pricing_err_retail', ['retail' => Index::money($d['retail'] ?? 0)]),
        'floor' => __($isPlan ? 'admin.pricing_err_floor_plan' : 'admin.pricing_err_floor', ['floor' => Index::money($d['floor'] ?? 0)]),
        'from' => __('admin.pricing_err_from'),
        'notice' => __('admin.pricing_err_notice', ['days' => $noticeDays, 'date' => Index::date($d['minFrom'] ?? $today)]),
        'same' => __('admin.pricing_err_same'),
        default => '',
    };
    $name = $item === null ? '' : PricingBoard::name($item);
    $title = $isPlan ? __('admin.pricing_dlg_plan_title', ['name' => $name]) : ($isNew ? __('admin.pricing_dlg_add_title') : __('admin.pricing_dlg_edit_title', ['name' => $dlgName]));
    $subtitle = $isPlan
        ? __('admin.pricing_dlg_plan_sub', ['price' => Index::money($d['old'] ?? 0), 'm' => $item['yearly'] ?? 12])
        : ($dlgRecurrence === 'monthly' ? __('admin.pricing_ad_sub_title') : __('admin.pricing_dlg_once'))
            .($isNew || $d === null ? '' : ' · '.__('admin.pricing_dlg_cur_price', ['price' => Index::money($d['old'] ?? 0)]));
    $saveL = $isPlan ? ($dlgFrom === $today ? __('admin.pricing_dlg_save_now') : __('admin.pricing_dlg_save_sched')) : ($isNew ? __('admin.pricing_pk_add') : __('admin.pricing_dlg_update'));
    $diff = $d === null || $d['price'] === null ? 0 : ($d['price'] - $d['old']) * $d['cust'];
    $hasCust = $d !== null && $d['cust'] > 0 && ! $isNew;

    // the board's .gb-calc: label → value, shown as a list and read out as one sentence when it changes
    $calc = [];
    if ($d !== null) {
        $calc[] = [__('admin.pricing_dlg_net'), $d['price'] === null ? '—' : Index::money($d['price'])];
        if ($isPlan) {
            $calc[] = [__('admin.pricing_dlg_year_total'), $d['price'] === null || $d['ym'] === null ? '—' : Index::money($d['price'] * $d['ym'])];
            $calc[] = [__('admin.pricing_dlg_year_per'), $d['perMonthYear'] === null ? '—' : Index::money($d['perMonthYear']).' ('.__('admin.pricing_dlg_off_pct', ['n' => (int) round((12 - (int) $d['ym']) / 12 * 100)]).')'];
        } else {
            $calc[] = [__('admin.pricing_ad_col_unit'), $d['price'] === null || ! $d['n'] ? '—' : ($dlgBook === 'images' ? __('admin.pricing_ad_unit_images', ['p' => Index::money($d['price'] / $d['n'])]) : __('admin.pricing_ad_unit_words', ['p' => Index::money($d['price'] / $d['n'] * 1000)]))];
        }
        $calc[] = [__('admin.pricing_dlg_floor'), $d['floor'] === null ? __('admin.pricing_dlg_floor_wait') : Index::money($d['floor'])];
        if ($hasCust) {
            $calc[] = [$dlgMode === 'new_only' ? __('admin.pricing_dlg_impact_new') : __('admin.pricing_dlg_impact_renew'),
                $dlgMode === 'new_only' ? __('admin.pricing_dlg_keep_old') : ($diff >= 0 ? '+' : '−').Index::money(abs($diff))];
        }
    }
@endphp
<x-bs-admin::modal model="dlgOpen" size="wide" :title="$title" :subtitle="$subtitle" :close-label="__('admin.pricing_dlg_close')">
    @if ($d !== null)
        @if ($showErr)
            <x-bs-admin::alert color="danger" icon="ri-error-warning">{{ $errText }}</x-bs-admin::alert>
        @endif
        <div class="grid gap-3 min-[600px]:grid-cols-2">
            @if (! $isPlan)
                <div class="flex flex-col gap-1.5">
                    <label for="gb-d-name" class="text-body font-medium text-text-strong">{{ __('admin.pricing_pk_name') }}</label>
                    <input id="gb-d-name" type="text" wire:model.live.blur="dlgName" maxlength="{{ Index::ADDON_NAME_MAX }}" placeholder="{{ __('admin.pricing_dlg_name_ph') }}"
                        aria-invalid="{{ $dlgTried && in_array('name', $d['errs'], true) ? 'true' : 'false' }}" class="field {{ $input }}">
                </div>
                <div class="flex flex-col gap-1.5">
                    <label for="gb-d-n" class="text-body font-medium text-text-strong">{{ __('admin.pricing_ad_col_n') }}</label>
                    {{-- the number of units is what a pack is: set when it is added, read-only after (SaveItem keeps it) --}}
                    <span class="inline-flex items-center gap-1.5"><input id="gb-d-n" type="text" inputmode="numeric" wire:model.live.blur="dlgN" @readonly(! $isNew)
                        aria-invalid="{{ $dlgTried && array_intersect(['n', 'n_shape', 'n_max'], $d['errs']) !== [] ? 'true' : 'false' }}" class="field {{ $input }}">
                        <span class="shrink-0">{{ $dlgBook === 'images' ? __('admin.pricing_dlg_unit_images') : __('admin.pricing_dlg_unit_words') }}</span></span>
                </div>
            @endif
            <div class="flex flex-col gap-1.5">
                <label for="gb-d-p" class="text-body font-medium text-text-strong">{{ $isPlan || $dlgRecurrence === 'monthly' ? __('admin.pricing_dlg_price_month') : __('admin.pricing_ad_col_price') }}</label>
                <span class="inline-flex items-center gap-1.5"><input id="gb-d-p" type="text" inputmode="numeric" wire:model.live.blur="dlgPrice" aria-describedby="gb-d-ph"
                    aria-invalid="{{ $dlgTried && array_intersect(['money', 'max', 'price', 'round', 'floor', 'retail'], $d['errs']) !== [] ? 'true' : 'false' }}" class="field {{ $input }}"><span aria-hidden="true">₫</span></span>
                <p id="gb-d-ph" class="m-0 text-small text-text-muted">{{ __('admin.pricing_dlg_price_hint') }}</p>
            </div>
            @if ($isPlan)
                <div class="flex flex-col gap-1.5">
                    <label for="gb-d-y" class="text-body font-medium text-text-strong">{{ __('admin.pricing_dlg_ym') }}</label>
                    <span class="inline-flex items-center gap-1.5"><input id="gb-d-y" type="text" inputmode="numeric" wire:model.live.blur="dlgYm"
                        aria-invalid="{{ $dlgTried && in_array('ym', $d['errs'], true) ? 'true' : 'false' }}" class="field {{ $input }} max-w-24"><span>{{ __('admin.pricing_months') }}</span></span>
                    <p class="m-0 text-small text-text-muted">{{ __('admin.pricing_dlg_ym_hint') }}</p>
                </div>
            @endif
            <div class="flex flex-col gap-1.5">
                <label for="gb-d-from" class="text-body font-medium text-text-strong">{{ __('admin.pricing_dlg_from') }}</label>
                <input id="gb-d-from" type="date" min="{{ $today }}" wire:model.live="dlgFrom" aria-describedby="gb-d-fh"
                    aria-invalid="{{ $dlgTried && array_intersect(['from', 'notice'], $d['errs']) !== [] ? 'true' : 'false' }}" class="field {{ $input }}">
                <p id="gb-d-fh" class="m-0 text-small text-text-muted">{{ $d['up'] && $hasCust && $dlgMode !== 'new_only'
                    ? __('admin.pricing_dlg_from_notice', ['days' => $noticeDays, 'date' => Index::date($d['minFrom'])])
                    : __('admin.pricing_dlg_from_hint') }}</p>
            </div>
            @if ($hasCust)
                <fieldset class="m-0 flex flex-col gap-2 border-0 p-0 min-[600px]:col-span-2">
                    <legend class="mb-1.5 text-body font-medium text-text-strong">{{ __('admin.pricing_dlg_cust_q', ['n' => $num($d['cust'])]) }}</legend>
                    <label class="flex items-start gap-2 text-body">
                        <input type="radio" name="gb-d-mode" value="renewal" wire:model.live="dlgMode" class="mt-1 size-4 shrink-0">
                        <span><b>{{ __('admin.pricing_dlg_mode_renew_t') }}</b><br><small class="text-text-muted">{{ __('admin.pricing_dlg_mode_renew_d', ['notice' => $d['up'] ? __('admin.pricing_dlg_notice_days', ['days' => $noticeDays]) : '']) }}</small></span>
                    </label>
                    <label class="flex items-start gap-2 text-body">
                        <input type="radio" name="gb-d-mode" value="new_only" wire:model.live="dlgMode" class="mt-1 size-4 shrink-0">
                        <span><b>{{ __('admin.pricing_dlg_mode_new_t') }}</b><br><small class="text-text-muted">{{ __('admin.pricing_dlg_mode_new_d', ['n' => $num($d['cust'])]) }}</small></span>
                    </label>
                </fieldset>
            @endif
            <div class="min-[600px]:col-span-2">
                <dl aria-label="{{ __('admin.pricing_dlg_calc') }}" class="m-0 w-full flex flex-col gap-2 rounded border border-border bg-surface-muted p-3 text-body [&>div]:flex [&>div]:justify-between [&>div]:gap-3 [&_dd]:m-0 [&_dd]:font-semibold [&_dd]:tabular-nums">
                    @foreach ($calc as [$label, $value])
                        <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                </dl>
                <x-bs-admin::sr-live>{{ __('admin.pricing_dlg_calc') }}: {{ implode('; ', array_map(fn (array $row): string => $row[0].' '.$row[1], $calc)) }}</x-bs-admin::sr-live>
            </div>
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="saveDialog" wire:loading.attr="disabled" wire:target="saveDialog"
            :aria-disabled="$dlgTried && $d !== null && $d['errs'] !== [] ? 'true' : null">
            <x-bs-admin::icon name="ri-calendar-check" class="size-4" />{{ $saveL }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
