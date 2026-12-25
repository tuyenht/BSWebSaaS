@php
    use App\Modules\Admin\Support\Promotions\PromotionText;

    // board 14a–14c: the uses of a promotion that stand (an order cancelled gives its use back, so it is not one), 20 a page
    $orders = array_map(PromotionText::order(...), $uses);
    $none = $uses === [] && $usesTrail === [];
@endphp
<section class="@container/ku flex min-w-0 flex-col gap-3 rounded-md border border-border bg-surface p-4 shadow-card" aria-labelledby="km-uses-h">
    <h2 id="km-uses-h" class="m-0 text-body font-semibold text-text">{{ $none ? __('admin.promo_uses') : __('admin.promo_uses_n', ['n' => PromotionText::number($row['used_count'])]) }}</h2>
    @if ($none)
        <div class="flex flex-col items-center gap-2 px-4 py-10 text-center text-body text-text-muted">
            <x-bs-admin::icon name="ri-coupon-3" class="size-8" />
            <b class="text-text-strong">{{ __('admin.promo_uses_empty') }}</b>
            {{-- one that has ended takes no order with its code any more --}}
            @unless (in_array($row['state'], ['stopped', 'over'], true)) <span>{{ __('admin.promo_uses_empty_text') }}</span> @endunless
        </div>
    @else
        <table class="hidden w-full border-collapse text-body @min-[44rem]/ku:table [&_td]:border-b [&_td]:border-border [&_td]:p-3 [&_td]:align-middle [&_th]:border-b [&_th]:border-border [&_th]:px-3 [&_th]:py-2.5 [&_th]:text-start [&_th]:text-caption [&_th]:font-semibold [&_th]:text-text-muted">
            <thead><tr>
                @foreach (['customer', 'order', 'off', 'back', 'state'] as $col)
                    <th scope="col">{{ __('admin.promo_use_'.$col) }}</th>
                @endforeach
            </tr></thead>
            <tbody>
                @foreach ($uses as $at => $use)
                    <tr wire:key="km-w-{{ $use['ulid'] }}">
                        <td class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $use['customer_name'] }}</td>
                        <td class="font-mono">{{ $use['order_code'] }}</td>
                        <td class="tabular-nums">{{ PromotionText::money($use['discount_vnd']) }}</td>
                        <td class="tabular-nums">{{ PromotionText::money($use['taken_back_vnd']) }}</td>
                        <td><x-bs-admin::badge :soft="true" :color="$orders[$at]['tone']">{{ $orders[$at]['words'] }}</x-bs-admin::badge></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <ul class="m-0 flex list-none flex-col gap-3 p-0 @min-[44rem]/ku:hidden">
            @foreach ($uses as $at => $use)
                <li wire:key="km-v-{{ $use['ulid'] }}" class="flex flex-col gap-1.5 rounded-md border border-border bg-surface p-3.5 text-body">
                    <div class="flex items-start justify-between gap-2">
                        <b class="min-w-0 text-text-strong [overflow-wrap:anywhere]">{{ $use['customer_name'] }}</b>
                        <x-bs-admin::badge :soft="true" :color="$orders[$at]['tone']" class="shrink-0">{{ $orders[$at]['words'] }}</x-bs-admin::badge>
                    </div>
                    <span class="font-mono">{{ $use['order_code'] }}</span>
                    <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 [&_dd]:m-0 [&_dd]:font-semibold [&_dt]:text-text-muted">
                        <dt>{{ __('admin.promo_use_off') }}</dt><dd>{{ PromotionText::money($use['discount_vnd']) }}</dd>
                        <dt>{{ __('admin.promo_use_back') }}</dt><dd>{{ PromotionText::money($use['taken_back_vnd']) }}</dd>
                    </dl>
                </li>
            @endforeach
        </ul>
        @include('admin::livewire.platform.promotions.partials.pager', ['back' => $usesTrail !== [], 'forward' => $usesNext !== null, 'previous' => 'previousUses', 'following' => 'nextUses', 'label' => __('admin.promo_uses')])
    @endif
</section>
