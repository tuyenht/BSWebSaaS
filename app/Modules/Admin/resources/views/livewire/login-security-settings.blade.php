<x-bs-admin::settings-shell active="login-security" :unsaved="$changes" :invalid="count($errors->keys())">
    @if (session('status'))
        <div class="rounded border border-admin-success/30 bg-admin-success/10 px-4 py-3 text-body text-admin-success-text">{{ session('status') }}</div>
    @endif

    {{-- Enter in a field is the save bar's "Lưu" (it waits while a save runs and does nothing with nothing to save); the form itself never submits, so the page never reloads --}}
    <form x-data x-on:submit.prevent class="overflow-hidden rounded-md border border-border bg-surface shadow-card">
        <div class="border-b border-border px-5 py-3">
            <h2 class="text-lead font-semibold text-body-text">{{ __('admin.turnstile_login_title') }}</h2>
            <p class="mt-0.5 text-caption text-body-muted">{{ __('admin.turnstile_login_desc') }}</p>
        </div>

        <div class="space-y-4 p-5">
            <label class="flex items-start gap-3">
                <input type="checkbox" wire:model.live="turnstileLogin"
                       class="mt-0.5 h-4 w-4 rounded border-border-strong text-accent focus:ring-admin-primary/30">
                <span>
                    <span class="block text-body font-medium text-body-text">{{ __('admin.turnstile_login_label') }}</span>
                    <span class="mt-0.5 block text-caption text-body-muted">{{ __('admin.turnstile_login_help') }}</span>
                </span>
            </label>

            <div class="rounded border border-admin-info/30 bg-admin-info/10 px-4 py-3 text-caption text-admin-info-text">{{ __('admin.turnstile_login_note') }}</div>
        </div>
    </form>
</x-bs-admin::settings-shell>
