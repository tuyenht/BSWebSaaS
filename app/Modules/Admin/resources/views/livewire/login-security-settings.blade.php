<x-bs-admin::settings-shell active="login-security" :unsaved="$changes" :invalid="count($errors->keys())" live-errors>
    @if (session('status'))
        <div class="rounded border border-success-base/30 bg-success-base/10 px-4 py-3 text-body text-success-text">{{ session('status') }}</div>
    @endif

    {{-- Enter in a field is the save bar's "Lưu" (it waits while a save runs and does nothing with nothing to save); the form itself never submits, so the page never reloads --}}
    <form x-data x-on:submit.prevent class="overflow-hidden rounded-md border border-border bg-surface shadow-card">
        <div class="border-b border-border px-5 py-3">
            <h2 class="text-lead font-semibold text-text">{{ __('admin.turnstile_login_title') }}</h2>
            <p class="mt-0.5 text-caption text-text-muted">{{ __('admin.turnstile_login_desc') }}</p>
        </div>

        <div class="space-y-4 p-5">
            <label class="flex items-start gap-3">
                <input type="checkbox" wire:model.live="turnstileLogin"
                       class="tick-box mt-0.5">
                <span>
                    <span class="block text-body font-medium text-text">{{ __('admin.turnstile_login_label') }}</span>
                    <span class="mt-0.5 block text-caption text-text-muted">{{ __('admin.turnstile_login_help') }}</span>
                </span>
            </label>

            <div class="rounded border border-info-base/30 bg-info-base/10 px-4 py-3 text-caption text-info-text">{{ __('admin.turnstile_login_note') }}</div>
        </div>
    </form>

    @include('admin::partials.passkey-switch', [
        'cardClass' => 'flex min-w-0 flex-col gap-4 rounded-md border border-border bg-surface p-[1.375rem] shadow-card',
        'locked' => false,
        'lead' => __('admin.passkey_console.lead'),
        'hint' => null,
    ])

    {{-- Board 01, «Mật khẩu & phiên đăng nhập»: a number and its unit in one box. Enter works as in the form above. --}}
    <form x-data x-on:submit.prevent class="overflow-hidden rounded-md border border-border bg-surface shadow-card" aria-labelledby="ls-rules-h">
        <div class="border-b border-border px-5 py-3">
            <h2 id="ls-rules-h" class="text-lead font-semibold text-text">{{ __('admin.sign_in_rules.title') }}</h2>
        </div>
        <div class="flex flex-col gap-5 p-5">
            @foreach ($numbers as [$property, $id, $label, $unit, $hint, $range])
                @php($message = $errors->first($property))
                <div class="flex min-w-0 flex-col gap-1.5" wire:key="{{ $id }}">
                    <label for="{{ $id }}" class="text-body font-medium text-text">{{ $label }}</label>
                    <span class="flex w-full max-w-60 items-stretch">
                        <input id="{{ $id }}" type="number" inputmode="numeric" min="{{ $range['min'] }}" max="{{ $range['max'] }}" step="1" autocomplete="off" wire:model.live.blur="{{ $property }}"
                               aria-invalid="{{ $message !== '' ? 'true' : 'false' }}" aria-describedby="{{ $id }}-u {{ $message !== '' ? $id.'-e ' : '' }}{{ $id }}-h"
                               class="field block min-w-0 flex-1 rounded-s border border-border-input bg-surface px-3 text-text transition-colors focus:border-primary-text aria-invalid:border-danger-text">
                        <span id="{{ $id }}-u" class="inline-flex shrink-0 items-center rounded-e border border-s-0 border-border-input bg-surface-hover px-3 text-caption font-medium whitespace-nowrap text-text-muted">{{ $unit }}</span>
                    </span>
                    @if ($message !== '')
                        <x-bs-admin::field-error id="{{ $id }}-e">{{ $message }}</x-bs-admin::field-error>
                    @endif
                    <p id="{{ $id }}-h" class="m-0 max-w-[46rem] text-caption text-text-muted [text-wrap:pretty]">{{ $hint }}</p>
                </div>
            @endforeach
        </div>
    </form>

    @include('admin::partials.passkey-switch-ask', [
        'lead' => __('admin.passkey_console.ask_lead'),
        'points' => [__('admin.passkey_console.ask_device'), __('admin.passkey_console.ask_once'), __('admin.passkey_console.ask_synced'), __('admin.adv.pw.ask_off')],
    ])
</x-bs-admin::settings-shell>
