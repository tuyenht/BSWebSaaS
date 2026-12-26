@php
    // One field of the payment dialogs: its name, the control, then the hint or, while it is refused, the reason.
    // $id, $model, $label · $hint, $hintWhen (an Alpine condition the hint is shown on), $type (text, email, datetime-local, textarea), $mono,
    // $must, $auto (autocomplete), $digits (a keyboard of digits), $bad (refused by the dialog's own message, #pay-failure),
    // $latest (the last time a datetime-local offers; now unless given), $fixed (a value shown to read, not to change)
    $type ??= 'text';
    $hint ??= null;
    $must ??= true;
    $error = $errors->first($model);
    $invalid = $error !== '' || ($bad ?? false);
    $told = trim(($error !== '' ? $id.'-e ' : '').(($bad ?? false) ? 'pay-failure ' : '').($hint !== null ? $id.'-h' : ''));
    $box = 'block w-full rounded border border-border-input bg-surface px-3 text-body text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text read-only:bg-surface-muted'.(($mono ?? false) ? ' font-mono' : '');
@endphp
<div class="min-w-0">
    <label for="{{ $id }}" class="mb-1.5 block text-body font-medium text-text-strong">
        {{ $label }}@if ($must)&nbsp;<span class="text-danger-text" aria-hidden="true">*</span>@endif
    </label>
    @if ($type === 'textarea')
        <textarea id="{{ $id }}" wire:model="{{ $model }}" rows="3" maxlength="{{ \App\Modules\Billing\Actions\ConfirmPayment::NOTE_MAX }}" @if ($must) aria-required="true" @endif
            @if ($invalid) aria-invalid="true" @endif @if ($told !== '') aria-describedby="{{ $told }}" @endif class="field {{ $box }} min-h-22 resize-y py-2"></textarea>
    @else
        <input id="{{ $id }}" @readonly($fixed ?? false) type="{{ $type }}" wire:model="{{ $model }}" autocomplete="{{ $auto ?? 'off' }}" @if ($must) aria-required="true" @endif
            @if ($type === 'datetime-local') max="{{ ($latest ?? now(\App\Modules\Admin\Livewire\Platform\Payments\Index::ZONE))->format('Y-m-d\TH:i') }}" @endif
            @if ($model === 'amount' || ($digits ?? false)) inputmode="numeric" @endif
            @if ($invalid) aria-invalid="true" @endif @if ($told !== '') aria-describedby="{{ $told }}" @endif class="field {{ $box }}">
    @endif
    @if ($error !== '')
        <x-bs-admin::field-error id="{{ $id }}-e" class="mt-1.5">{{ $error }}</x-bs-admin::field-error>
    @endif
    @if ($hint !== null)
        <p id="{{ $id }}-h" @isset($hintWhen) x-show="{{ $hintWhen }}" @endisset class="m-0 mt-1.5 text-small text-text-muted">{{ $hint }}</p>
    @endif
</div>
