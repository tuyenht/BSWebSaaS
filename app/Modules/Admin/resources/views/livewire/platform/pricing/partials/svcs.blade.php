@php
    use App\Modules\Admin\Livewire\Platform\Pricing\Index;
    use App\Modules\Admin\Support\Pricing\PricingBoard;

    $services = array_filter($board, fn (array $i): bool => $i['kind'] === 'service' && $i['parent'] === null);
    $tiers = [];
    foreach ($board as $i) {
        if ($i['kind'] === 'service' && $i['parent'] !== null) {
            $tiers[$i['parent']][] = $i;
        }
    }
@endphp
<section class="{{ $card }}" aria-labelledby="gb-sv-h">
    <div class="flex flex-col gap-1 border-b border-border px-4 py-3">
        <h2 id="gb-sv-h" class="{{ $h2 }}">{{ __('admin.pricing_tab_svcs') }}</h2>
        <p class="{{ $sub }}">{{ __('admin.pricing_sv_sub') }}</p>
    </div>
    @if ($services === [])
        <p class="m-0 px-4 py-8 text-center text-body text-text-muted">{{ __('admin.pricing_sv_empty') }}</p>
    @else
        <x-bs-admin::table>
            <caption class="sr-only">{{ __('admin.pricing_tab_svcs') }}</caption>
            <thead><tr>
                <th scope="col">{{ __('admin.pricing_sv_col_name') }}</th>
                <th scope="col" class="text-right">{{ __('admin.pricing_sv_col_price') }}<br><small class="font-normal">{{ __('admin.pricing_sv_col_price_sub') }}</small></th>
                <th scope="col">{{ __('admin.pricing_sv_col_tiers') }}</th>
            </tr></thead>
            <tbody>
                @foreach ($services as $code => $v)
                    @php
                        $own = $tiers[$v['id']] ?? [];
                        $prices = array_values(array_filter(array_map(fn (array $t): ?int => $t['price'], $own), fn (?int $p): bool => $p !== null));
                        $priceT = $v['quote'] ? __('admin.pricing_sv_quote')
                            : ($own !== [] ? ($prices === [] ? __('admin.pricing_sv_quote') : __('admin.pricing_sv_from', ['p' => Index::money(min($prices))]))
                            : ($v['price'] === null ? '—' : Index::money($v['price'])));
                    @endphp
                    <tr wire:key="sv-{{ $code }}">
                        <th scope="row" class="border-b border-border px-3 py-3 text-left align-middle font-normal [tr:last-child>&]:border-0"><b class="text-text-strong">{{ PricingBoard::name($v) }}</b>
                            @if ($v['soon'])<x-bs-admin::badge soft color="warning">{{ __('admin.pricing_soon') }}</x-bs-admin::badge>@endif
                            @if (($v['texts']['vi']['fit'] ?? null) !== null)<br><small class="{{ $sub }} font-normal">{{ $v['texts']['vi']['fit'] }}</small>@endif</th>
                        <td class="whitespace-nowrap text-right tabular-nums">{{ $priceT }}<br><small class="{{ $sub }}">{{ $v['recurrence'] === 'once' ? __('admin.pricing_sv_once') : __('admin.pricing_sv_monthly') }}</small></td>
                        <td>
                            @if ($own !== [])
                                <ul class="m-0 ps-4">
                                    @foreach ($own as $t)
                                        <li><span class="{{ $sub }}">{{ PricingBoard::name($t) }}:</span> <b class="tabular-nums">{{ $t['price'] === null ? __('admin.pricing_sv_quote') : Index::money($t['price']) }}</b></li>
                                    @endforeach
                                </ul>
                            @else
                                <span class="{{ $sub }}">{{ __('admin.pricing_sv_one') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-bs-admin::table>
    @endif
</section>
