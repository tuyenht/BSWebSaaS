@php $line = 'text-align:center;font-size:13px;margin-bottom:14px;overflow-wrap:anywhere'; @endphp
<div class="auth-glass">
    <h2 class="auth-title">{{ __('staff.accept_title') }}</h2>

    @if ($mode === 'closed')
        {{-- why the link does nothing, and what helps --}}
        <div class="auth-alert auth-alert--error" role="alert" style="margin-bottom:14px">{{ $closed }}</div>
    @else
        <p style="{{ $line }}">{{ __('staff.accept_summary', ['inviter' => $inviter ?? __('staff.accept_someone')]) }}</p>
        <p style="{{ $line }}">{{ __('staff.col_group') }}: <strong>{{ $group }}</strong></p>

        @error('invitation')
            <div class="auth-alert auth-alert--error" role="alert" style="margin-bottom:14px">{{ $message }}</div>
        @enderror

        @if ($mode === 'join')
            @if ($signInAfter)
                <p style="{{ $line }}">{{ __('staff.accept_existing_hint', ['email' => $email]) }}</p>
            @endif
            <button type="button" wire:click="join" class="auth-submit" wire:loading.attr="disabled" wire:target="join">{{ __('staff.accept_join') }}</button>
        @elseif ($mode === 'wrong_account')
            <div class="auth-alert auth-alert--error" role="alert" style="margin-bottom:14px">{{ __('staff.accept_wrong_account', ['invited' => $email, 'current' => $signedInAs]) }}</div>
            {{-- a plain form: signing out stays open to staff whose other console screens are closed --}}
            <form method="POST" action="{{ route('platform.logout') }}">
                @csrf
                <button type="submit" class="auth-submit">{{ __('rbac.invitation.sign_out') }}</button>
            </form>
        @else
            <p style="{{ $line }}">{{ __('staff.accept_create_hint', ['email' => $email]) }}</p>
            @include('admin::partials.invitation-account-form')
        @endif
    @endif

    <div style="text-align:center;margin-top:18px">
        <a href="{{ route('platform.login') }}" style="color:#3b82f6;font-size:13px;text-decoration:none">← {{ __('auth.back_to_login') }}</a>
    </div>
</div>
