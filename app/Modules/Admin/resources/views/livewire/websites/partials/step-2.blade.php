{{-- Step 2: the plans on sale in one row that slides, its cards' rows level with each other. The radios give the arrow keys. --}}
<div class="{{ $card }}">
    <div class="{{ $body }}">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0 flex-[1_1_20rem]">
                <h2 class="{{ $h2 }}" tabindex="-1" data-nw-focus>{{ __('admin.nw.plans_title', ['name' => $shownName]) }}</h2>
                <p class="{{ $hint }} mt-1">{{ __('admin.nw.plans_text') }}</p>
            </div>
            @if ($months !== null)
                <div role="radiogroup" aria-label="{{ __('admin.nw.cycle') }}" class="inline-flex max-w-full flex-wrap overflow-hidden rounded border border-border-input">
                    {{-- a plan of the customer's own is paid by the month --}}
                    @foreach (['monthly' => __('admin.nw.monthly'), ...($custom !== null && $custom['own'] ? [] : ['yearly' => $months < 12 ? __('admin.nw.yearly', ['n' => $months]) : __('admin.nw.yearly_plain')])] as $key => $label)
                        <label class="{{ $seg }}" wire:key="nw-cycle-{{ $key }}"><input type="radio" name="nw-cycle" value="{{ $key }}" wire:model.live="cycle" class="sr-only">{{ $label }}</label>
                    @endforeach
                </div>
            @endif
        </div>
        <div class="flex min-w-0 flex-col gap-3.5" x-data="{
                 init() { this.$nextTick(() => this.reveal(false)); },
                 calm: () => matchMedia('(prefers-reduced-motion: reduce)').matches,
                 {{-- the picked card into view inside its row: the row moves, never the page --}}
                 reveal(slides) {
                     const row = this.$refs.row, one = row.querySelector('input:checked')?.closest('label');
                     if (! one) { return; }
                     const at = row.getBoundingClientRect(), card = one.getBoundingClientRect();
                     if (card.left >= at.left && card.right <= at.right) { return; }
                     row.scrollTo({ left: row.scrollLeft + card.left - at.left - 4, behavior: slides && ! this.calm() ? 'smooth' : 'auto' });
                 },
                 slide(by) {
                     const row = this.$refs.row, one = row.querySelector('label');
                     row.scrollBy({ left: by * ((one?.getBoundingClientRect().width ?? 220) + 12), behavior: this.calm() ? 'auto' : 'smooth' });
                 },
             }" x-on:nw-reveal.window="setTimeout(() => reveal(true), 30)">
            <div class="flex items-center gap-1.5">
                <span class="{{ $hint }} me-auto">{{ __('admin.nw.plans_slide', ['n' => count($cards)]) }}</span>
                <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="slide(-1)" :aria-label="__('admin.nw.plans_prev')"><x-bs-admin::icon name="ri-arrow-left-s" class="size-ic shrink-0" /></x-bs-admin::button>
                <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="slide(1)" :aria-label="__('admin.nw.plans_next')"><x-bs-admin::icon name="ri-arrow-right-s" class="size-ic shrink-0" /></x-bs-admin::button>
            </div>
            <div x-ref="row" x-on:change="reveal(true)" role="radiogroup" aria-label="{{ __('admin.nw.plans') }}"
                 class="relative grid snap-x auto-cols-[78%] grid-flow-col grid-rows-[repeat(7,auto)] gap-x-3 gap-y-1.5 overflow-x-auto overscroll-x-contain p-1 pb-2.5 @min-[43.75rem]/nw:auto-cols-[minmax(13.125rem,1fr)]">
                @foreach ($cards as $c)
                    <label wire:key="nw-plan-{{ $c['code'] }}{{ $c['off'] === '' ? '' : '-off' }}" data-nw-plan="{{ $c['code'] }}" @class([
                        'relative row-span-7 grid min-w-0 snap-start grid-rows-subgrid content-start rounded-md border bg-surface p-3.5 text-body text-text [overflow-wrap:anywhere]',
                        'has-[:checked]:border-primary-text has-[:checked]:shadow-[inset_0_0_0_1px_var(--color-primary-text)] has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-current',
                        'cursor-pointer border-border-strong hover:bg-surface-hover' => ! $c['soon'] && $c['off'] === '',
                        'cursor-not-allowed border-dashed border-border-strong bg-surface-muted' => $c['soon'] || $c['off'] !== '',
                    ])>
                        @if ($c['off'] !== '')
                            {{-- not for this customer: outside the group's arrow keys, with a place of its own on the Tab way; a press says why and picks nothing --}}
                            <input type="radio" name="nw-plan-off" aria-disabled="true" class="sr-only" data-nw-off="{{ $c['off'] }}" x-on:click.prevent="$dispatch('bs-toast', { text: {{ Js::from($offReasons[$c['code']]) }}, tone: 'warn' })">
                        @else
                        <input type="radio" name="nw-plan" value="{{ $c['code'] }}" class="sr-only" @checked($c['code'] === $plan['code']) @disabled($c['soon']) wire:model.live="planCode">
                        @endif
                        <span class="min-h-5">
                            @if ($c['off'] === 'trial_used')
                                <x-bs-admin::badge soft pill color="warning">{{ __('admin.nw.tag_used') }}</x-bs-admin::badge>
                            @elseif ($c['off'] !== '')
                                <x-bs-admin::badge soft pill color="warning">{{ __('admin.nw.tag_off') }}</x-bs-admin::badge>
                            @elseif ($c['soon'])
                                <x-bs-admin::badge soft pill color="warning">{{ __('admin.nw.tag_soon') }}</x-bs-admin::badge>
                            @elseif ($c['suits'])
                                <x-bs-admin::badge soft pill color="info">{{ __('admin.nw.tag_suits') }}</x-bs-admin::badge>
                            @endif
                        </span>
                        <span class="font-semibold text-text-strong">{{ $c['name'] }}</span>
                        <span class="text-small text-text-muted">{{ $c['fit'] }}</span>
                        <span class="whitespace-nowrap text-lead font-semibold tabular-nums text-text-strong">@if ($c['price'] !== null){{ $yearly && $c['priceYear'] !== null ? $c['priceYear'] : $c['price'] }}@if (! $c['free']) <span class="text-small font-normal text-text-muted">{{ __('admin.nw.a_month') }}</span>@endif @endif</span>
                        <span class="text-small text-text-muted">{{ $c['note'] }}</span>
                        <span @class(['text-small font-semibold text-text-strong', 'border-y border-border py-1.5' => $c['spec'] !== ''])>{{ $c['spec'] }}</span>
                        <ul class="m-0 list-disc ps-4 text-small">
                            @foreach ($c['gives'] as $give)<li>{{ $give }}</li>@endforeach
                        </ul>
                    </label>
                @endforeach
            </div>
        </div>
    </div>
</div>
@if ($custom !== null || $fixed)
    @include('admin::livewire.websites.partials.custom')
@endif
@if ($serviceRows !== [])
    @include('admin::livewire.websites.partials.services')
@endif
