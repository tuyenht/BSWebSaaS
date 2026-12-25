@php
    use App\Modules\Admin\Livewire\Platform\Payments\Index;
    use App\Modules\Billing\Actions\ConfirmPayment;
    use App\Modules\Billing\Exceptions\CheckoutRefused;
    use App\Modules\Billing\Notifications\PaymentReceived;
    use App\Modules\Billing\Support\PaymentDesk;
    use Illuminate\Support\Js;

    $reason = $failure['reason'];
    $aboutReference = in_array($reason, [CheckoutRefused::REFERENCE_USED, CheckoutRefused::REFERENCE_WAITING, CheckoutRefused::REFERENCE_SETTLED, CheckoutRefused::REFERENCE_DISMISSED], true);
    [$tone, $sign] = match (true) {
        $reason === CheckoutRefused::REFERENCE_DISMISSED => ['warning', 'ri-history'],
        $aboutReference => ['danger', 'ri-file-copy-2'],
        $reason === CheckoutRefused::NOT_APPLIED => ['danger', 'ri-tools'],
        default => ['danger', 'ri-error-warning'],
    };
@endphp
{{-- «Ghi nhận tiền» (board 2): the order, three fields copied from the bank's statement, and the amount typed
     compared with the amount due as it is typed; not for an order paid already, which takes none of it. The browser and the server (PaymentDesk::amount) read it by one
     pattern, PaymentDesk::AMOUNT, and to one limit. --}}
<x-bs-admin::modal model="recording" size="form" :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="record">
    <x-slot:heading>
        @if ($open !== null)
            <span class="max-[599.98px]:hidden">{{ __('admin.payments.record_title', ['code' => $open['code']]) }}</span>
            <span class="min-[600px]:hidden">{{ __('admin.payments.record') }} · {{ $open['code'] }}</span>
        @else
            {{ __('admin.payments.record') }}
        @endif
    </x-slot:heading>

    @if ($open !== null)
        <div wire:key="pay-record-{{ $open['ulid'] }}" class="flex flex-col gap-3.5"
             x-data="{
                 due: {{ $open['amount_vnd'] }},
                 said: '',
                 typed() {
                     const read = new RegExp({{ Js::from(PaymentDesk::AMOUNT) }}, 'iu').exec(String(this.$wire.amount ?? ''));
                     const n = read === null ? 0 : Number((read[1] ?? read[3]).replace(/[^0-9]+/g, ''));
                     return n > 0 && n <= {{ ConfirmPayment::RECEIVED_MAX }} ? n : null;
                 },
                 paid: {{ Js::from($open['status'] === 'paid') }},
                 gap() { const n = this.paid ? null : this.typed(); return n === null ? null : n - this.due; },
                 money(n) { return new Intl.NumberFormat('vi-VN').format(Math.abs(n)) + ' ₫'; },
                 words() {
                     const g = this.gap();
                     if (g === null) { return ''; }
                     return g === 0 ? {{ Js::from(__('admin.payments.same')) }} : (g < 0 ? {{ Js::from(__('admin.payments.less')) }} : {{ Js::from(__('admin.payments.moreover')) }}).replace(':n', this.money(g));
                 },
             }">
            <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-body [&_dd]:m-0 [&_dd]:text-text [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
                <dt>{{ __('admin.payments.col_code') }}</dt><dd class="font-mono font-semibold">{{ $open['code'] }}</dd>
                <dt>{{ __('admin.payments.customer') }}</dt><dd>{{ $open['customer'] }}</dd>
                <dt>{{ __('admin.payments.to_pay') }}</dt><dd class="font-semibold tabular-nums">{{ PaymentReceived::vnd($open['amount_vnd']) }}</dd>
                @if ($open['content'] !== null)<dt>{{ __('admin.payments.content') }}</dt><dd class="font-mono">{{ $open['content'] }}</dd>@endif
                <dt>{{ __('admin.payments.col_due') }}</dt><dd>{{-- to the minute where no last day of late money is named --}}{{ $open['pay_until']->setTimezone(Index::ZONE)->format($open['late_until']->greaterThan($open['pay_until']) ? 'd/m/Y' : 'H:i d/m/Y') }}</dd>
            </dl>

            <div class="grid items-start gap-4 min-[600px]:grid-cols-2">
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-received', 'model' => 'receivedAt', 'type' => 'datetime-local', 'label' => __('admin.payments.f_received'), 'hint' => __('admin.payments.f_received_hint')])
                <div x-on:focusout="said = words()">
                    @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-amount', 'model' => 'amount', 'type' => 'text', 'label' => __('admin.payments.f_amount'), 'hint' => __('admin.payments.f_amount_hint'), 'bad' => $reason === CheckoutRefused::UNDERPAID])
                </div>
            </div>
            @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-reference', 'model' => 'reference', 'type' => 'text', 'label' => __('admin.payments.f_reference'), 'hint' => __('admin.payments.f_reference_hint'), 'mono' => true, 'bad' => $aboutReference])

            @if ($failure['text'] !== '')
                <x-bs-admin::alert id="pay-failure" tabindex="-1" :color="$tone" :icon="$sign">@if ($reason === CheckoutRefused::UNDERPAID)<b>{{ __('admin.payments.result_under_lead') }}</b> {{ $failure['text'] }} {{ __('admin.payments.result_under', ['amount' => PaymentReceived::vnd($open['amount_vnd'])]) }}@else{{ $failure['text'] }}@endif</x-bs-admin::alert>
            @endif
            @if ($needsNote)
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-note', 'model' => 'note', 'type' => 'textarea', 'label' => __('admin.payments.f_why'), 'hint' => null])
            @endif

            <p x-show="gap() !== null" x-cloak class="m-0 flex items-start gap-1.5 text-body font-semibold"
               :class="gap() === 0 ? 'text-success-text' : (gap() < 0 ? 'text-danger-text' : 'text-warning-text')">
                <span x-show="gap() === 0"><x-bs-admin::icon name="ri-checkbox-circle" class="mt-0.5 size-4 shrink-0" /></span>
                <span x-show="gap() < 0"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-4 shrink-0" /></span>
                <span x-show="gap() > 0"><x-bs-admin::icon name="ri-information" class="mt-0.5 size-4 shrink-0" /></span>
                <span x-text="words()"></span>
            </p>
            <x-bs-admin::sr-live x-text="said" />
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="record" wire:loading.attr="disabled" wire:target="record">
            <x-bs-admin::icon name="ri-check" class="size-4" wire:loading.remove wire:target="record" />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="record" />
            {{ __('admin.payments.record') }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
