@php
    use App\Modules\Admin\Livewire\Platform\Payments\Index;
    use App\Modules\Billing\Notifications\PaymentReceived;

    // What waits for staff (board 4a): an excess, money not applied to its order, and a paid order whose
    // customer's invoice details could not be read, put right with «Sửa thông tin» (board 4f).
    $lines = array_map(function (array $r): array {
        $kind = $r['kind'] === 'transfer' && $r['status'] !== 'cancelled' ? 'transfer_other' : $r['kind'];

        return $r + [
            'color' => ['overpaid' => 'warning', 'buyer_details' => 'info'][$kind] ?? 'danger',
            'badge' => __('admin.payments.kind_'.$kind),
            'todo' => __('admin.payments.todo_'.$r['kind']),
            'sum' => PaymentReceived::vnd($r['amount_vnd']),
            'when' => $r['at']->setTimezone(Index::ZONE)->format('d/m H:i'),
        ];
    }, $rows);
@endphp
@if ($lines === [])
    <x-bs-admin::list.state icon="ri-check-double" :title="__('admin.payments.none_review')">{{ __('admin.payments.none_review_hint') }}</x-bs-admin::list.state>
@else
    <div class="@max-[59.9375rem]/pay:hidden">
        <x-bs-admin::table :aria-label="__('admin.payments.tab_review')">
            <thead>
                <tr>
                    <th scope="col">{{ __('admin.payments.col_thing') }}</th>
                    <th scope="col">{{ __('admin.payments.col_order') }}</th>
                    <th scope="col">{{ __('admin.payments.col_amount') }}</th>
                    <th scope="col">{{ __('admin.payments.col_at') }}</th>
                    @if ($mayRecord)<th scope="col"><span class="sr-only">{{ __('admin.actions') }}</span></th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $r)
                    <tr wire:key="pay-thing-{{ $r['key'] }}" class="align-middle">
                        <td><x-bs-admin::badge soft :color="$r['color']">{{ $r['badge'] }}</x-bs-admin::badge><br>{{ $r['todo'] }}</td>
                        <td class="[overflow-wrap:anywhere]"><b class="block font-mono text-text-strong">{{ $r['code'] }}</b>{{ $r['customer'] }}</td>
                        <td class="[overflow-wrap:anywhere] tabular-nums">@include('admin::livewire.platform.payments.partials.sum')</td>
                        <td class="whitespace-nowrap tabular-nums">{{ $r['when'] }}</td>
                        @if ($mayRecord)
                            <td class="w-px text-right whitespace-nowrap">
                                @if ($r['kind'] === 'buyer_details')
                                    <x-bs-admin::button variant="outline" color="secondary" wire:click="openBuyer('{{ $r['key'] }}')" :aria-label="__('admin.payments.buyer_for', ['code' => $r['code']])">
                                        <x-bs-admin::icon name="ri-edit" class="size-4" />{{ __('admin.payments.buyer_edit') }}
                                    </x-bs-admin::button>
                                @else
                                    <x-bs-admin::button variant="outline" color="secondary" wire:click="openSettle('{{ $r['key'] }}')" :aria-label="__('admin.payments.settle_for', ['code' => $r['code']])">
                                        <x-bs-admin::icon name="ri-arrow-right" class="size-4" />{{ __('admin.payments.settle') }}
                                    </x-bs-admin::button>
                                @endif
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </x-bs-admin::table>
    </div>

    <ul class="m-0 grid list-none gap-3 p-0 @min-[40rem]/pay:grid-cols-2 @min-[60rem]/pay:hidden">
        @foreach ($lines as $r)
            <li wire:key="pay-thing-card-{{ $r['key'] }}" class="flex min-w-0 flex-col gap-2 rounded-md border border-border bg-surface p-3.5 text-body">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <b class="font-mono text-text-strong">{{ $r['code'] }}</b>
                    <x-bs-admin::badge soft :color="$r['color']">{{ $r['badge'] }}</x-bs-admin::badge>
                </div>
                <span class="[overflow-wrap:anywhere]"><b class="block text-text-strong">{{ $r['customer'] }}</b>{{ $r['todo'] }}</span>
                <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 [&_dd]:m-0 [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
                    <dt>{{ __('admin.payments.col_amount') }}</dt><dd class="tabular-nums">@include('admin::livewire.platform.payments.partials.sum')</dd>
                    <dt>{{ __('admin.payments.col_at') }}</dt><dd class="tabular-nums">{{ $r['when'] }}</dd>
                </dl>
                @if ($mayRecord && $r['kind'] === 'buyer_details')
                    <x-bs-admin::button variant="outline" color="secondary" class="mt-auto w-full" wire:click="openBuyer('{{ $r['key'] }}')" :aria-label="__('admin.payments.buyer_for', ['code' => $r['code']])">
                        <x-bs-admin::icon name="ri-edit" class="size-4" />{{ __('admin.payments.buyer_edit') }}
                    </x-bs-admin::button>
                @elseif ($mayRecord)
                    <x-bs-admin::button variant="outline" color="secondary" class="mt-auto w-full" wire:click="openSettle('{{ $r['key'] }}')" :aria-label="__('admin.payments.settle_for', ['code' => $r['code']])">
                        <x-bs-admin::icon name="ri-arrow-right" class="size-4" />{{ __('admin.payments.settle') }}
                    </x-bs-admin::button>
                @endif
            </li>
        @endforeach
    </ul>
@endif
