{{-- The question before the switch of partials/passkey-switch goes on. Expects: $lead, $points. --}}
<div>
    <x-bs-admin::modal model="askPasskey" alert describedby="pw-first-ask-d" :close-label="__('admin.close')">
        <x-slot:heading><span class="inline-flex items-start gap-3"><x-bs-admin::icon name="ri-fingerprint" class="mt-0.5 size-[calc(1.375rem+var(--user-text-boost))] shrink-0 text-warning-text" /><span>{{ __('admin.adv.pw.ask_title') }}</span></span></x-slot:heading>
        <p class="m-0" id="pw-first-ask-d" data-passkey-ask>{{ $lead }}</p>
        <ul class="m-0 flex list-disc flex-col gap-1.5 ps-[1.125rem]">
            @foreach ($points as $point)
                <li>{{ $point }}</li>
            @endforeach
        </ul>
        <x-slot:footer>
            <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
            <x-bs-admin::button color="primary" wire:click="allowPasskey" data-passkey-ask-ok wire:loading.attr="aria-busy" wire:target="allowPasskey">
                <x-bs-admin::icon name="ri-check" class="size-[min(1.5rem,calc(1rem+var(--user-text-boost)))] shrink-0" />{{ __('admin.adv.pw.ask_ok') }}
            </x-bs-admin::button>
        </x-slot:footer>
    </x-bs-admin::modal>
</div>
