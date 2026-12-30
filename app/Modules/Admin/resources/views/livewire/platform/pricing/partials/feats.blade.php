@php
    use App\Modules\Admin\Livewire\Platform\Pricing\Index;
    use App\Modules\Admin\Support\Pricing\MoneyInput;
    use App\Modules\Admin\Support\Pricing\PricingBoard;
    use App\Modules\Billing\Support\IncludedFeatureStates;

    $comma = fn (float $x): string => str_replace('.', ',', (string) $x);
    $usedIn = [];
    foreach ($plans as $p) {
        foreach (array_keys($p['components']) as $f) {
            $usedIn[$f] = ($usedIn[$f] ?? 0) + 1;
        }
    }
    // the board's groups the catalog can tell: «Có sẵn ở mọi gói · miễn phí» (is_included_everywhere) and the rest
    $groups = [
        ['title' => __('admin.pricing_ft_rest_title'), 'sub' => null, 'rows' => array_filter($features, fn (array $f): bool => ! $f['everywhere'])],
        ['title' => __('admin.pricing_ft_free_title'), 'sub' => __('admin.pricing_ft_free_sub'), 'rows' => array_filter($features, fn (array $f): bool => $f['everywhere'])],
    ];
    $bad = array_flip($packErrors['feats'] ?? []);
    // «Đang bán từ × N giá vốn trở lên»: the lowest price-to-cost ratio among the AI packs on sale
    $ratios = [];
    foreach ($board as $i) {
        if ($i['kind'] === 'ai_pack' && $i['sold'] && ($i['cost'] ?? 0) > 0 && $i['price'] !== null) {
            $ratios[] = $i['price'] / $i['cost'];
        }
    }
    $aiAddMin = $ratios === [] ? null : min($ratios);
@endphp
<section class="{{ $card }} flex flex-col gap-3 p-4" aria-labelledby="gb-rule-h">
    <h2 id="gb-rule-h" class="{{ $h2 }}">{{ __('admin.pricing_rule_title') }}</h2>
    <div class="grid gap-3 min-[720px]:grid-cols-2">
        <div class="flex flex-col gap-1 rounded border border-border bg-surface-muted px-3.5 py-3">
            <b class="flex items-center gap-1.5 text-body text-text-strong"><x-bs-admin::icon name="ri-tools" class="size-4 shrink-0" />{{ __('admin.pricing_rule_own') }}</b>
            <span class="{{ $sub }}">{{ __('admin.pricing_rule_own_text') }}</span>
        </div>
        <div class="flex flex-col gap-1 rounded border border-border bg-surface-muted px-3.5 py-3">
            <b class="flex items-center gap-1.5 text-body text-text-strong"><x-bs-admin::icon name="ri-robot-2" class="size-4 shrink-0" />{{ __('admin.pricing_rule_ai') }}</b>
            <span class="{{ $sub }}">{{ __('admin.pricing_rule_ai_text', ['min' => $comma(Index::AI_MIN), 'pct' => (int) round((Index::AI_MIN - 1) * 100).'%', 'goal' => $comma(Index::AI_GOAL)]) }}</span>
        </div>
    </div>
</section>

