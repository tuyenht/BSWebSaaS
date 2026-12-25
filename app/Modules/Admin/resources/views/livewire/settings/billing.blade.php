@php
    // «Thanh toán & hóa đơn» (design board c-thanh-toan-hoa-don, parts 1, 4 and 5), inside the settings frame:
    // three tabs over one card each. The lists are tables where the card has the room and cards below it.
    // A list that could not be read is `false`: it says so with «Thử lại»; a request that never came back is
    // told the same way by bsListState (resources/js/admin-list-state.js), which keeps what was typed.
    use App\Modules\Admin\Support\Billing\OrderText;
    $tabs = array_map(static fn (string $key): array => ['key' => $key, 'label' => __('admin.bl.tab.'.$key)], \App\Modules\Admin\Livewire\Settings\Billing::TABS);
    $glyph = 'size-ic shrink-0';
    $kv = 'm-0 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 text-small [&_dt]:text-text-muted [&_dd]:m-0 [&_dd]:text-text';
    $mc = 'flex min-w-0 flex-col gap-2 rounded-md border border-border bg-surface p-3.5 text-body text-text';
    $empty = 'flex flex-col items-center gap-2 px-4 py-10 text-center text-body text-text-muted';
    $emptyIcon = 'size-[calc(2rem+var(--user-text-boost))] shrink-0 text-text-muted';
    $tones = ['open' => 'warning', 'paid' => 'success', 'expired' => 'secondary', 'cancelled' => 'secondary'];
