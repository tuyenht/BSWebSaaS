<x-bs-admin::settings-shell active="login-security" :unsaved="$changes" :invalid="count($errors->keys())">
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
                       class="mt-0.5 h-4 w-4 rounded border-border-strong text-accent focus:ring-admin-primary/30">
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
    @include('admin::partials.passkey-switch-ask', [
        'lead' => __('admin.passkey_console.ask_lead'),
        'points' => [__('admin.passkey_console.ask_device'), __('admin.passkey_console.ask_once'), __('admin.passkey_console.ask_synced'), __('admin.adv.pw.ask_off')],
    ])
</x-bs-admin::settings-shell>
