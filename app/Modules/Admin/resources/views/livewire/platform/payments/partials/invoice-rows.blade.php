{{-- The invoices to issue: a table where the list is wide, a card per invoice where it is not (board 5a, 5b). --}}
@if ($rows === [])
    <x-bs-admin::list.state icon="ri-file-check" :title="__('admin.payments.inv_none')">{{ __('admin.payments.inv_none_hint') }}</x-bs-admin::list.state>
@else
    <div class="@max-[59.9375rem]/pay:hidden">
        <x-bs-admin::table :aria-label="__('admin.payments.inv_title')">
            <thead>
                <tr>
                    <th scope="col">{{ __('admin.payments.inv_col_invoice') }}</th>
                    <th scope="col">{{ __('admin.payments.col_order') }}</th>
                    <th scope="col">{{ __('admin.payments.col_amount') }}</th>
                    <th scope="col">{{ __('admin.payments.inv_col_waited') }}</th>
                    <th scope="col">{{ __('admin.payments.col_status') }}</th>
                    @if ($mayWrite)<th scope="col"><span class="sr-only">{{ __('admin.actions') }}</span></th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $r)
                    <tr wire:key="inv-row-{{ $r['ulid'] }}" class="align-middle">
                        <td class="[overflow-wrap:anywhere]">{{ $r['kind'] }}@if ($r['change'] !== '')<br><span class="text-small text-text-muted tabular-nums">@include('admin::livewire.platform.payments.partials.invoice-parts', ['text' => $r['change']])</span>@endif</td>
                        <td class="[overflow-wrap:anywhere]"><b class="block font-mono text-text-strong">{{ $r['code'] }}</b>{{ $r['buyer'] }}</td>
                        <td class="font-semibold whitespace-nowrap text-text-strong tabular-nums">{{ $r['amount'] }}</td>
                        <td class="tabular-nums">@include('admin::livewire.platform.payments.partials.invoice-parts', ['text' => $r['waited']])</td>
                        <td><x-bs-admin::badge soft :color="$r['color']">{{ $r['badge'] }}</x-bs-admin::badge>@if ($r['why'] !== '')<br><span class="text-small text-text-muted">{{ $r['why'] }}</span>@endif</td>
                        @if ($mayWrite)
                            <td class="w-px whitespace-nowrap">
                                <div class="flex flex-col items-stretch gap-1.5">
                                    @include('admin::livewire.platform.payments.partials.invoice-actions', ['wide' => false])
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </x-bs-admin::table>
    </div>

    <ul class="m-0 grid list-none gap-3 p-0 @min-[40rem]/pay:grid-cols-2 @min-[60rem]/pay:hidden">
        @foreach ($rows as $r)
            <li wire:key="inv-card-{{ $r['ulid'] }}" class="flex min-w-0 flex-col gap-2 rounded-md border border-border bg-surface p-3.5 text-body">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <b class="min-w-0 text-text-strong [overflow-wrap:anywhere]">{{ $r['kind'] }}</b>
                    <x-bs-admin::badge soft :color="$r['color']">{{ $r['badge'] }}</x-bs-admin::badge>
                </div>
                @if ($r['change'] !== '')<span class="text-small text-text-muted tabular-nums">@include('admin::livewire.platform.payments.partials.invoice-parts', ['text' => $r['change']])</span>@endif
                <span class="[overflow-wrap:anywhere]"><b class="block font-mono text-text-strong">{{ $r['code'] }}</b>{{ $r['buyer'] }}</span>
                <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 [&_dd]:m-0 [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
                    <dt>{{ __('admin.payments.col_amount') }}</dt><dd class="font-semibold text-text-strong tabular-nums">{{ $r['amount'] }}</dd>
                    <dt>{{ __('admin.payments.inv_col_waited') }}</dt><dd class="tabular-nums">@include('admin::livewire.platform.payments.partials.invoice-parts', ['text' => $r['waited']])</dd>
                    @if ($r['why'] !== '')<dt>{{ __('admin.payments.inv_why') }}</dt><dd>{{ $r['why'] }}</dd>@endif
                </dl>
                @if ($mayWrite)
                    <div class="mt-auto flex flex-col gap-2">
                        @include('admin::livewire.platform.payments.partials.invoice-actions', ['wide' => true])
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
@endif