@endphp
<div>
    <x-bs-admin::settings-shell active="billing" card="none">
        @if ($locked)
            <x-bs-admin::alert color="warning" icon="ri-lock-2" data-bl-locked>{{ __('admin.bl.locked') }}</x-bs-admin::alert>
        @else
            <x-bs-admin::kind-tabs :tabs="$tabs" :active="$tab" model="tab" panel="bl-view" :label="__('admin.bl.title')" />

            <div id="bl-view" role="tabpanel" aria-labelledby="bl-view-tab-{{ $tab }}" class="@container flex min-w-0 flex-col gap-4" wire:key="bl-{{ $tab }}"
                 x-data="bsListState(['tab', 'more', '$refresh'])"
                 x-on:bl-more.window="$nextTick(() => [...$el.querySelectorAll('[data-bl-row=\'' + $event.detail.row + '\'] a, [data-bl-row=\'' + $event.detail.row + '\']')].find((e) => e.offsetParent !== null)?.focus())"
                 x-on:bl-focus.window="$nextTick(() => document.getElementById($event.detail.id)?.focus())">
                <template x-if="failed">
                    <x-bs-admin::alert color="danger" icon="ri-wifi-off">
                        {{ __('admin.bl.load_failed') }}
                        <button type="button" class="hit-area font-semibold underline" x-on:click="retry()">{{ __('admin.list.retry') }}</button>
                    </x-bs-admin::alert>
                </template>
                <x-bs-admin::sr-live><span wire:loading.delay wire:target="tab, more, $refresh">{{ __('admin.list.loading') }}</span></x-bs-admin::sr-live>

                <x-bs-admin::card>
                    <x-slot:header><h2 class="m-0 text-lead font-semibold leading-tight text-text-strong">{{ __('admin.bl.tab.'.$tab) }}</h2></x-slot:header>

                    <div wire:loading.delay.flex wire:target="tab" class="hidden flex-col gap-2" aria-hidden="true">
                        @for ($i = 0; $i < 3; $i++)
                            <x-bs-admin::skeleton class="h-11" />
                        @endfor
                    </div>

                    <div wire:loading.delay.remove wire:target="tab" class="flex flex-col gap-4">
                        @if ($orders === false || $invoices === false || $buyer === false)
                            <x-bs-admin::alert color="danger" icon="ri-wifi-off" data-bl-failed>
                                {{ __('admin.bl.load_failed') }}
                                <button type="button" class="hit-area font-semibold underline" wire:click="$refresh">{{ __('admin.list.retry') }}</button>
                            </x-bs-admin::alert>
                        @elseif ($orders !== null)
                            @if ($orders['rows'] === [])
                                <div class="{{ $empty }}">
                                    <x-bs-admin::icon name="ri-file-list-3" :class="$emptyIcon" />
                                    <b class="text-lead text-text-strong">{{ __('admin.bl.none') }}</b>
                                    <span>{{ __('admin.bl.none_text') }}</span>
                                </div>
                            @else
                                <div class="hidden @min-[48rem]:block">
                                    <x-bs-admin::table>
                                        <thead>
                                            <tr>
                                                @foreach (['code', 'content', 'amount', 'date', 'status'] as $col)
                                                    <th scope="col">{{ __('admin.bl.col.'.$col) }}</th>
                                                @endforeach
                                                <th scope="col"><span class="sr-only">{{ __('admin.bl.col.actions') }}</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($orders['rows'] as $order)
                                                @php $state = OrderText::state($order['standing']); @endphp
                                                <tr wire:key="bl-o-{{ $order['code'] }}" data-bl-row="{{ $loop->index }}">
                                                    <td><b class="font-mono font-semibold text-text-strong">{{ $order['code'] }}</b></td>
                                                    <td class="[overflow-wrap:anywhere]">{{ OrderText::subject($order) }}</td>
                                                    <td class="whitespace-nowrap"><b class="font-semibold text-text-strong">{{ OrderText::vnd($order['amount_vnd']) }}</b></td>
                                                    <td>{{ OrderText::date($order) ?? '—' }}</td>
                                                    <td><x-bs-admin::badge soft pill :color="$tones[$state]">{{ __('admin.bl.state.'.$state) }}</x-bs-admin::badge></td>
                                                    <td>@include('admin::livewire.settings.partials.billing-open', ['order' => $order, 'state' => $state])</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </x-bs-admin::table>
                                </div>
                                <ul class="m-0 flex list-none flex-col gap-3 p-0 @min-[48rem]:hidden">
                                    @foreach ($orders['rows'] as $order)
                                        @php $state = OrderText::state($order['standing']); @endphp
                                        <li class="{{ $mc }}" wire:key="bl-oc-{{ $order['code'] }}" data-bl-row="{{ $loop->index }}">
                                            <div class="flex flex-wrap items-start justify-between gap-2">
                                                <b class="font-mono font-semibold text-text-strong">{{ $order['code'] }}</b>
                                                <x-bs-admin::badge soft pill :color="$tones[$state]">{{ __('admin.bl.state.'.$state) }}</x-bs-admin::badge>
                                            </div>
                                            <span class="[overflow-wrap:anywhere]">{{ OrderText::subject($order) }}</span>
                                            <dl class="{{ $kv }}">
                                                <dt>{{ __('admin.bl.col.amount') }}</dt><dd><b class="font-semibold text-text-strong">{{ OrderText::vnd($order['amount_vnd']) }}</b></dd>
                                                <dt>{{ __('admin.bl.col.day') }}</dt><dd>{{ OrderText::date($order) ?? '—' }}</dd>
                                            </dl>
                                            @include('admin::livewire.settings.partials.billing-open', ['order' => $order, 'state' => $state])
                                        </li>
                                    @endforeach
                                </ul>
                                @if ($orders['more'])
                                    <div class="flex justify-center">
                                        <x-bs-admin::button variant="outline" color="secondary" wire:click="more" wire:loading.attr="disabled" wire:target="more">{{ __('admin.bl.more') }}</x-bs-admin::button>
                                    </div>
                                @endif
                            @endif
                        @elseif ($invoices !== null)
                            @if ($invoices['rows'] === [])
                                <div class="{{ $empty }}">
                                    <x-bs-admin::icon name="ri-receipt" :class="$emptyIcon" />
                                    <b class="text-lead text-text-strong">{{ __('admin.bl.inv_none') }}</b>
                                    <span>{{ __('admin.bl.inv_none_text') }}</span>
                                </div>
                            @else
                                <div class="hidden @min-[56rem]:block">
                                    <x-bs-admin::table>
                                        <thead>
                                            <tr>
                                                @foreach (['number', 'order', 'kind', 'issued', 'status', 'lookup'] as $col)
                                                    <th scope="col">{{ __('admin.bl.col.'.$col) }}</th>
                                                @endforeach
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($invoices['rows'] as $row)
                                                @php $inv = $row['invoice']; $issued = $inv['status'] === 'issued'; @endphp
                                                <tr wire:key="bl-i-{{ $inv['ulid'] }}" data-bl-row="{{ $loop->index }}" tabindex="-1">
                                                    <td>@if ($issued && $inv['number'] !== null)<b class="font-mono font-semibold text-text-strong">{{ $inv['series'] }} · {{ OrderText::invoiceNumber($inv['number']) }}</b>@else — @endif</td>
                                                    <td class="font-mono">{{ $row['order_code'] }}</td>
                                                    <td>{{ OrderText::invoiceKind($inv['kind'], $row['replaces_number']) }}</td>
                                                    <td>{{ $inv['issued_at'] === null ? '—' : OrderText::day($inv['issued_at']) }}</td>
                                                    <td><x-bs-admin::badge soft pill :color="$issued ? 'success' : 'info'">{{ __($issued ? 'admin.bl.inv.issued' : 'admin.bl.inv.waiting') }}</x-bs-admin::badge></td>
                                                    <td>@includeWhen($issued, 'admin::livewire.settings.partials.billing-lookup', ['inv' => $inv])</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </x-bs-admin::table>
                                </div>
                                <ul class="m-0 flex list-none flex-col gap-3 p-0 @min-[56rem]:hidden">
                                    @foreach ($invoices['rows'] as $row)
                                        @php $inv = $row['invoice']; $issued = $inv['status'] === 'issued'; @endphp
                                        <li class="{{ $mc }}" wire:key="bl-ic-{{ $inv['ulid'] }}" data-bl-row="{{ $loop->index }}" tabindex="-1">
                                            <div class="flex flex-wrap items-start justify-between gap-2">
                                                <b class="font-mono font-semibold text-text-strong">{{ $issued && $inv['number'] !== null ? $inv['series'].' · '.OrderText::invoiceNumber($inv['number']) : '—' }}</b>
                                                <x-bs-admin::badge soft pill :color="$issued ? 'success' : 'info'">{{ __($issued ? 'admin.bl.inv.issued' : 'admin.bl.inv.waiting') }}</x-bs-admin::badge>
                                            </div>
                                            <span>{{ OrderText::invoiceKind($inv['kind'], $row['replaces_number']) }}</span>
                                            <dl class="{{ $kv }}">
                                                <dt>{{ __('admin.bl.col.order') }}</dt><dd class="font-mono">{{ $row['order_code'] }}</dd>
                                                <dt>{{ __('admin.bl.col.issued') }}</dt><dd>{{ $inv['issued_at'] === null ? '—' : OrderText::day($inv['issued_at']) }}</dd>
                                            </dl>
                                            @includeWhen($issued, 'admin::livewire.settings.partials.billing-lookup', ['inv' => $inv])
                                        </li>
                                    @endforeach
                                </ul>
                                @if ($invoices['more'])
                                    <div class="flex justify-center">
                                        <x-bs-admin::button variant="outline" color="secondary" wire:click="more" wire:loading.attr="disabled" wire:target="more">{{ __('admin.bl.inv_more') }}</x-bs-admin::button>
                                    </div>
                                @endif
                            @endif
                        @elseif ($buyer !== null)
                            @php $company = $form['buyer_kind'] === 'company'; $still = ! $mayEdit || $saving !== null; @endphp
                            @if ($saved === \App\Modules\Billing\Support\BuyerSave::SAVED)
                                <x-bs-admin::alert color="info" icon="ri-check" role="status" id="bl-result" tabindex="-1" data-bl-saved>{{ __('admin.bl.saved') }}</x-bs-admin::alert>
                            @elseif ($failure !== null)
                                <x-bs-admin::alert color="danger" icon="ri-cloud-off" id="bl-result" tabindex="-1" data-bl-not-saved>{{ $failure }}</x-bs-admin::alert>
                            @elseif ($buyer['none'] && $mayEdit && $saving === null)
                                <x-bs-admin::alert color="info" icon="ri-information" role="status">{{ __('admin.bl.buyer_first') }}</x-bs-admin::alert>
                            @elseif ($ownersAlone)
                                <x-bs-admin::alert color="info" icon="ri-lock" role="note" data-bl-owners-alone>{{ __('admin.bl.buyer_owner_only') }}</x-bs-admin::alert>
                            @endif
                            <form wire:submit="save" class="flex flex-col gap-4" novalidate>
                                <div class="grid grid-cols-1 gap-4 @min-[40rem]:grid-cols-2">
                                    <fieldset class="m-0 min-w-0 border-0 p-0" @if ($errors->has('form.buyer_kind')) aria-describedby="bl-buyer_kind-e" @endif>
                                        <legend class="mb-1.5 p-0 text-body font-medium text-text">{{ __('admin.bl.buyer_kind') }} <span class="text-danger-text" aria-hidden="true">*</span></legend>
                                        <div class="inline-flex max-w-full overflow-hidden rounded border border-border-input">
                                            @foreach (['person', 'company'] as $kind)
                                                <label class="flex min-h-control cursor-pointer items-center gap-1.5 px-3.5 py-1.5 text-body text-text any-pointer-coarse:min-h-hit has-[:checked]:bg-primary has-[:checked]:text-white has-[:disabled]:cursor-default has-[:focus-visible]:outline-2 has-[:focus-visible]:-outline-offset-4 has-[:focus-visible]:outline-current">
                                                    <input type="radio" name="bl-buyer_kind" value="{{ $kind }}" wire:model.live="form.buyer_kind" class="peer sr-only" @if ($loop->first) id="bl-buyer_kind" @endif @disabled($still)>
                                                    <x-bs-admin::icon name="ri-check" class="size-ic hidden shrink-0 peer-checked:block" />
                                                    {{ __('admin.bl.kind_'.$kind) }}
                                                </label>
                                            @endforeach
                                        </div>
                                        @error('form.buyer_kind') <x-bs-admin::field-error id="bl-buyer_kind-e" class="mt-1">{{ $message }}</x-bs-admin::field-error> @enderror
                                    </fieldset>
                                    @foreach (['buyer_name' => 'organization', ...($company ? ['tax_code' => 'off', 'address' => 'street-address'] : []), 'invoice_email' => 'email'] as $name => $auto)
                                        @php $wrong = $errors->has('form.'.$name); $hint = $name === 'buyer_name'; @endphp
                                        <div class="min-w-0" wire:key="bl-f-{{ $name }}">
                                            <label for="bl-{{ $name }}" class="mb-1.5 block text-body font-medium text-text">{{ __('admin.bl.'.$name) }} <span class="text-danger-text" aria-hidden="true">*</span></label>
                                            <input id="bl-{{ $name }}" type="{{ $name === 'invoice_email' ? 'email' : 'text' }}" wire:model.live.blur="form.{{ $name }}" required
                                                   autocomplete="{{ $name === 'buyer_name' && ! $company ? 'name' : $auto }}" @if ($name === 'tax_code') inputmode="numeric" @endif
                                                   @if ($wrong) aria-invalid="true" @endif
                                                   @if ($wrong || $hint) aria-describedby="{{ trim(($hint ? 'bl-'.$name.'-h ' : '').($wrong ? 'bl-'.$name.'-e' : '')) }}" @endif
                                                   @readonly($still) class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text read-only:bg-surface-muted {{ $name === 'tax_code' ? 'font-mono' : '' }}">
                                            @if ($hint)
                                                <p id="bl-{{ $name }}-h" class="m-0 mt-1 text-small text-text-muted">{{ __('admin.bl.buyer_name_hint') }}</p>
                                            @endif
                                            @if ($wrong) <x-bs-admin::field-error :id="'bl-'.$name.'-e'" class="mt-1">{{ $errors->first('form.'.$name) }}</x-bs-admin::field-error> @endif
                                        </div>
                                    @endforeach
                                </div>
                                @if ($mayEdit)
                                    <div class="flex flex-wrap items-center justify-end gap-2">
                                        {{-- its own element, new for each save: a poll put back on one that stayed runs beside the old one. In a background tab too: it ends by itself --}}
                                        @if ($saving !== null) <span hidden wire:key="bl-save-poll" wire:poll.2s.keep-alive="answer"></span> @endif
                                        <x-bs-admin::sr-live>{{ $saving !== null ? __('admin.bl.saving') : '' }}</x-bs-admin::sr-live>
                                        <x-bs-admin::button type="submit" color="primary" :disabled="$saving !== null" wire:loading.attr="disabled" wire:target="save">
                                            @if ($saving !== null)
                                                <x-bs-admin::icon name="ri-loader-4" class="size-ic shrink-0 animate-spin" /> {{ __('admin.bl.saving') }}
                                            @else
                                                <x-bs-admin::icon name="ri-save" :class="$glyph" /> {{ __('admin.bl.save') }}
                                            @endif
                                        </x-bs-admin::button>
                                    </div>
                                @endif
                            </form>
                        @endif
                    </div>
                </x-bs-admin::card>
            </div>
        @endif
    </x-bs-admin::settings-shell>
</div>
