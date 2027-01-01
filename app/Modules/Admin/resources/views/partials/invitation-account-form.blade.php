{{-- Name + password of a new account, for every invitation page (the host has createAccount(), name, password, password_confirmation; $email = the invited address). --}}
<form wire:submit="createAccount" class="auth-form">
    {{-- Never shown: the name a password manager keeps with the new password is the address, not the person's name.
         No name attribute: a press before the script runs would put it in the page's address. --}}
    <input id="username" type="email" autocomplete="username" value="{{ $email }}" readonly hidden>

    {{-- Name --}}
    <div class="auth-input-group">
        <label class="auth-label" for="name">{{ __('rbac.invitation.name_label') }}</label>
        <div class="auth-input-wrap">
            <div class="auth-input-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2" />
                    <circle stroke-linecap="round" stroke-linejoin="round" cx="12" cy="7" r="4" />
                </svg>
            </div>
            <input id="name" type="text" wire:model="name" autocomplete="name" autofocus
                   placeholder="{{ __('rbac.invitation.name_placeholder') }}" class="auth-input auth-input--no-action-right"
                   aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}" @error('name') aria-describedby="name-error" @enderror>
        </div>
        @error('name')
            <x-bs-admin::auth-field-error id="name-error">{{ $message }}</x-bs-admin::auth-field-error>
        @enderror
    </div>

    <x-bs-admin::new-password-field id="password" :label="__('auth.new_password')" first />
    <x-bs-admin::new-password-field id="password_confirmation" :label="__('auth.confirm_password')" />

    <button type="submit" class="auth-submit" wire:loading.attr="disabled" wire:target="createAccount">
        <span wire:loading.remove wire:target="createAccount">{{ __('rbac.invitation.create_account') }}</span>
        <span wire:loading wire:target="createAccount">{{ __('auth.processing') }}</span>
    </button>
</form>
