@php
    use App\Modules\Billing\Actions\ResumeIdleSite;
@endphp
{{-- The required reason of a dialog over websites, kept in the platform's log: $id, $key (new for each opening),
     $missing (a try without a word in it) and $ph, an example of a reason.
     The error shows once the field is left without a word in it, or after a try so (ResumeIdleSite::saysSomething). --}}
<div x-data="{ left: false, get empty() { return ! /(?![\u115F\u1160\u3164\uFFA0])[\p{L}\p{N}]/u.test(this.$wire.reason ?? ''); } }" x-effect="if (! $wire.isOpen) left = false"
     wire:key="{{ $id }}-{{ $key }}">
    <label for="{{ $id }}" class="mb-1.5 block text-body font-medium text-text-strong">
        {{ __('admin.psites.reopen_reason') }} <span class="text-danger-text" aria-hidden="true">*</span><span class="sr-only">{{ __('admin.customers_dlg_required') }}</span>
    </label>
    <textarea id="{{ $id }}" wire:model="reason" maxlength="{{ ResumeIdleSite::REASON_MAX }}" rows="3"
        placeholder="{{ $ph }}" aria-describedby="{{ $id }}-h"
        wire:loading.attr="readonly" wire:target="submit"
        x-on:blur="left = true"
        :aria-invalid="({{ $missing ? 'true' : 'false' }} || left) && empty ? 'true' : 'false'"
        class="field block min-h-22 w-full resize-y rounded border border-border-input bg-surface px-3 py-2 text-body text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text"></textarea>
    <div id="{{ $id }}-h" class="mt-1.5 text-small">
        <p x-show="({{ $missing ? 'true' : 'false' }} || left) && empty" @unless ($missing) x-cloak @endunless class="m-0 flex items-start gap-1.5 text-danger-text">
            <x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-4 shrink-0" />{{ __('admin.psites.reopen_reason_error', ['ph' => $ph]) }}
        </p>
    </div>
</div>
