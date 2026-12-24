{{-- Board c-dat-lai-mat-khau, «Không phải tôi»: asks first; «Đã chặn» with the address back goes on to
     the reset page, every other end shows support's channels. The button is busy, never disabled, while it
     works: a disabled one would drop the focus. --}}
@php($dead = $state === 'dead')
<div class="auth-glass">
    <h1 class="auth-title" id="rp-h" tabindex="-1" wire:key="rp-h-{{ $state }}">{{ $title }}</h1>

    @if ($state === 'ask')
        <p class="rp-sub">{{ __('auth.not_me_sub', ['email' => $newAddress, 'at' => $changedAt]) }}</p>
        @error('block')
            <x-bs-admin::auth-alert style="margin-bottom:14px">{{ $message }}</x-bs-admin::auth-alert>
        @enderror
        <div class="rp-box">
            <b id="nm-what">{{ __('auth.not_me_will') }}</b>
            <ul class="rp-list rp-facts" aria-labelledby="nm-what">
                <li><x-bs-admin::icon name="ri-mail" /><span>{{ __('auth.not_me_will_email', ['email' => $oldAddress]) }}</span></li>
                <li><x-bs-admin::icon name="ri-logout-box-r" /><span>{{ __('auth.not_me_will_sign_out') }}</span></li>
                <li><x-bs-admin::icon name="ri-lock" /><span>{{ __('auth.not_me_will_password') }}</span></li>
                <li><x-bs-admin::icon name="ri-shield-cross" /><span>{{ __('auth.not_me_will_remove', ['hours' => $lookback]) }}</span></li>
            </ul>
        </div>
        <div class="rp-acts">
            <button type="button" class="auth-submit" id="nm-block" aria-busy="false" wire:click="block" wire:target="block" wire:loading.attr="aria-busy">
                <x-bs-admin::icon name="ri-shield-keyhole" wire:loading.remove wire:target="block" />
                <x-bs-admin::icon name="ri-loader-4" wire:loading wire:target="block" />
                <span wire:loading.remove wire:target="block">{{ __('auth.not_me_block') }}</span>
                <span wire:loading wire:target="block">{{ __('auth.not_me_blocking') }}</span>
            </button>
            {{-- one row for the two: the empty live line takes no gap of its own --}}
            <div class="grid">
            <div role="status"><p class="rp-hint" style="text-align:center;margin:0" wire:loading.block wire:target="block">{{ __('auth.not_me_wait') }}</p></div>
            <button type="button" class="rp-alt" wire:click="keep" wire:loading.remove wire:target="block">{{ __('auth.not_me_keep') }}</button>
            </div>
        </div>
    @elseif ($state === 'kept')
        <x-bs-admin::auth-alert tone="success" icon="ri-checkbox-circle" :head="__('auth.not_me_kept_head')">{{ __('auth.not_me_kept_text') }}</x-bs-admin::auth-alert>
    @elseif ($state === 'set_elsewhere')
        <x-bs-admin::auth-alert tone="success" icon="ri-shield-check" :head="__('auth.not_me_done_head')">{{ __('auth.not_me_elsewhere_text', ['email' => $oldAddress]) }}</x-bs-admin::auth-alert>
    @else
        <x-bs-admin::auth-alert :tone="$dead ? 'error' : 'warn'" :icon="$dead ? 'ri-link-unlink-m' : 'ri-shield-check'"
            :head="$dead ? __('auth.not_me_dead_head') : __('auth.not_me_no_email_head')">{{ match ($state) {
                'address_taken' => __('auth.not_me_taken_text', ['email' => $oldAddress]),
                'staff_without_app' => __('auth.not_me_staff_text'),
                default => __('auth.not_me_dead_text', ['hours' => $hours]),
            } }}</x-bs-admin::auth-alert>
        <div class="rp-box">
            <b id="nm-support">{{ __('auth.not_me_support') }}</b>
            <ul class="rp-list rp-facts" aria-labelledby="nm-support">
                @foreach ($support as $way)
                    <li><x-bs-admin::icon :name="$way['icon']" /><span><a href="{{ $way['href'] }}">{{ $way['label'] }}</a></span></li>
                @endforeach
                <li><x-bs-admin::icon name="ri-information" /><span>{{ $dead ? __('auth.not_me_dead_tip') : __('auth.not_me_blocked_tip') }}</span></li>
            </ul>
        </div>
        @php($toLogin = \App\Modules\Admin\Support\AdminPlane::route('login'))
        @if ($invitations !== [])
            @include('admin::livewire.partials.sent-invitations', ['back' => $toLogin])
        @else
            <div class="rp-acts">
                <a href="{{ $toLogin }}" class="rp-back"><x-bs-admin::icon name="ri-arrow-left" />{{ __('auth.not_me_to_login') }}</a>
            </div>
        @endif
    @endif
</div>
