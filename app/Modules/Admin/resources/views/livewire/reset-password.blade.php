{{-- Board c-dat-lai-mat-khau: a link that holds shows the form; one that does not says why, with no
     form, and offers the next step; «Gửi liên kết mới» ends on «Kiểm tra hộp thư»; a password set ends
     on «Đã đặt mật khẩu mới», with the sign-in accounts still linked and where to unlink them, or,
     where the sign-in page is closed to the person, with why and what to do next. --}}
@php
    $plane = \App\Modules\Admin\Support\AdminPlane::class;
    $sub = match ($state) {
        'form' => __('auth.reset_for_account', ['email' => $masked]),
        'dead' => __('auth.reset_dead_sub'),
        default => '',
    };
    // the green box: a password set, or a new link on its way
    [$okIcon, $okHead, $okText] = match ($state) {
        'done' => ['ri-checkbox-circle', __('auth.reset_done'), $closed === null ? __('auth.reset_done_next') : __('auth.reset_done_everywhere')],
        'sent' => ['ri-mail-check', __('auth.reset_sent_head'), __('auth.reset_sent_text', ['email' => $masked, 'minutes' => $minutes])],
        default => ['', '', ''],
    };
@endphp
<div class="auth-glass">
    <h1 class="auth-title" id="rp-h" tabindex="-1" wire:key="rp-h-{{ $state }}">{{ $title }}</h1>
    @if ($sub !== '')
        <p class="rp-sub">{{ $sub }}</p>
    @endif
    @if ($okHead !== '')
        <x-bs-admin::auth-alert tone="success" :icon="$okIcon" :head="$okHead">{{ $okText }}</x-bs-admin::auth-alert>
    @endif
    @if ($takenBack)
        <x-bs-admin::auth-alert tone="success" icon="ri-shield-check" :head="__('auth.not_me_done_head')" style="margin-bottom:16px" wire:key="rp-taken-back">{{ __('auth.not_me_done_text', ['email' => $masked]) }}</x-bs-admin::auth-alert>
    @endif

    @if ($state === 'form')
        @error('email')
            <x-bs-admin::auth-alert style="margin-bottom:14px">{{ $message }}</x-bs-admin::auth-alert>
        @enderror

        <form wire:submit="resetPassword" class="auth-form" novalidate>
            <div class="auth-input-group" x-data="{ show: false }">
                <label class="auth-label" for="password">{{ __('auth.new_password') }}</label>
                <div class="auth-input-wrap rp-pw">
                    <span class="auth-input-icon" aria-hidden="true"><x-bs-admin::icon name="ri-lock" /></span>
                    <input id="password" class="auth-input" :type="show ? 'text' : 'password'" type="password"
                           wire:model="password" autocomplete="new-password" autofocus aria-describedby="password-hint">
                    <div class="auth-input-action">
                        <button type="button" class="auth-eye-btn" @click="show = !show" aria-controls="password" aria-pressed="false" :aria-pressed="show ? 'true' : 'false'"
                                aria-label="{{ __('admin.account.pw_show') }}" :aria-label="show ? @js(__('admin.account.pw_hide')) : @js(__('admin.account.pw_show'))"
                                title="{{ __('admin.account.pw_show') }}" :title="show ? @js(__('admin.account.pw_hide')) : @js(__('admin.account.pw_show'))">
                            <span x-show="!show" class="auth-eye-ico"><x-bs-admin::icon name="ri-eye" /></span>
                            <span x-show="show" x-cloak class="auth-eye-ico"><x-bs-admin::icon name="ri-eye-off" /></span>
                        </button>
                    </div>
                </div>
                <p class="rp-hint" id="password-hint">{{ __($minLength > 20 ? 'signup.page.field.password_hint' : 'auth.reset_password_hint', ['min' => $minLength]) }}</p>
                @error('password')
                    <p style="margin-top:6px;color:#ef4444;font-size:12px">{{ $message }}</p>
                @enderror
            </div>

            <div class="auth-input-group" x-data="{ show: false }">
                <label class="auth-label" for="password_confirmation">{{ __('auth.reset_confirm_label') }}</label>
                <div class="auth-input-wrap rp-pw">
                    <span class="auth-input-icon" aria-hidden="true"><x-bs-admin::icon name="ri-lock" /></span>
                    <input id="password_confirmation" class="auth-input" :type="show ? 'text' : 'password'" type="password"
                           wire:model="password_confirmation" autocomplete="new-password">
                    <div class="auth-input-action">
                        <button type="button" class="auth-eye-btn" @click="show = !show" aria-controls="password_confirmation" aria-pressed="false" :aria-pressed="show ? 'true' : 'false'"
                                aria-label="{{ __('admin.account.pw_show') }}" :aria-label="show ? @js(__('admin.account.pw_hide')) : @js(__('admin.account.pw_show'))"
                                title="{{ __('admin.account.pw_show') }}" :title="show ? @js(__('admin.account.pw_hide')) : @js(__('admin.account.pw_show'))">
                            <span x-show="!show" class="auth-eye-ico"><x-bs-admin::icon name="ri-eye" /></span>
                            <span x-show="show" x-cloak class="auth-eye-ico"><x-bs-admin::icon name="ri-eye-off" /></span>
                        </button>
                    </div>
                </div>
            </div>

            <button type="submit" class="auth-submit rp-save" aria-busy="false" wire:loading.attr="aria-busy" wire:target="resetPassword">
                <span wire:loading.remove wire:target="resetPassword">{{ __('auth.reset_submit') }}</span>
                <span wire:loading wire:target="resetPassword">{{ __('auth.reset_saving') }}</span>
            </button>
            @if ($closed === null)
                <a href="{{ $plane::route('login') }}" class="rp-back"><x-bs-admin::icon name="ri-arrow-left" />{{ __('auth.reset_back') }}</a>
            @endif
        </form>
        @include('admin::livewire.partials.sent-invitations', ['back' => null])
    @elseif ($state === 'done')
        @php
            $icons = ['google' => ['ri-google-fill', '#ea4335'], 'facebook' => ['ri-facebook-fill', '#1877f2'], 'microsoft' => ['ri-microsoft', '']];
            [$tipBefore, $tipAfter] = [...explode(':path', __($staff ? 'auth.reset_links_tip_staff' : 'auth.reset_links_tip'), 2), ''];
        @endphp
        {{-- the link is spent: opening this address again would only call it broken, so a reload goes to the sign-in page --}}
        <div x-data x-init="history.replaceState(history.state, '', @js($plane::route('login')))">
            @if ($providers !== [])
                <div class="rp-box">
                    <b id="rp-links">{{ __($staff ? 'auth.reset_links_staff' : (count($providers) > 1 ? 'auth.reset_links_many' : 'auth.reset_links_one')) }}</b>
                    <ul class="rp-list" aria-labelledby="rp-links">
                        @foreach ($providers as $key => $name)
                            <li class="rp-prov">
                                <x-bs-admin::icon :name="$icons[$key][0] ?? 'ri-links'" style="color:{{ ($icons[$key][1] ?? '') ?: 'inherit' }}" />
                                <span>{{ $name }}@if (($stillLinked[$key] ?? '') !== '')<small>{{ __('auth.reset_links_since', ['since' => $stillLinked[$key]]) }}</small>@endif</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="rp-hint">{{ $tipBefore }}<span class="rp-path">{{ __('admin.account.title') }} › {{ __('admin.account.tab_linked') }}</span>{{ $tipAfter }}</p>
                </div>
            @endif
            @if ($closed !== null)
                <x-bs-admin::auth-alert tone="warn" :icon="$closed === 'website' ? 'ri-pause-circle' : 'ri-wifi-off'" :head="__('auth.reset_closed_head')" style="margin-top:12px">{{ __('auth.reset_closed_'.$closed) }}</x-bs-admin::auth-alert>
                <div class="rp-box">
                    <b id="rp-next">{{ __('auth.next_steps') }}</b>
                    <ol class="rp-steps" aria-labelledby="rp-next">
                        <li>{{ __('auth.reset_closed_'.$closed.'_step') }}</li>
                        @include('admin::livewire.partials.step-with-support', ['text' => __('auth.reset_closed_'.$closed.'_support')])
                    </ol>
                </div>
            @else
                <div class="rp-acts">
                    <a href="{{ $plane::route('login') }}" class="auth-submit" style="text-decoration:none">
                        <x-bs-admin::icon name="ri-login-box" />
                        <span>{{ __('auth.sign_in') }}</span>
                    </a>
                </div>
            @endif
        </div>
    @elseif ($state === 'dead')
        @php
            [$head, $text] = match (true) {
                $invite => [__('auth.reset_invite_head'), __('auth.reset_invite_text')],
                $deadReason === 'expired' => [__('auth.reset_expired_head'), __('auth.reset_expired_text', ['minutes' => $minutes])],
                default => [__('auth.reset_broken_head'), __('auth.reset_failed').' '.__('auth.reset_broken_hint')],
            };
        @endphp
        <x-bs-admin::auth-alert icon="ri-link-unlink-m" :head="$head">{{ $text }}</x-bs-admin::auth-alert>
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
        <div class="rp-acts">
            <a href="{{ $plane::route('login') }}" class="rp-back"><x-bs-admin::icon name="ri-arrow-left" />{{ __('auth.reset_back') }}</a>
        </div>
    @endif
</div>
