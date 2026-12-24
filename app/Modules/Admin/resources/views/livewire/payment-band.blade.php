{{-- How the payment of the website's plan stands (design board c-tao-website-chon-goi, part 5): the notice, then
     its one button beside the text, or on its own line across a phone. Empty when there is nothing to say. --}}
<div data-payment-band x-data x-on:payment-put-away.window="$nextTick(() => { const page = document.querySelector('main'); if (! page) { return } page.setAttribute('tabindex', '-1'); page.addEventListener('blur', () => page.removeAttribute('tabindex'), { once: true }); page.focus({ preventScroll: true }); })">
    @if ($band !== null)
        <div class="px-3 py-3 min-[600px]:px-4 lg:px-6">
            <x-bs-admin::alert :color="$band['tone']" :icon="$band['icon']" role="status" data-payment-state="{{ $band['kind'] }}">
                <div class="flex flex-wrap items-start gap-x-3.5 gap-y-2.5">
                    <span class="min-w-0 flex-[1_1_13.75rem] [overflow-wrap:anywhere]">{{ $band['text'] }}</span>
                    @if ($band['pay'])
                        <x-bs-admin::button size="lg" :href="route('admin.billing.order', ['code' => $band['code']])" class="shrink-0 max-[599.98px]:w-full">{{ __('admin.pb.how') }}</x-bs-admin::button>
                    @elseif ($band['mark'] !== null)
                        <x-bs-admin::button size="lg" variant="outline" color="neutral" class="shrink-0 max-[599.98px]:w-full" wire:click="seen('{{ $band['mark'] }}')" wire:loading.attr="disabled">{{ __('admin.pb.seen') }}</x-bs-admin::button>
                    @endif
                </div>
            </x-bs-admin::alert>
        </div>
    @endif
</div>
