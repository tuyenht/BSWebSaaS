{{-- Board c-dat-lai-mat-khau: a link that holds shows the form; one that does not says why, with no
     form, and offers the next step; «Gửi liên kết mới» ends on «Kiểm tra hộp thư». --}}
@php
    $plane = \App\Modules\Admin\Support\AdminPlane::class;
    $sub = match ($state) {
        'form' => __('auth.reset_for_account', ['email' => $masked]),
        'dead' => __('auth.reset_dead_sub'),
        default => '',
    };
@endphp
<div class="auth-glass">
    <h1 class="auth-title" id="rp-h" tabindex="-1" wire:key="rp-h-{{ $state }}">{{ $title }}</h1>
    <p class="rp-sub">{{ $sub }}</p>

    @if ($state === 'form')
        @error('email')
            <div class="auth-alert auth-alert--error" role="alert" style="margin-bottom:14px">{{ $message }}</div>
        @enderror

        <form wire:submit="resetPassword" class="auth-form" novalidate>
            {{-- The field icons and show-password buttons stay from the page before the board (not drawn on it). --}}
            <div class="auth-input-group" x-data="{ show: false }">
                <label class="auth-label" for="password">{{ __('auth.new_password') }}</label>
                <div class="auth-input-wrap">
                    <div class="auth-input-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect stroke-linecap="round" stroke-linejoin="round" x="3" y="11" width="18" height="11" rx="2" ry="2" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M7 11V7a5 5 0 0 1 10 0v4" />
                        </svg>
                    </div>
                    <input id="password" class="auth-input" :type="show ? 'text' : 'password'" type="password"
                           wire:model="password" autocomplete="new-password" autofocus aria-describedby="password-hint">
                    <div class="auth-input-action">
                        <button type="button" class="auth-eye-btn" @click="show = !show" aria-controls="password"
                                aria-label="{{ __('admin.account.pw_show') }}" :aria-label="show ? @js(__('admin.account.pw_hide')) : @js(__('admin.account.pw_show'))">
                            <svg x-show="!show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" /><circle cx="12" cy="12" r="3" /></svg>
                            <svg x-show="show" x-cloak viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24" /><line x1="1" y1="1" x2="23" y2="23" /></svg>
                        </button>
                    </div>
                </div>
                <p class="rp-hint" id="password-hint">{{ __('auth.reset_password_hint', ['min' => $minLength]) }}</p>
                @error('password')
                    <p style="margin-top:6px;color:#ef4444;font-size:12px">{{ $message }}</p>
                @enderror
            </div>

            <div class="auth-input-group" x-data="{ show: false }">
                <label class="auth-label" for="password_confirmation">{{ __('auth.reset_confirm_label') }}</label>
                <div class="auth-input-wrap">
                    <div class="auth-input-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect stroke-linecap="round" stroke-linejoin="round" x="3" y="11" width="18" height="11" rx="2" ry="2" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M7 11V7a5 5 0 0 1 10 0v4" />
                        </svg>
                    </div>
                    <input id="password_confirmation" class="auth-input" :type="show ? 'text' : 'password'" type="password"
                           wire:model="password_confirmation" autocomplete="new-password">
                    <div class="auth-input-action">
                        <button type="button" class="auth-eye-btn" @click="show = !show" aria-controls="password_confirmation"
                                aria-label="{{ __('admin.account.pw_show') }}" :aria-label="show ? @js(__('admin.account.pw_hide')) : @js(__('admin.account.pw_show'))">
                            <svg x-show="!show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" /><circle cx="12" cy="12" r="3" /></svg>
                            <svg x-show="show" x-cloak viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24" /><line x1="1" y1="1" x2="23" y2="23" /></svg>
                        </button>
                    </div>
                </div>
            </div>

            <button type="submit" class="auth-submit" wire:loading.attr="disabled" wire:target="resetPassword">
                <span wire:loading.remove wire:target="resetPassword">{{ __('auth.reset_submit') }}</span>
                <span wire:loading wire:target="resetPassword">{{ __('auth.processing') }}</span>
            </button>
        </form>

        <div style="text-align:center;margin-top:18px">
            <a href="{{ $plane::route('login') }}" style="color:#3b82f6;font-size:13px;text-decoration:none">← {{ __('auth.back_to_login') }}</a>
        </div>
    @elseif ($state === 'dead')
        @php
            [$head, $text] = match (true) {
                $invite => [__('auth.reset_invite_head'), __('auth.reset_invite_text')],
                $deadReason === 'expired' => [__('auth.reset_expired_head'), __('auth.reset_expired_text', ['minutes' => $minutes])],
                default => [__('auth.reset_broken_head'), __('auth.reset_failed').' '.__('auth.reset_broken_hint')],
            };
        @endphp
        <div class="auth-alert auth-alert--error rp-alert" role="alert">
            <x-bs-admin::icon name="ri-link-unlink-m" />
            <div><b>{{ $head }}</b><span>{{ $text }}</span></div>
        </div>
        <div class="rp-acts">
            @if ($offerResend)
                @if ($resendWait > 0)
                    {{-- Pressing again asks once more: the wait shown updates, or the link goes out once it is over. --}}
                    <button type="button" class="auth-submit" aria-busy="false" wire:click="resend" wire:target="resend" wire:loading.attr="aria-busy">
                        <x-bs-admin::icon name="ri-time" />
                        <span>{{ __('auth.reset_resend_wait', ['minutes' => $resendWait]) }}</span>
                    </button>
                @else
                    <button type="button" class="auth-submit" aria-busy="false" wire:click="resend" wire:loading.attr="aria-busy" wire:target="resend">
                        <x-bs-admin::icon name="ri-mail-send" wire:loading.remove wire:target="resend" />
                        <x-bs-admin::icon name="ri-loader-4" wire:loading wire:target="resend" />
                        <span wire:loading.remove wire:target="resend">{{ __('auth.reset_resend') }}</span>
                        <span wire:loading wire:target="resend">{{ __('auth.reset_resending') }}</span>
                    </button>
                @endif
                <p class="rp-hint" style="text-align:center;margin:0">{{ __('auth.reset_resend_hint', ['email' => $masked, 'minutes' => $minutes]) }}</p>
            @endif
            @if ($invite)
                <a href="{{ $plane::route('password.request') }}" class="auth-submit" style="text-decoration:none">
                    <x-bs-admin::icon name="ri-mail-send" />
                    <span>{{ __('auth.reset_invite_forgot') }}</span>
                </a>
                <p class="rp-hint" style="text-align:center;margin:0">{{ __('auth.reset_invite_hint') }}</p>
            @endif
            <a href="{{ $plane::route('login') }}" class="rp-back"><x-bs-admin::icon name="ri-arrow-left" />{{ __('auth.reset_back') }}</a>
        </div>
    @else
        <div class="auth-alert auth-alert--success rp-alert" role="status">
            <x-bs-admin::icon name="ri-mail-check" />
            <div><b>{{ __('auth.reset_sent_head') }}</b><span>{{ __('auth.reset_sent_text', ['email' => $masked, 'minutes' => $minutes]) }}</span></div>
        </div>
        <div class="rp-acts">
            <a href="{{ $plane::route('login') }}" class="rp-back"><x-bs-admin::icon name="ri-arrow-left" />{{ __('auth.reset_back') }}</a>
        </div>
    @endif
</div>
