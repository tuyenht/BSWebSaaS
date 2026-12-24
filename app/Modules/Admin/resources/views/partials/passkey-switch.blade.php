{{--
    The card of the switch «Cho phép đăng nhập không mật khẩu», on the website's «Bảo mật & Nâng cao» and on the
    console's «Bảo mật đăng nhập». The chip follows the saved switch, the switch the draft. The component has
    $passkeyOn, $passkeySavedOn, togglePasskey() and allowPasskey(), each checking who may turn it.
    Expects: $cardClass, $locked, $lead, $hint (or null).
--}}
@php
    $small = 'size-[min(1.5rem,calc(0.75rem+var(--user-text-boost)))] shrink-0';
    $chip = 'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-caption font-semibold';
@endphp
<section class="{{ $cardClass }}" aria-labelledby="pw-first-h" id="pw-first" data-passkey-switch>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
        <h2 id="pw-first-h" class="min-w-0 flex-[1_1_12em] text-[min(1.375rem,calc(1rem+var(--user-text-boost)))] leading-[1.4] font-semibold break-words text-text-strong">{{ __('admin.adv.pw.title') }}</h2>
        @if ($passkeySavedOn)
            <span class="{{ $chip }} bg-success-soft text-success-text" data-passkey-chip="on"><x-bs-admin::icon name="ri-checkbox-circle" class="{{ $small }}" />{{ __('admin.adv.sp.chip_on') }}</span>
        @else
            <span class="{{ $chip }} bg-surface-muted text-text-muted" data-passkey-chip="off"><x-bs-admin::icon name="ri-checkbox-blank-circle" class="{{ $small }}" />{{ __('admin.adv.sp.chip_off') }}</span>
        @endif
        <span class="inline-flex min-h-hit shrink-0 items-center">
            <button type="button" class="switch hit-area" role="switch" aria-checked="{{ $passkeyOn ? 'true' : 'false' }}" aria-labelledby="pw-first-h" aria-describedby="pw-first-d"
                    @if ($locked) disabled aria-disabled="true" @else wire:click="togglePasskey" @endif></button>
        </span>
    </div>
    <p class="m-0 max-w-[46rem] text-text [text-wrap:pretty]" id="pw-first-d">{{ $lead }}</p>
    @if ($hint !== null)
        <p class="m-0 max-w-[46rem] text-caption text-text-muted [text-wrap:pretty]">{{ $hint }}</p>
    @endif
</section>
