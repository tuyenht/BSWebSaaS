@php
    // The orders of a tab: a table where the list is wide, a card per order where it is not (board 1a, 1b).
    // Money can be recorded for every order not paid: what the order no longer takes (it was cancelled, or the
    // money came too late for it) waits for staff.
    $record = $mayRecord && $tab !== \App\Modules\Billing\Support\PaymentDesk::PAID;
    $now = \Carbon\CarbonImmutable::now();
    $lines = array_map(fn (array $r): array => $r + [
        'due' => \App\Modules\Admin\Livewire\Platform\Payments\Index::due($r, $tab, $now),
        'what' => $r['subject'].($r['term'] === null ? '' : ' · '.__('billing.order.term.'.$r['term'])),
        'amount' => \App\Modules\Billing\Notifications\PaymentReceived::vnd($r['amount_vnd']),
    ], $rows);
@endphp
@if ($lines === [])
    @if (trim($search) !== '')
        <x-bs-admin::list.state icon="ri-search" :title="__('admin.payments.none_found', ['q' => trim($search)])">{{ __('admin.payments.none_found_hint') }}</x-bs-admin::list.state>
    @elseif ($tab === \App\Modules\Billing\Support\PaymentDesk::WAITING)
        <x-bs-admin::list.state icon="ri-inbox" :title="__('admin.payments.none_waiting')">{{ __('admin.payments.none_waiting_hint') }}</x-bs-admin::list.state>
    @else
        <x-bs-admin::list.state icon="ri-inbox">{{ __('admin.payments.none_here') }}</x-bs-admin::list.state>
    @endif
@else
    <div class="@max-[59.9375rem]/pay:hidden">
        <x-bs-admin::table :aria-label="__($tab === \App\Modules\Billing\Support\PaymentDesk::WAITING ? 'admin.payments.waiting_title' : 'admin.payments.tab_'.$tab)">
            <thead>
                <tr>
                    <th scope="col">{{ __('admin.payments.col_code') }}</th>
                    <th scope="col">{{ __('admin.payments.col_customer') }}</th>
                    <th scope="col">{{ __('admin.payments.col_what') }}</th>
                    <th scope="col">{{ __('admin.payments.col_amount') }}</th>
                    <th scope="col">{{ __('admin.payments.col_due') }}</th>
                    <th scope="col">{{ __('admin.payments.col_status') }}</th>
                    @if ($record)<th scope="col"><span class="sr-only">{{ __('admin.actions') }}</span></th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $r)
                    <tr wire:key="pay-row-{{ $r['ulid'] }}" class="align-middle">
                        <td class="font-mono font-semibold text-text-strong">{{ $r['code'] }}</td>
                        <td class="[overflow-wrap:anywhere]"><b class="block text-text-strong">{{ $r['customer'] }}</b>{{ $r['website'] }}</td>
                        <td class="[overflow-wrap:anywhere]">{{ $r['what'] }}</td>
                        <td class="font-semibold whitespace-nowrap text-text-strong tabular-nums">{{ $r['amount'] }}</td>
                        <td>{{ $r['due']['date'] }}@if ($r['due']['note'] !== '')<br><span class="text-small text-text-muted">{{ $r['due']['note'] }}</span>@endif</td>
                        <td class="whitespace-nowrap"><x-bs-admin::badge soft :color="$r['due']['color']">{{ $r['due']['badge'] }}</x-bs-admin::badge></td>
                        @if ($record)
                            <td class="w-px text-right whitespace-nowrap">
                                <x-bs-admin::button color="primary" wire:click="openRecord('{{ $r['ulid'] }}')" :aria-label="__('admin.payments.record_for', ['code' => $r['code']])" data-guide="row-record">
                                    <x-bs-admin::icon name="ri-bank-card" class="size-4" />{{ __('admin.payments.record') }}
                                </x-bs-admin::button>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </x-bs-admin::table>
    </div>

    <ul class="m-0 grid list-none gap-3 p-0 @min-[40rem]/pay:grid-cols-2 @min-[60rem]/pay:hidden">
        @foreach ($lines as $r)
            <li wire:key="pay-card-{{ $r['ulid'] }}" class="flex min-w-0 flex-col gap-2 rounded-md border border-border bg-surface p-3.5 text-body">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <b class="font-mono text-text-strong">{{ $r['code'] }}</b>
                    <x-bs-admin::badge soft :color="$r['due']['color']">{{ $r['due']['badge'] }}</x-bs-admin::badge>
                </div>
                <span class="[overflow-wrap:anywhere]"><b class="block text-text-strong">{{ $r['customer'] }}</b>{{ $r['website'] }}</span>
                <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 [&_dd]:m-0 [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
                    <dt>{{ __('admin.payments.col_what') }}</dt><dd>{{ $r['what'] }}</dd>
                    <dt>{{ __('admin.payments.col_amount') }}</dt><dd class="font-semibold text-text-strong tabular-nums">{{ $r['amount'] }}</dd>
                    <dt>{{ __('admin.payments.col_due') }}</dt><dd>{{ $r['due']['date'] }}{{ $r['due']['note'] === '' ? '' : ' · '.$r['due']['note'] }}</dd>
                </dl>
                @if ($record)
                    <x-bs-admin::button color="primary" class="mt-auto w-full" wire:click="openRecord('{{ $r['ulid'] }}')" :aria-label="__('admin.payments.record_for', ['code' => $r['code']])" data-guide="row-record">
                        <x-bs-admin::icon name="ri-bank-card" class="size-4" />{{ __('admin.payments.record') }}
                    </x-bs-admin::button>
                @endif
            </li>
        @endforeach
    </ul>
@endif
