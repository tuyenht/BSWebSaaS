<div class="auth-glass">
    <h2 class="auth-title">{{ __('rbac.invitation.page_title') }}</h2>

    @if ($mode === 'closed')
        {{-- Used, withdrawn or expired: say which, and what fixes it (a new invitation). --}}
        <div class="auth-alert auth-alert--error" role="alert" style="margin-bottom:14px">{{ __('rbac.invitation.error_'.$reason) }}</div>
    @else
        <p style="text-align:center;color:rgba(100,116,139,0.85);font-size:13px;margin-bottom:10px">
            {{ __('rbac.invitation.summary', ['inviter' => $inviterName ?? __('rbac.invitation.someone'), 'site' => $siteName]) }}
        </p>
        <p style="text-align:center;font-size:13px;margin-bottom:14px">
            {{ __('rbac.invitation.roles_label') }}: <strong>{{ implode(', ', $roleLabels) }}</strong>
        </p>
        @if ($invitation->message !== null)
            <p style="text-align:center;font-style:italic;color:rgba(100,116,139,0.85);font-size:13px;margin-bottom:14px">“{{ $invitation->message }}”</p>
        @endif

        @error('invitation')
            <div class="auth-alert auth-alert--error" role="alert" style="margin-bottom:14px">{{ $message }}</div>
        @enderror

        @if ($mode === 'join')
            <button type="button" wire:click="join" class="auth-submit" wire:loading.attr="disabled" wire:target="join">
                <span wire:loading.remove wire:target="join">{{ __('rbac.invitation.join', ['site' => $siteName]) }}</span>
                <span wire:loading wire:target="join">{{ __('auth.processing') }}</span>
            </button>
        @elseif ($mode === 'sign_in')
            <p style="text-align:center;font-size:13px;margin-bottom:14px">{{ __('rbac.invitation.sign_in_hint', ['email' => $invitation->email]) }}</p>
            <button type="button" wire:click="signIn" class="auth-submit">{{ __('rbac.invitation.sign_in') }}</button>
        @elseif ($mode === 'wrong_account')
            <div class="auth-alert auth-alert--error" role="alert" style="margin-bottom:14px">
                {{ __('rbac.invitation.wrong_account', ['invited' => $invitation->email, 'current' => $signedInAs]) }}
            </div>
            <button type="button" wire:click="signOut" class="auth-submit">{{ __('rbac.invitation.sign_out') }}</button>
        @else
            <p style="text-align:center;font-size:13px;margin-bottom:14px">{{ __('rbac.invitation.create_hint', ['email' => $invitation->email]) }}</p>

            @include('admin::partials.invitation-account-form', ['email' => $invitation->email])
        @endif
    @endif

    <div style="text-align:center;margin-top:18px">
        <a href="{{ route('admin.login') }}" style="color:#3b82f6;font-size:13px;text-decoration:none">← {{ __('auth.back_to_login') }}</a>
    </div>
</div>
