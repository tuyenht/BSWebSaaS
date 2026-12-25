@php
    use App\Modules\Admin\Livewire\Platform\Payments\Index;
    use App\Modules\Billing\Notifications\PaymentReceived;
    use App\Modules\Billing\Support\PaymentDesk;
    use Carbon\CarbonImmutable;

    $over = $thing !== null && $thing['kind'] === 'overpaid';
    $kind = $thing === null ? 'transfer' : ($thing['kind'] === 'transfer' && $thing['status'] !== 'cancelled' ? 'transfer_other' : $thing['kind']);
    $sum = $thing === null ? '' : PaymentReceived::vnd($thing['amount_vnd']);
    $chosen = $errors->first('target');
@endphp
{{-- «Xử lý»: how staff settled money that was not applied (board 4b), one way being to pay another order of the same
     customer with it (4d), greyed while no order can take it; or an excess, which can only be given back (4e). --}}
<x-bs-admin::modal model="settleOpen" size="form" :title="$thing === null ? __('admin.payments.settle') : __('admin.payments.settle_title_'.$kind, ['code' => $thing['code']])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="settle">
    @if ($thing !== null)
        <div wire:key="pay-settle-{{ $thing['key'] }}" class="flex flex-col gap-3.5" x-data>
            <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-body [&_dd]:m-0 [&_dd]:text-text [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
                @if ($over)
                    @if ($paid !== null)
                        <dt>{{ __('admin.payments.received') }}</dt>
                        <dd class="tabular-nums"><b>{{ PaymentReceived::vnd((int) $paid['received_vnd']) }}</b>{{ $paid['paid_at'] === null ? '' : ' · '.$paid['paid_at']->setTimezone(Index::ZONE)->format('d/m/Y H:i') }}</dd>
                        <dt>{{ __('admin.payments.to_pay') }}</dt><dd class="tabular-nums">{{ PaymentReceived::vnd($paid['amount_vnd']) }}</dd>
                    @endif
                    <dt>{{ __('admin.payments.over') }}</dt><dd class="tabular-nums"><b>{{ $sum }}</b></dd>
                @else
                    <dt>{{ __('admin.payments.received') }}</dt><dd class="tabular-nums"><b>{{ $sum }}</b></dd>
                    {{-- when staff recorded it, not when the bank credited it --}}
                    <dt>{{ __('admin.payments.col_at') }}</dt><dd class="tabular-nums">{{ $thing['at']->setTimezone(Index::ZONE)->format('d/m/Y H:i') }}</dd>
                @endif
                @if ($thing['reference'] !== null)<dt>{{ __('admin.payments.reference') }}</dt><dd class="font-mono">{{ $thing['reference'] }}</dd>@endif
                @unless ($over)<dt x-show="$wire.way === 'move'">{{ __('admin.payments.customer') }}</dt><dd x-show="$wire.way === 'move'">{{ $thing['customer'] }}</dd>@endunless
            </dl>

            @if ($over)
                <div class="text-body">
                    <span class="mb-1.5 block font-medium text-text-strong">{{ __('admin.payments.f_way') }}</span>
                    <p class="m-0 text-text">{{ __('admin.payments.todo_overpaid') }}</p>
                    <p class="m-0 mt-1.5 text-small text-text-muted">{{ __('admin.payments.over_only') }}</p>
                </div>
            @else
                <fieldset class="m-0 flex min-w-0 flex-col border-0 p-0">
                    <legend class="mb-1.5 p-0 text-body font-medium text-text-strong">{{ __('admin.payments.f_way') }} <span class="text-danger-text" aria-hidden="true">*</span></legend>
                    @foreach (['refund', 'move', 'dismiss'] as $value)
                        @php $off = $value === 'move' && $targets === []; @endphp
                        <label @class(['flex min-h-control items-center gap-2 text-body any-pointer-coarse:min-h-hit', 'text-text-muted' => $off, 'cursor-pointer text-text' => ! $off])>
                            <input type="radio" name="pay-way" value="{{ $value }}" wire:model="way" @if ($off) aria-describedby="pay-no-target" @endif @disabled($off) class="size-4.5 shrink-0 accent-primary-text">
                            <span>{{ __('admin.payments.way_'.$value) }}</span>
                        </label>
                    @endforeach
                </fieldset>
                @if ($targets === [])
                    <x-bs-admin::alert id="pay-no-target" color="info" icon="ri-inbox" role="status">{{ __('admin.payments.no_target', ['amount' => $sum]) }}</x-bs-admin::alert>
                @endif

                @if ($targets !== [] || $chosen !== '')
                    <div x-show="$wire.way === 'move'" x-cloak class="flex flex-col gap-3.5">
                        <fieldset id="pay-target" tabindex="-1" class="m-0 flex min-w-0 flex-col gap-2 border-0 p-0" @if ($chosen !== '') aria-describedby="pay-target-e" @endif>
                            <legend class="mb-1.5 p-0 text-body font-medium text-text-strong">{{ __('admin.payments.f_target') }} <span class="text-danger-text" aria-hidden="true">*</span></legend>
                            @foreach ($targets as $t)
                                @php $due = Index::due($t, PaymentDesk::WAITING, CarbonImmutable::now()); @endphp
                                <label wire:key="pay-target-{{ $t['ulid'] }}" class="flex min-h-hit cursor-pointer items-start gap-2.5 rounded-md border border-border p-3 text-body text-text has-[:checked]:border-primary-text">
                                    <input type="radio" name="pay-target" value="{{ $t['ulid'] }}" wire:model="target" class="mt-0.5 size-5 shrink-0 accent-primary-text">
                                    <span class="min-w-0 [overflow-wrap:anywhere]"><b class="font-mono text-text-strong">{{ $t['code'] }}</b> {{ $t['subject'].($t['term'] === null ? '' : ' · '.__('billing.order.term.'.$t['term'])) }} · <b class="text-text-strong tabular-nums">{{ PaymentReceived::vnd($t['amount_vnd']) }}</b><br><span class="text-small text-text-muted">{{ __('admin.payments.col_due') }} {{ $due['date'] }}{{ $due['note'] === '' ? '' : ' · '.$due['note'] }}</span></span>
                                </label>
                            @endforeach
                            @if ($chosen !== '')
                                <x-bs-admin::field-error id="pay-target-e">{{ $chosen }}</x-bs-admin::field-error>
                            @endif
                        </fieldset>
                        @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-moved-received', 'model' => 'receivedAt', 'type' => 'datetime-local', 'label' => __('admin.payments.f_received'), 'hint' => __('admin.payments.f_received_hint')])
                    </div>
                @endif
            @endif

            @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-settle-note', 'model' => 'note', 'type' => 'textarea', 'label' => __('admin.payments.f_note'), 'must' => false,
                'hint' => $over ? null : __('admin.payments.f_note_hint'), 'hintWhen' => "\$wire.way !== 'move'"])
            @if ($targets !== [])
                <p x-show="$wire.way === 'move'" x-cloak class="m-0 text-small text-text-muted">{{ __('admin.payments.targets_note') }}</p>
            @endif

            @if ($failure['text'] !== '')
                <x-bs-admin::alert id="pay-failure" tabindex="-1" color="danger" icon="ri-error-warning">{{ $failure['text'] }}</x-bs-admin::alert>
            @endif
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="settle" wire:loading.attr="disabled" wire:target="settle">
            <x-bs-admin::icon name="ri-check" class="size-4" wire:loading.remove wire:target="settle" />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="settle" />
            {{ __('admin.payments.settle_save') }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
