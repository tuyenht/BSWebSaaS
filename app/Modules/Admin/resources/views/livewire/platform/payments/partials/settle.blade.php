@php
    use App\Modules\Admin\Livewire\Platform\Payments\Index;
    use App\Modules\Billing\Notifications\PaymentReceived;

    $over = $thing !== null && $thing['kind'] === 'overpaid';
    $kind = $thing === null ? 'transfer' : ($thing['kind'] === 'transfer' && $thing['status'] !== 'cancelled' ? 'transfer_other' : $thing['kind']);
    $ways = $over ? ['refund' => __('admin.payments.todo_overpaid')] : ['refund' => __('admin.payments.way_refund'), 'dismiss' => __('admin.payments.way_dismiss')];
@endphp
{{-- «Xử lý» (board 4b): how staff settled money that was not applied, or an excess. Paying another order of the
     same customer with it is done from that order, with the same bank reference (ConfirmPayment). --}}
<x-bs-admin::modal model="settleOpen" size="md" :title="$thing === null ? __('admin.payments.settle') : __('admin.payments.settle_title_'.$kind, ['code' => $thing['code']])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="settle">
    @if ($thing !== null)
        <div wire:key="pay-settle-{{ $thing['key'] }}" class="flex flex-col gap-3.5" x-data>
            <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-body [&_dd]:m-0 [&_dd]:text-text [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
                <dt>{{ __($over ? 'admin.payments.kind_overpaid' : 'admin.payments.received') }}</dt>
                <dd class="tabular-nums"><b>{{ PaymentReceived::vnd($thing['amount_vnd']) }}</b></dd>
                {{-- when staff recorded it, not when the bank credited it --}}
                <dt>{{ __('admin.payments.col_at') }}</dt><dd class="tabular-nums">{{ $thing['at']->setTimezone(Index::ZONE)->format('d/m/Y H:i') }}</dd>
                @if ($thing['reference'] !== null)<dt>{{ __('admin.payments.reference') }}</dt><dd class="font-mono">{{ $thing['reference'] }}</dd>@endif
            </dl>

            <fieldset class="m-0 flex flex-col border-0 p-0">
                <legend class="mb-1.5 p-0 text-body font-medium text-text-strong">{{ __('admin.payments.f_way') }} <span class="text-danger-text" aria-hidden="true">*</span></legend>
                @foreach ($ways as $value => $label)
                    <label class="flex min-h-control cursor-pointer items-center gap-2 text-body text-text any-pointer-coarse:min-h-hit">
                        <input type="radio" name="pay-way" value="{{ $value }}" wire:model="way" class="size-4.5 shrink-0 accent-primary-text">
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </fieldset>

            @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-settle-note', 'model' => 'note', 'type' => 'textarea', 'label' => __('admin.payments.f_note'), 'must' => false, 'hint' => $over ? null : __('admin.payments.f_note_hint')])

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
