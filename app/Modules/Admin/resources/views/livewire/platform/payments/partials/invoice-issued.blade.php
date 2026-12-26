{{-- The invoices issued, newest first: a table where the list is wide, a card per invoice where it is not (board 5f, 5g, 5n). A row takes the focus when «Xem thêm hóa đơn» brought it. --}}
@if ($rows === [] && $found !== '')
    <x-bs-admin::list.state icon="ri-search" class="[overflow-wrap:anywhere]" :title="__('admin.payments.inv_not_found', ['q' => $found])">{{ __('admin.payments.inv_not_found_hint') }}
        <button type="button" wire:click="clearSearch" class="hit-area inline-flex min-h-control items-center font-semibold underline any-pointer-coarse:min-h-hit">{{ __('admin.payments.inv_search_clear') }}</button>
    </x-bs-admin::list.state>
@elseif ($rows === [])
    <x-bs-admin::list.state icon="ri-file-list-3" :title="__('admin.payments.inv_issued_none')">{{ __('admin.payments.inv_issued_none_hint') }}</x-bs-admin::list.state>
@else
    <div class="@max-[59.9375rem]/pay:hidden">
        <x-bs-admin::table menus :aria-label="__('admin.payments.inv_group_issued')">
            <thead>
                <tr>
                    <th scope="col">{{ __('admin.bl.col.kind') }}</th>
                    <th scope="col">{{ __('admin.bl.col.number') }}</th>
                    <th scope="col">{{ __('admin.payments.col_order') }}</th>
                    <th scope="col">{{ __('admin.payments.col_amount') }}</th>
                    <th scope="col">{{ __('admin.bl.col.issued') }}</th>
                    <th scope="col">{{ __('admin.bl.col.lookup') }}</th>
                    @if ($mayWrite)<th scope="col"><span class="sr-only">{{ __('admin.actions') }}</span></th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $r)
                    <tr wire:key="inv-row-{{ $r['ulid'] }}" id="inv-line-{{ $loop->index }}" tabindex="-1" class="align-middle">
                        <td class="[overflow-wrap:anywhere]">{{ $r['kind'] }}@if ($r['change'] !== '')<br><span class="text-small text-text-muted tabular-nums">@include('admin::livewire.platform.payments.partials.invoice-parts', ['text' => $r['change']])</span>@endif</td>
                        <td><b class="font-mono text-text-strong"><span class="inline-block">{{ $r['series'] }}</span> <span class="inline-block">{{ $r['number'] }}</span></b></td>
                        <td class="[overflow-wrap:anywhere]"><b class="block font-mono text-text-strong">{{ $r['code'] }}</b>{{ $r['buyer'] }}</td>
                        <td class="font-semibold whitespace-nowrap text-text-strong tabular-nums">{{ $r['amount'] }}</td>
                        <td class="tabular-nums">{{ $r['at'] }}</td>
                        <td>@include('admin::livewire.platform.payments.partials.invoice-lookup', ['wide' => false])</td>
                        @if ($mayWrite)
                            <td class="w-px whitespace-nowrap">@include('admin::livewire.platform.payments.partials.invoice-issued-actions', ['on' => 'row'])</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </x-bs-admin::table>
    </div>

    <ul class="m-0 grid list-none gap-3 p-0 @min-[40rem]/pay:grid-cols-2 @min-[60rem]/pay:hidden">
        @foreach ($rows as $r)
            <li wire:key="inv-card-{{ $r['ulid'] }}" id="inv-card-{{ $loop->index }}" tabindex="-1" class="flex min-w-0 flex-col gap-2 rounded-md border border-border bg-surface p-3.5 text-body">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <b class="min-w-0 text-text-strong [overflow-wrap:anywhere]">{{ $r['kind'] }}</b>
                    <span class="font-mono">{{ $r['number'] }}</span>
                </div>
                @if ($r['change'] !== '')<span class="text-small text-text-muted tabular-nums">@include('admin::livewire.platform.payments.partials.invoice-parts', ['text' => $r['change']])</span>@endif
                <span class="[overflow-wrap:anywhere]"><b class="font-mono text-text-strong">{{ $r['code'] }}</b> {{ $r['buyer'] }}</span>
                <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 [&_dd]:m-0 [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
                    <dt>{{ __('admin.payments.col_amount') }}</dt><dd class="font-semibold text-text-strong tabular-nums">{{ $r['amount'] }}</dd>
                    <dt>{{ __('admin.bl.col.issued') }}</dt><dd class="tabular-nums">{{ $r['at'] }}</dd>
                    <dt>{{ __('admin.bl.col.lookup') }}</dt><dd>@include('admin::livewire.platform.payments.partials.invoice-lookup', ['wide' => true])</dd>
                </dl>
                @if ($mayWrite)
                    <div class="mt-auto">@include('admin::livewire.platform.payments.partials.invoice-issued-actions', ['on' => 'card'])</div>
                @endif
            </li>
        @endforeach
    </ul>
@endif
