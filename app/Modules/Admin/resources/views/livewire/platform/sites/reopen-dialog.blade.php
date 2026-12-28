@php
    use App\Modules\Billing\Actions\ResumeIdleSite;

    $reasonMissing = $tried && ! ResumeIdleSite::saysSomething($reason);
    $retry = $failure !== '';
@endphp
{{-- One dialog for the website list and the website page. A page opens it with $dispatch('open-site-reopen', { ulid }).
     While it works it does not close, so its answer is always seen. --}}
<div x-data x-on:open-site-reopen.window="$wire.open($event.detail.ulid)">
    <x-bs-admin::modal model="isOpen" size="form" describedby="wn-reopen-d" wire:loading.attr="aria-busy" wire:target="submit"
        :title="__('admin.psites.reopen_title', ['name' => $siteName])" :close-label="__('admin.psites.reopen_close')">
        @if ($blocked !== '')
            <p id="wn-reopen-d" class="m-0 text-body text-text">
                {{ $pausedAt === '' ? __('admin.psites.reopen_kept') : __('admin.psites.reopen_kept_since', ['date' => $pausedAt]) }}
            </p>
            <x-bs-admin::alert color="warning" icon="ri-error-warning">
                {{ match (true) {
                    $blocked === 'trial_used' => __('admin.psites.reopen_trial_used'),
                    $max === null => __('admin.psites.reopen_over_limit'),
                    default => __('admin.psites.reopen_over_limit_max', ['max' => $max]),
                } }}
            </x-bs-admin::alert>
        @else
            <p id="wn-reopen-d" class="m-0 text-body text-text">
                {{ __('admin.psites.reopen_body') }}
                @if ($idleDays !== null){{ __('admin.psites.reopen_body_idle', ['days' => $idleDays]) }}@endif
            </p>
            @if ($failure !== '')
                <x-bs-admin::alert color="danger" icon="ri-close-circle">{{ __($failure === 'unchecked' ? 'admin.psites.reopen_unchecked' : 'admin.psites.reopen_failed') }}</x-bs-admin::alert>
            @endif

            {{-- The error shows once the field is left without a word in it, or after a try so (ResumeIdleSite::saysSomething). --}}
            <div x-data="{ left: false, get empty() { return ! /(?![\u115F\u1160\u3164\uFFA0])[\p{L}\p{N}]/u.test(this.$wire.reason ?? ''); } }" x-effect="if (! $wire.isOpen) left = false"
                 wire:key="wn-reason-{{ $siteUlid }}">
                <label for="wn-reason" class="mb-1.5 block text-body font-medium text-text-strong">
                    {{ __('admin.psites.reopen_reason') }} <span class="text-danger-text" aria-hidden="true">*</span><span class="sr-only">{{ __('admin.customers_dlg_required') }}</span>
                </label>
                <textarea id="wn-reason" wire:model="reason" maxlength="{{ ResumeIdleSite::REASON_MAX }}" rows="3"
                    placeholder="{{ __('admin.psites.reopen_reason_ph') }}" aria-describedby="wn-reason-h"
                    wire:loading.attr="readonly" wire:target="submit"
                    x-on:blur="left = true"
                    :aria-invalid="({{ $reasonMissing ? 'true' : 'false' }} || left) && empty ? 'true' : 'false'"
                    class="field block min-h-22 w-full resize-y rounded border border-border-input bg-surface px-3 py-2 text-body text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text"></textarea>
                <div id="wn-reason-h" class="mt-1.5 text-small">
                    <p x-show="({{ $reasonMissing ? 'true' : 'false' }} || left) && empty" @unless ($reasonMissing) x-cloak @endunless class="m-0 flex items-start gap-1.5 text-danger-text">
                        <x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-4 shrink-0" />{{ __('admin.psites.reopen_reason_error', ['ph' => __('admin.psites.reopen_reason_ph')]) }}
                    </p>
                </div>
            </div>
        @endif

        <x-slot:footer>
            {{-- the way out takes the focus first (board 04) --}}
            <x-bs-admin::button variant="outline" color="secondary" autofocus x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
            @if ($blocked === '')
                <x-bs-admin::button color="primary" wire:click="submit" wire:loading.attr="disabled" wire:target="submit">
                    <x-bs-admin::icon :name="$retry ? 'ri-refresh' : 'ri-play-circle'" class="size-4" wire:loading.remove wire:target="submit" />
                    <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="submit" />
                    <span wire:loading.remove wire:target="submit">{{ $retry ? __('admin.list.retry') : __('admin.psites.reopen_ok') }}</span>
                    <span wire:loading wire:target="submit">{{ __('admin.psites.reopen_working') }}</span>
                </x-bs-admin::button>
            @elseif ($customerUrl !== '')
                <x-bs-admin::button color="primary" :href="$customerUrl">
                    <x-bs-admin::icon name="ri-exchange" class="size-4" />{{ __('admin.psites.change_plan_at_customer') }}
                </x-bs-admin::button>
            @endif
        </x-slot:footer>
    </x-bs-admin::modal>
</div>
