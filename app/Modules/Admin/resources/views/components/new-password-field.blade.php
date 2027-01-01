@props(['id', 'label', 'first' => false, 'focus' => false])
{{--
    A field for a new password on the sign-in pages (board c-dat-lai-mat-khau): the reset page and both
    invitation pages draw it. The component's property has the field's id for its name. The first of the
    two says the length in force and, right under it, what is wrong; the hint stays.
--}}
@php
    $length = $first ? \App\Modules\Shared\Support\Cast::int(\Illuminate\Validation\Rules\Password::defaults()->appliedRules()['min'], 10) : 0;
    $wrong = $errors->has($id);
    $says = trim(($first ? $id.'-hint ' : '').($wrong ? $id.'-error' : ''));
@endphp
<div class="auth-input-group" x-data="{ show: false }">
    <label class="auth-label" for="{{ $id }}">{{ $label }}</label>
    <div class="auth-input-wrap rp-pw">
        <span class="auth-input-icon" aria-hidden="true"><x-bs-admin::icon name="ri-lock" /></span>
        <input id="{{ $id }}" class="auth-input" :type="show ? 'text' : 'password'" type="password"
               wire:model="{{ $id }}" autocomplete="new-password" @if ($focus) autofocus @endif aria-invalid="{{ $wrong ? 'true' : 'false' }}" @if ($says !== '') aria-describedby="{{ $says }}" @endif>
        <div class="auth-input-action">
            <button type="button" class="auth-eye-btn" @click="show = !show" aria-controls="{{ $id }}" aria-pressed="false" :aria-pressed="show ? 'true' : 'false'"
                    aria-label="{{ __('admin.account.pw_show') }}" :aria-label="show ? @js(__('admin.account.pw_hide')) : @js(__('admin.account.pw_show'))"
                    title="{{ __('admin.account.pw_show') }}" :title="show ? @js(__('admin.account.pw_hide')) : @js(__('admin.account.pw_show'))">
                <span x-show="!show" class="auth-eye-ico"><x-bs-admin::icon name="ri-eye" /></span>
                <span x-show="show" x-cloak class="auth-eye-ico"><x-bs-admin::icon name="ri-eye-off" /></span>
            </button>
        </div>
    </div>
    @if ($first)
        <p class="rp-hint" id="{{ $id }}-hint">{{ __($length > 20 ? 'signup.page.field.password_hint' : 'auth.reset_password_hint', ['min' => $length]) }}</p>
    @endif
    @if ($wrong)
        <x-bs-admin::auth-field-error :id="$id.'-error'">{{ $errors->first($id) }}</x-bs-admin::auth-field-error>
    @endif
</div>
