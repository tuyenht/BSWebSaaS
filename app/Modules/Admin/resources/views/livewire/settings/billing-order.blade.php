@php
    // One order (design board c-thanh-toan-hoa-don, parts 2 and 3), inside the settings frame: what became of it
    // or how to pay it, beside its lines; one under the other where there is no room for both.
    use App\Modules\Admin\Support\Billing\OrderText;
    $tones = ['open' => 'warning', 'paid' => 'success', 'expired' => 'secondary', 'cancelled' => 'secondary'];
    $pair = 'flex items-baseline justify-between gap-3';
    $h = 'm-0 text-lead font-semibold leading-tight text-text-strong';
@endphp
<div>
    <x-bs-admin::settings-shell active="billing" card="none" below>
        @if ($locked)
            <x-bs-admin::alert color="warning" icon="ri-lock-2" data-bl-locked>{{ __('admin.bl.locked') }}</x-bs-admin::alert>
        @else
            @php $due = OrderText::day($order['expires_at']); @endphp
            <div class="@container flex min-w-0 flex-col gap-4" data-bl-standing="{{ $standing }}">
                {{-- Where to send money is on the screen: ask again every 30 s, and on coming back to the tab when it
                     is that long ago (a phone goes to the bank's app and back). Never while the tab is hidden. --}}
                @if ($pays)
                    <span hidden wire:key="bl-order-ask" data-bl-ask
                          x-data="{
                              asked: Date.now(), timer: null,
                              init() { this.timer = setInterval(() => this.ask(), 5000) },
                              destroy() { clearInterval(this.timer) },
                              ask() {
                                  if (document.hidden || ! navigator.onLine || Date.now() - this.asked < 30000) { return }
                                  this.asked = Date.now();
                                  this.$wire.$refresh();
                              },
                          }" x-on:visibilitychange.document="ask()" x-on:online.window="ask()"></span>
                @endif
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="m-0 flex flex-wrap items-center gap-2 text-[calc(1.25rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong">
                            <span>{{ __('admin.bl.order') }} <span class="font-mono">{{ $order['code'] }}</span></span>
                            <x-bs-admin::badge soft pill :color="$tones[$chip]">{{ __('admin.bl.state.'.$chip) }}</x-bs-admin::badge>
                        </h2>
                        <p class="m-0 mt-1 text-small text-text-muted [overflow-wrap:anywhere]">{{ OrderText::subject($order) }} · {{ __('admin.bl.made', ['date' => OrderText::day($order['created_at'])]) }}@if ($pays) · <b class="font-semibold">{{ __('admin.bl.due', ['date' => $due]) }}</b>@endif</p>
                    </div>
                    <x-bs-admin::button :href="route('admin.billing.index')" variant="outline" color="secondary">
                        <x-bs-admin::icon name="ri-arrow-left" class="size-ic shrink-0" /> {{ __('admin.bl.back') }}
                    </x-bs-admin::button>
                </div>

                <div class="grid grid-cols-1 items-start gap-4 @min-[56rem]:grid-cols-2">
                    <div class="flex min-w-0 flex-col gap-4">
                        @switch ($standing)
                            @case ('today')
                                <x-bs-admin::alert color="warning" icon="ri-alarm-warning" role="status"><b>{{ __('admin.bl.today', ['date' => $due]) }}</b> {{ __('admin.bl.today_text', ['time' => OrderText::time($order['expires_at'])]) }}</x-bs-admin::alert>
                                @break
                            @case ('late')
                                <x-bs-admin::alert color="warning" icon="ri-time" role="status"><b>{{ __('admin.bl.late', ['date' => $due]) }}</b> {{ __(OrderText::wholeDay($lateUntil) ? 'admin.bl.late_text' : 'admin.bl.late_text_hour', ['time' => OrderText::time($lateUntil), 'date' => OrderText::day($lateUntil)]) }}</x-bs-admin::alert>
                                @break
                            @case ('checking')
                                <x-bs-admin::alert color="info" icon="ri-search-eye" role="status"><b>{{ __('admin.bl.late', ['date' => $due]) }}</b> {{ __('admin.bl.checking_text', ['date' => OrderText::day($lateUntil->addDay())]) }}</x-bs-admin::alert>
                                @break
                            @case ('late_open')
                                <x-bs-admin::alert color="warning" icon="ri-time" role="status"><b>{{ __('admin.bl.late', ['date' => $due]) }}</b></x-bs-admin::alert>
                                @break
                            @case ('paid')
                                <x-bs-admin::alert color="info" icon="ri-checkbox-circle" role="status"><b>{{ __('admin.bl.paid') }}</b> {{ __('billing.mail.paid_received', ['amount' => OrderText::vnd($order['received_vnd'] ?? $order['amount_vnd']), 'code' => $order['code']]) }}</x-bs-admin::alert>
                                @break
                            @case ('overpaid')
                                <x-bs-admin::alert color="info" icon="ri-coins" role="status"><b>{{ __('admin.bl.overpaid', ['amount' => OrderText::vnd($order['overpaid_vnd'])]) }}</b> {{ __($order['purpose'] === 'service' ? 'admin.bl.overpaid_text_service' : 'admin.bl.overpaid_text') }}</x-bs-admin::alert>
                                @break
                            @case ('expired')
                            @case ('cancelled')
                                <x-bs-admin::alert color="info" icon="ri-close-circle" role="status"><b>{{ __('admin.bl.over_'.$standing) }}</b> {{ __('admin.bl.over_text') }}</x-bs-admin::alert>
                                @break
                        @endswitch

                        @if ($pays)
                            <x-bs-admin::card>
                                <x-slot:header><h3 class="{{ $h }}">{{ __('admin.bl.transfer') }}</h3></x-slot:header>
                                @if ($transfer === [])
                                    <x-bs-admin::alert color="warning" icon="ri-information" role="status" data-bl-no-account>{{ __('admin.bl.no_account') }}</x-bs-admin::alert>
                                @else
                                    <div class="flex flex-wrap items-start gap-4">
                                        <figure class="m-0 flex w-[10.5rem] shrink-0 flex-col items-center gap-1.5 rounded-md border border-border bg-white p-2">
                                            <img src="{{ $qr }}" width="150" height="150" alt="{{ __('admin.bl.qr_alt', ['amount' => OrderText::vnd($order['amount_vnd']), 'code' => $order['code']]) }}">
                                            <figcaption class="text-center text-caption text-gray-900">{{ __('admin.bl.qr_hint') }}</figcaption>
                                        </figure>
                                        <div class="min-w-0 flex-[1_1_16.25rem]">
                                            @foreach ($transfer as $row)
                                                @include('admin::livewire.settings.partials.billing-copy', ['label' => __('admin.bl.to.'.$row['key']), 'value' => $row['value'], 'copy' => $row['copy'], 'mono' => $row['mono']])
                                            @endforeach
                                        </div>
                                    </div>
                                    @php [$before, $after] = [...explode('|', __('admin.bl.content_note', ['content' => '|']), 2), '']; @endphp
                                    <x-bs-admin::alert color="warning" icon="ri-edit-2" role="status" class="mt-4">{{ $before }}<b class="font-mono [overflow-wrap:anywhere]">{{ $transfer[4]['value'] }}</b>{{ $after }} {{ __('billing.mail.owed_confirm') }}</x-bs-admin::alert>
                                @endif
                            </x-bs-admin::card>
                        @endif
                    </div>

                    <x-bs-admin::card class="min-w-0">
                        <x-slot:header><h3 class="{{ $h }}">{{ __('admin.bl.lines') }}</h3></x-slot:header>
                        <div class="@container">
                        <div class="hidden @min-[26rem]:block">
                        <x-bs-admin::table>
                            <thead>
                                <tr>
                                    @foreach (['item', 'qty', 'unit', 'discount', 'net'] as $col)
                                        <th scope="col">{{ __('admin.bl.col.'.$col) }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($lines as $line)
                                    <tr>
                                        <td class="[overflow-wrap:anywhere]">{{ $line['label'] }}</td>
                                        <td>{{ $line['quantity'] }}</td>
                                        <td class="whitespace-nowrap">{{ OrderText::vnd($line['unit_price_vnd']) }}</td>
                                        <td class="whitespace-nowrap">{{ $line['discount_vnd'] > 0 ? OrderText::vnd($line['discount_vnd']) : '—' }}</td>
                                        <td class="whitespace-nowrap">{{ OrderText::vnd($line['net_vnd']) }}</td>
                                    </tr>
                                @endforeach
                                <tr><td colspan="4">{{ __('admin.bl.net') }}</td><td class="whitespace-nowrap">{{ OrderText::vnd($order['net_vnd']) }}</td></tr>
                                <tr>
                                    <td colspan="4">{{ $rate === null ? __('admin.bl.vat') : __('admin.bl.vat_rate', ['rate' => $rate]) }} <span class="text-small text-text-muted">{{ __('admin.bl.vat_hint') }}</span></td>
                                    <td class="whitespace-nowrap">{{ OrderText::vnd($order['vat_vnd']) }}</td>
                                </tr>
                                <tr class="font-semibold text-text-strong"><td colspan="4">{{ __('admin.bl.total') }}</td><td class="whitespace-nowrap">{{ OrderText::vnd($order['amount_vnd']) }}</td></tr>
                            </tbody>
                        </x-bs-admin::table>
                        </div>
                        {{-- where five columns do not fit: the same figures, each amount at the end of its own line --}}
                        <ul class="m-0 flex list-none flex-col p-0 @min-[26rem]:hidden" data-bl-lines>
                            @foreach ($lines as $line)
                                <li class="border-b border-border py-2.5">
                                    <div class="{{ $pair }}"><span class="min-w-0 [overflow-wrap:anywhere]">{{ $line['label'] }}</span><span class="shrink-0 whitespace-nowrap">{{ OrderText::vnd($line['net_vnd']) }}</span></div>
                                    <div class="mt-1 text-small text-text-muted">{{ __('admin.bl.col.qty') }} {{ $line['quantity'] }} · {{ __('admin.bl.col.unit') }} {{ OrderText::vnd($line['unit_price_vnd']) }} · {{ __('admin.bl.col.discount') }} {{ $line['discount_vnd'] > 0 ? OrderText::vnd($line['discount_vnd']) : '—' }}</div>
                                </li>
                            @endforeach
                            <li class="{{ $pair }} border-b border-border py-2.5"><span>{{ __('admin.bl.net') }}</span><span class="shrink-0 whitespace-nowrap">{{ OrderText::vnd($order['net_vnd']) }}</span></li>
                            <li class="{{ $pair }} border-b border-border py-2.5">
                                <span class="min-w-0">{{ $rate === null ? __('admin.bl.vat') : __('admin.bl.vat_rate', ['rate' => $rate]) }} <span class="text-small text-text-muted">{{ __('admin.bl.vat_hint') }}</span></span>
                                <span class="shrink-0 whitespace-nowrap">{{ OrderText::vnd($order['vat_vnd']) }}</span>
                            </li>
                            <li class="{{ $pair }} py-2.5 font-semibold text-text-strong"><span>{{ __('admin.bl.total') }}</span><span class="shrink-0 whitespace-nowrap">{{ OrderText::vnd($order['amount_vnd']) }}</span></li>
                        </ul>
                        </div>
                        @if ($pays)
                            <p class="m-0 mt-2.5 text-small text-text-muted">{{ __('admin.bl.invoice_after') }}</p>
                        @endif
                    </x-bs-admin::card>
                </div>
            </div>
        @endif
    </x-bs-admin::settings-shell>
</div>
