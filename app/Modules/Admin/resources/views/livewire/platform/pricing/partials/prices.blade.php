@php
    use App\Modules\Admin\Livewire\Platform\Pricing\Index;
    use App\Modules\Admin\Support\Pricing\PricingBoard;

    $num = fn (int $n): string => \Illuminate\Support\Number::format($n, locale: app()->getLocale());
    $firstYm = null;
    foreach ($plans as $p) {
        if (! $p['free'] && $p['yearly'] !== null) {
            $firstYm = $p['yearly'];
            break;
        }
    }
@endphp
<x-bs-admin::alert color="info" icon="ri-information" role="note">{{ __('admin.pricing_pr_info') }}</x-bs-admin::alert>

<section class="{{ $card }}" aria-labelledby="gb-pr-h">
    <div class="flex flex-wrap items-start gap-3 border-b border-border px-4 py-3">
        <div class="min-w-0 flex-[1_1_20rem]">
            <h2 id="gb-pr-h" class="{{ $h2 }}">{{ __('admin.pricing_pr_title') }}</h2>
            <p class="{{ $sub }}">{{ __('admin.pricing_pr_sub', ['m' => $firstYm ?? 12]) }}</p>
        </div>
        {{-- «Xem lãi ở Điều phối AI»: the AI console screen is not built yet (⏸ awaiting its port) --}}
    </div>
    <x-bs-admin::table>
        <caption class="sr-only">{{ __('admin.pricing_pr_caption') }}</caption>
        <thead><tr>
            <th scope="col">{{ __('admin.pricing_pr_col_plan') }}</th>
            <th scope="col" class="text-right">{{ __('admin.pricing_pr_col_month') }}</th>
            <th scope="col" class="text-right">{{ __('admin.pricing_pr_col_year') }}</th>
            <th scope="col" class="text-right">{{ __('admin.pricing_pr_col_net') }}<br><small class="font-normal">{{ __('admin.pricing_pr_col_net_sub') }}</small></th>
            <th scope="col">{{ __('admin.pricing_pr_col_floor') }}</th>
            <th scope="col" class="text-right">{{ __('admin.pricing_pr_col_cust') }}</th>
            <th scope="col">{{ __('admin.pricing_pr_col_sched') }}</th>
            <th scope="col"><span class="sr-only">{{ __('admin.pricing_actions') }}</span></th>
        </tr></thead>
        <tbody>
            @foreach ($plans as $code => $p)
                @php
                    $name = PricingBoard::name($p);
                    $free = $p['free'];
                    $price = (int) ($p['price'] ?? 0);
                    $ym = $p['yearly'] ?? 12;
                    $perY = (int) round($price * $ym / 12);
                    $fl = $p['floor'];
                    $ok = $fl === null || ($price >= $fl && $perY >= $fl);
                    $near = ! $free && $fl !== null && $ok && $perY < $fl * 1.15;
                    [$fk, $flL] = $free || $fl === null ? ['', __('admin.pricing_floor_na')] : ($ok ? ($near ? ['warn', __('admin.pricing_floor_near')] : ['ok', __('admin.pricing_floor_above')]) : ['bad', __('admin.pricing_floor_below')]);
                    $open = in_array($code, $histOpen, true);
                @endphp
                <tr wire:key="pr-{{ $code }}">
                    <th scope="row" class="border-b border-border px-3 py-3 text-left align-middle font-medium text-text-strong [tr:last-child>&]:border-0">{{ $name }}
                        @unless ($p['plan_sold'])<x-bs-admin::badge soft color="secondary">{{ __('admin.pricing_off_sale') }}</x-bs-admin::badge>@endunless</th>
                    <td class="text-right tabular-nums">{{ $free ? __('admin.pricing_free') : ($p['price'] === null ? '—' : Index::money($price)) }}</td>
                    <td class="text-right tabular-nums">{{ $free || $p['price'] === null ? '—' : Index::money($price * $ym) }}
                        @if (! $free && $p['price'] !== null)<br><small class="{{ $sub }}">{{ __('admin.pricing_pr_year_sub', ['m' => $ym, 'per' => Index::money($perY)]) }}</small>@endif</td>
                    <td class="text-right tabular-nums">{{ $free || $p['price'] === null ? '—' : Index::money($price) }}</td>
                    <td><x-bs-admin::badge soft :color="$tone[$fk]">{{ $flL }}</x-bs-admin::badge>
                        @if (! $free && $fl !== null)<br><small class="{{ $sub }} tabular-nums">{{ __('admin.pricing_pr_floor_v', ['floor' => Index::money($fl), 'retail' => Index::money(PricingBoard::retail($p['components'], $board)[0])]) }}</small>@endif</td>
                    <td class="text-right tabular-nums">{{ $num($p['customers']) }}</td>
                    <td>
                        @if ($p['pending'] !== null)
                            <x-bs-admin::badge soft color="warning"><x-bs-admin::icon name="ri-calendar-event" class="size-3.5" />{{ __('admin.pricing_pr_from', ['date' => Index::date($p['pending']['from'])]) }}</x-bs-admin::badge>
                        @else
                            <span class="{{ $sub }}">{{ __('admin.pricing_pr_none') }}</span>
                        @endif
                    </td>
                    <td>
                        <div class="flex flex-wrap justify-end gap-2">
                            @if ($canEdit && ! $free)
                                <x-bs-admin::button size="sm" variant="outline" color="neutral" wire:click="openPlanPrice({{ \Illuminate\Support\Js::from($code) }})" :aria-label="__('admin.pricing_pk_price_aria', ['name' => $name])">
                                    <x-bs-admin::icon name="ri-pencil" class="size-4" />{{ __('admin.pricing_change_price') }}
                                </x-bs-admin::button>
                            @endif
                            <x-bs-admin::button id="gb-pr-hist-{{ $code }}" size="sm" variant="ghost" color="primary" wire:click="toggleHistory({{ \Illuminate\Support\Js::from($code) }})" :aria-expanded="$open ? 'true' : 'false'" :aria-label="__('admin.pricing_pr_hist_aria', ['name' => $name])">
                                <x-bs-admin::icon name="ri-history" class="size-4" />{{ __('admin.pricing_pr_hist') }}
                            </x-bs-admin::button>
                        </div>
                    </td>
                </tr>
                @if ($open)
                    <tr wire:key="prh-{{ $code }}">
                        <td colspan="8" class="bg-surface-muted">
                            <ul class="m-0 flex list-none flex-col gap-2 p-0" aria-label="{{ __('admin.pricing_pr_hist_aria', ['name' => $name]) }}">
                                {{-- a cancelled change is not shown: with only those, the list says there is none --}}
                                @forelse (array_filter($history[$code] ?? [], fn (array $h): bool => ! $h['cancelled']) as $h)
                                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1 text-body">
                                        <span class="font-semibold tabular-nums">{{ Index::date($h['from']) }}</span>
                                        <span class="min-w-0 flex-[1_1_16rem] [overflow-wrap:anywhere]">{{ __('admin.pricing_pr_hist_line', ['price' => Index::money($h['price']), 'ym' => $h['yearly'] ?? 12, 'mode' => $h['apply_to'] === 'new_only' ? __('admin.pricing_dlg_mode_new') : __('admin.pricing_dlg_mode_renew')]) }}
                                            <small class="{{ $sub }}">· {{ $h['by'] ?? __('admin.pricing_pr_by_system') }}</small></span>
                                        <x-bs-admin::badge soft :color="$h['pending'] ? 'warning' : 'success'">{{ $h['pending'] ? __('admin.pricing_pr_sched') : __('admin.pricing_pr_applied') }}</x-bs-admin::badge>
                                        @if ($h['pending'] && $canEdit)
                                            <x-bs-admin::button size="sm" variant="ghost" color="primary" wire:click="cancelSchedule({{ \Illuminate\Support\Js::from($code) }}, {{ \Illuminate\Support\Js::from($h['price']) }}, {{ \Illuminate\Support\Js::from($h['from']) }})">{{ __('admin.pricing_pr_cancel') }}</x-bs-admin::button>
                                        @endif
                                    </li>
                                @empty
                                    <li class="{{ $sub }}">{{ __('admin.pricing_pr_hist_empty') }}</li>
                                @endforelse
                            </ul>
                        </td>
                    </tr>
                @endif
            @endforeach
        </tbody>
    </x-bs-admin::table>
</section>
