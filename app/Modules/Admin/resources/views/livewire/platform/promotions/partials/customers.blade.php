@php
    use App\Modules\Admin\Support\Promotions\PromotionText;
    use Illuminate\Support\Js;

    // boards 4a and 11: the customers a promotion is for. $rows: the page of the saved list; $picked: those put on it but not saved yet
    $per = PromotionText::number($limit);
@endphp
<div class="flex flex-col gap-3">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <h2 id="km-customers-h" tabindex="-1" class="m-0 text-body font-semibold text-text">{{ __('admin.promo_list_of', ['n' => PromotionText::number($total)]) }}</h2>
        @if ($adds)
            <div class="w-full min-[600px]:max-w-90">
                <x-bs-admin::search id="km-customer-search" :label="__('admin.promo_customer_search_aria')" :placeholder="__('admin.promo_customer_search')" maxlength="100" wire:model.live.debounce.300ms="customerSearch" />
                @if (trim($customerSearch) !== '')
                    @if ($found !== [])
                    <ul class="m-0 flex list-none flex-col p-0">
                        @foreach ($found as $ulid => $customer)
                            <li wire:key="km-f-{{ $ulid }}" class="flex items-center justify-between gap-2 border-b border-border py-2">
                                <span class="min-w-0 text-body [overflow-wrap:anywhere]"><b class="block text-text-strong">{{ $customer['name'] }}</b><span class="text-caption text-text-muted">{{ $customer['email'] }}</span></span>
                                <x-bs-admin::button variant="outline" color="secondary" class="shrink-0" wire:click="addCustomer({{ Js::from((string) $ulid) }})" aria-label="{{ __('admin.promo_add_customer', ['name' => $customer['name']]) }}">
                                    <x-bs-admin::icon name="ri-add" class="size-[1.15em] shrink-0" /><span>{{ __('admin.promo_add') }}</span>
                                </x-bs-admin::button>
                            </li>
                        @endforeach
                    </ul>
                    @endif
                    @if ($foundMore || $found === [])
                        <p class="m-0 mt-1.5 text-caption text-text-muted" role="status">{{ $foundMore ? __('admin.promo_customer_more') : __('admin.promo_customer_none') }}</p>
                    @endif
                @endif
            </div>
        @endif
    </div>
    @isset($refused['customers'])
        <x-bs-admin::alert color="danger">{{ $refused['customers'] }}</x-bs-admin::alert>
    @endisset
    @if ($rows !== [] || $picked !== [])
        <table class="w-full border-collapse text-body [&_td]:border-b [&_td]:border-border [&_td]:p-3 [&_td]:align-middle [&_th]:border-b [&_th]:border-border [&_th]:px-3 [&_th]:py-2.5 [&_th]:text-start [&_th]:text-caption [&_th]:font-semibold [&_th]:text-text-muted">
            <thead><tr>
                <th scope="col">{{ __('admin.promo_col_customer') }}</th><th scope="col">{{ __('admin.promo_col_used') }}</th><th scope="col"><span class="sr-only">{{ __('admin.promo_remove') }}</span></th>
            </tr></thead>
            <tbody>
                @foreach ([...array_map(fn (string $u, array $c): array => ['ulid' => $u, 'used' => 0, ...$c], array_map(strval(...), array_keys($picked)), $picked), ...$rows] as $customer)
                    <tr wire:key="km-u-{{ $customer['ulid'] }}">
                        <td class="[overflow-wrap:anywhere]"><b class="block text-text-strong">{{ $customer['name'] }}</b>{{ $customer['email'] }}</td>
                        <td class="tabular-nums">{{ PromotionText::number($customer['used']) }} / {{ $per }}</td>
                        <td class="text-end">
                            @if ($customer['used'] > 0)
                                <x-bs-admin::badge :soft="true" color="secondary">{{ __('admin.promo_used_kept') }}</x-bs-admin::badge>
                            @elseif ($removes)
                                <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="removeCustomer({{ Js::from($customer['ulid']) }})" aria-label="{{ __('admin.promo_remove_customer', ['name' => $customer['name']]) }}">
                                    <x-bs-admin::icon name="ri-user-unfollow" class="size-[1.15em] shrink-0" /><span>{{ __('admin.promo_remove') }}</span>
                                </x-bs-admin::button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @include('admin::livewire.platform.promotions.partials.pager', ['back' => $listTrail !== [], 'forward' => $listNext !== null, 'previous' => 'previousCustomers', 'following' => 'nextCustomers', 'label' => __('admin.promo_accounts')])
    @isset($refused['gone'])
        <x-bs-admin::field-error>{{ $refused['gone'] }}</x-bs-admin::field-error>
    @endisset
</div>