@foreach ($groups as $gi => $g)
    @continue($g['rows'] === [])
    <section class="{{ $card }}" aria-labelledby="gb-ft-h{{ $gi }}">
        <div class="flex flex-col gap-1 border-b border-border px-4 py-3">
            <h2 id="gb-ft-h{{ $gi }}" class="{{ $h2 }}">{{ $g['title'] }}</h2>
            @if ($g['sub'])
                <p class="{{ $sub }}">{{ $g['sub'] }}</p>
            @endif
        </div>
        {{-- the board's least width (.gb-tblw > .gb-tbl): on a phone the table scrolls in its frame, its prices stay whole --}}
        <x-bs-admin::table class="min-w-170">
            <caption class="sr-only">{{ __('admin.pricing_ft_caption', ['group' => $g['title']]) }}</caption>
            <thead><tr>
                <th scope="col">{{ __('admin.pricing_ft_col_name') }}</th>
                <th scope="col" class="text-right">{{ __('admin.pricing_ft_col_price') }}<br><small class="font-normal">{{ __('admin.pricing_pre_vat') }}</small></th>
                <th scope="col" class="text-right">{{ __('admin.pricing_ft_col_cost') }}</th>
                <th scope="col">{{ __('admin.pricing_ft_col_check') }}</th>
                <th scope="col" class="text-right">{{ __('admin.pricing_ft_col_used') }}</th>
                <th scope="col">{{ __('admin.pricing_ft_col_status') }}</th>
            </tr></thead>
            <tbody>
                @foreach ($g['rows'] as $code => $f)
                    @php
                        $name = PricingBoard::name($f);
                        $key = Index::k($code);
                        $price = MoneyInput::parse($featPrice[$key] ?? '');
                        $shape = MoneyInput::problem($featPrice[$key] ?? '');
                        $cost = $f['cost'];
                        $floor = $f['floor'] ?? 0;
                        // a feature sold by the unit: its price tiers, and the first one the price typed is below
                        $unit = isset($featTiers[$key]) ? PricingBoard::unit($f) : null;
                        $tiers = $unit === null ? [] : $featTiers[$key];
                        $above = Index::tierAbove($tiers, $price);
                        $tierBtn = __($above !== null ? 'admin.pricing_td_fix' : ($tiers === [] ? 'admin.pricing_td_add' : 'admin.pricing_td_open'));
                        if ($f['everywhere']) {
                            [$k, $l, $s] = ['info', __('admin.pricing_ft_free_all'), $cost ? __('admin.pricing_ft_free_cost', ['cost' => Index::money($cost)]) : __('admin.pricing_ft_free_nocost')];
                        } elseif ($price === null || $price === 0) {
                            [$k, $l, $s] = ['info', __('admin.pricing_ft_in_plan'), ''];
                        } elseif ($price < $floor) {
                            [$k, $l, $s] = ['bad', __('admin.pricing_ft_below_cost'), __('admin.pricing_ft_need', ['floor' => Index::money($floor)])];
                        } elseif ($price % 1000 !== 0) {
                            [$k, $l, $s] = ['bad', __('admin.pricing_ft_not_round'), ''];
                        } elseif ($above !== null) {
                            [$k, $l, $s] = ['bad', __('admin.pricing_ft_below_tier'), __('admin.pricing_err_below_tier', ['from' => $tiers[$above]['from'], 'tier' => Index::money((int) $tiers[$above]['vnd'])])];
                        } else {
                            [$k, $l, $s] = ['ok', __('admin.pricing_ft_above_cost'), __('admin.pricing_ft_margin', ['m' => Index::money($price - (int) $cost)])];
                        }
                        $runs = $f['everywhere'] ? IncludedFeatureStates::runs($code) : null;
                        $off = ! $f['soon'] && ! $f['everywhere'] && ! ($featSold[$key] ?? false);
                    @endphp
                    <tr wire:key="ft-{{ $code }}" @class(['text-text-muted' => $off])>
                        <th scope="row" class="border-b border-border px-3 py-3 text-left align-middle font-medium text-text-strong [tr:last-child>&]:border-0">{{ $name }}
                            @if (($f['texts']['vi']['fit'] ?? null) !== null)<br><small class="{{ $sub }} font-normal">{{ $f['texts']['vi']['fit'] }}</small>@endif
                        </th>
                        <td class="text-right">
                            @if ($f['everywhere'])
                                <span class="{{ $sub }}">{{ __('admin.pricing_ft_incl') }}</span>
                            @else
                                <span class="inline-flex items-center gap-1.5">
                                    <input type="text" inputmode="numeric" wire:model.live.blur="featPrice.{{ $key }}" @readonly($ro)
                                        aria-label="{{ __('admin.pricing_ft_price_aria', ['name' => $name]) }}" aria-invalid="{{ isset($bad[$code]) || $shape !== null ? 'true' : 'false' }}"
                                        @if ($shape !== null) aria-describedby="gb-ft-e-{{ $key }}" @elseif ($above !== null && $s !== '') aria-describedby="gb-ft-s-{{ $key }}" @endif
                                        class="field {{ $inputBox }} w-[8.5rem] shrink-0 text-right tabular-nums">
                                    <span aria-hidden="true">₫</span>
                                </span>
                                @if ($shape !== null)
                                    <x-bs-admin::field-error id="gb-ft-e-{{ $key }}" class="mt-1 justify-end text-left">{{ Index::moneyText($shape) }}</x-bs-admin::field-error>
                                @endif
                                @if ($unit !== null)
                                    {{-- board .gb-tiers: the price from a unit on, and the way to change it --}}
                                    <div class="mt-1.5 flex flex-col items-end gap-1">
                                        @if ($tiers === [])
                                            <small class="{{ $sub }}">{{ __('admin.pricing_td_one_price', ['unit' => $unit]) }}</small>
                                        @else
                                            <ul class="m-0 list-none p-0 text-right text-caption text-text-muted" aria-label="{{ __('admin.pricing_td_open') }}: {{ $name }}">
                                                @foreach ($tiers as $t)
                                                    <li>{{ __('admin.pricing_td_from', ['unit' => $unit, 'n' => \Illuminate\Support\Number::format($t['from'], locale: app()->getLocale())]) }} <b class="tabular-nums text-text">{{ Index::money((int) $t['vnd']) }}</b></li>
                                                @endforeach
                                            </ul>
                                        @endif
                                        @if (! $ro)
                                            <x-bs-admin::button size="sm" variant="ghost" color="primary" aria-label="{{ $tierBtn }}: {{ $name }}" wire:click="openTiers({{ \Illuminate\Support\Js::from($code) }})">
                                                <x-bs-admin::icon name="ri-stack" class="size-4" />{{ $tierBtn }}
                                            </x-bs-admin::button>
                                        @endif
                                    </div>
                                @endif
                                @if (isset($ftFail[$key]))
                                    <x-bs-admin::field-error class="mt-1 justify-end text-left">{{ $ftFail[$key] }}</x-bs-admin::field-error>
                                @endif
                            @endif
                        </td>
                        <td class="text-right tabular-nums">{{ $cost === null ? '—' : Index::money($cost) }}</td>
                        <td><x-bs-admin::badge soft :color="$tone[$k]">{{ $l }}</x-bs-admin::badge>@if ($s !== '')<br><small id="gb-ft-s-{{ $key }}" class="{{ $sub }} tabular-nums">{{ $s }}</small>@endif</td>
                        <td class="text-right tabular-nums">{{ $f['everywhere'] ? __('admin.pricing_ft_all_plans') : __('admin.pricing_ft_n_plans', ['n' => $usedIn[$code] ?? 0]) }}</td>
                        <td>
                            @if ($f['soon'] || $runs === false)
                                <x-bs-admin::badge soft color="warning"><x-bs-admin::icon name="ri-hammer" class="size-3.5" />{{ __('admin.pricing_soon') }}</x-bs-admin::badge>
                            @elseif ($runs === true)
                                <x-bs-admin::badge soft :color="$tone['ok']">{{ __('admin.pricing_ft_running') }}</x-bs-admin::badge>
                            @elseif (! $f['everywhere'])
                                <span class="inline-flex items-center gap-2">
                                    <x-bs-admin::switch :checked="$featSold[$key] ?? false"
                                        aria-label="{{ __('admin.pricing_ft_sold_aria', ['name' => $name]) }}" :disabled="$ro" wire:click="toggleFeatSold({{ \Illuminate\Support\Js::from($code) }})" />
                                    <span class="{{ $sub }} whitespace-nowrap">{{ ($featSold[$key] ?? false) ? __('admin.pricing_ft_sold_on') : __('admin.pricing_ft_sold_off') }}</span>
                                </span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-bs-admin::table>
    </section>
@endforeach

<section class="{{ $card }} flex flex-col gap-2 p-4" aria-labelledby="gb-ft-svc-h">
    <h2 id="gb-ft-svc-h" class="{{ $h2 }}">{{ __('admin.pricing_tab_svcs') }}</h2>
    <p class="{{ $sub }}">{{ __('admin.pricing_ft_svc_count', ['n' => count(array_filter($board, fn (array $i): bool => $i['kind'] === 'service' && $i['parent'] === null))]) }}
        <button type="button" class="font-medium text-primary-text underline" wire:click="setTab('svcs')" x-on:click="document.getElementById('gb-tab-svcs')?.focus()">{{ __('admin.pricing_tab_svcs') }}</button>.</p>
    <p class="{{ $sub }}">{{ __('admin.pricing_ft_addons') }}
        <button type="button" class="font-medium text-primary-text underline" wire:click="setTab('addons')" x-on:click="document.getElementById('gb-tab-addons')?.focus()">{{ __('admin.pricing_tab_addons') }}</button>.@if ($aiAddMin !== null) {{ __('admin.pricing_ft_addons_min', ['x' => str_replace('.', ',', number_format($aiAddMin, 1))]) }}@endif</p>
</section>
