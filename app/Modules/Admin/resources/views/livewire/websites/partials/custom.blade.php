{{--
    «Tùy chỉnh gói»: the features of the plan picked, to add to or leave out. A change shows at once and is sent once
    the customer pauses (resources/js/admin-new-plan.js, loaded with this block: nothing can be ticked before it is
    there); every amount comes back from the server. A button at its limit stays focusable, so the keyboard keeps its
    place; counts and figures are read out by the page's one live line.
--}}
<div class="{{ $card }}" data-nw-block>
    <div class="{{ $body }}">
        <h2 class="{{ $h2 }}" id="nw-custom-h" tabindex="-1" data-nw-custom>{{ __('admin.nw.own_title') }} <span class="text-small font-normal text-text-muted">· {{ __('admin.nw.own_lead') }}</span></h2>
        @if ($custom === null)
            <p class="{{ $hint }}" data-nw-fixed>{{ __($plan['free'] ? 'admin.nw.own_free' : 'admin.nw.own_fixed', ['plan' => $plan['name']]) }}</p>
        @else
            <div x-ignore wire:ignore.self wire:key="nw-own" data-bs-lazy="bsNewPlan" data-bs-lazy-keep x-data="bsNewPlan()" x-on:online.window="again()" x-on:visibilitychange.document="again()" x-init="['planCode', 'cycle'].forEach(of => $watch('$wire.' + of, () => mend()))" class="flex min-w-0 flex-col gap-3.5">
                <div data-bs-lazy-error>
                    <x-bs-admin::alert color="danger" icon="ri-wifi-off" role="status">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                            <span class="min-w-0 flex-[1_1_16.25rem]">{{ __('admin.nw.error_text') }}</span>
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" data-bs-lazy-retry>{{ __('admin.nw.retry') }}</x-bs-admin::button>
                        </div>
                    </x-bs-admin::alert>
                </div>
                @if ($custom['onePage'] !== null)
                    <p class="{{ $hint }}">{{ $custom['onePage'] }}</p>
                @endif
                <div class="flex min-w-0 flex-col" role="group" aria-labelledby="nw-custom-h" data-bs-lazy-wait inert x-bind:inert="false">
                    @foreach ($custom['rows'] as $f)
                        <div wire:key="nw-feature-{{ $f['key'] }}" data-nw-feature="{{ $f['key'] }}" data-name="{{ $f['name'] }}" data-max="{{ $f['max'] }}"
                             class="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-1.5 border-b border-dashed border-border py-2 last:border-b-0 @min-[35rem]/nw:grid @min-[35rem]/nw:grid-cols-[minmax(0,1fr)_auto_11rem]">
                            @if ($f['max'] === 1)
                                <label class="flex min-h-control min-w-0 grow cursor-pointer items-start gap-2.5 py-1 text-body text-text any-pointer-coarse:min-h-hit @min-[35rem]/nw:col-span-2">
                                    <input type="checkbox" class="tick-box mt-0.5" @checked($f['count'] > 0) x-bind:checked="held('{{ $f['key'] }}') > 0" x-on:change="tick($el, $el.checked ? 1 : 0)">
                                    <span class="min-w-0 [overflow-wrap:anywhere]"><b class="font-semibold text-text-strong">{{ $f['name'] }}</b>@if ($f['note'] !== '')<br><span class="text-small text-text-muted">{{ $f['note'] }}</span>@endif</span>
                                </label>
                            @else
                                <span class="min-w-0 flex-[1_1_8rem] text-body text-text [overflow-wrap:anywhere]"><b class="font-semibold text-text-strong">{{ $f['name'] }}</b>@if ($f['note'] !== '')<br><span class="text-small text-text-muted">{{ $f['note'] }}</span>@endif</span>
                                <span class="inline-flex shrink-0 items-stretch rounded border border-border-input bg-surface" role="group" aria-label="{{ $f['name'] }}: {{ $f['count'] }}" x-bind:aria-label="counted($el)">
                                    <x-bs-admin::button icon variant="ghost" color="secondary" x-on:click="step($el, -1)" :aria-label="__('admin.nw.own_less', ['name' => $f['name']])" :aria-disabled="$f['count'] > 0 ? 'false' : 'true'" x-bind:aria-disabled="held('{{ $f['key'] }}') > 0 ? 'false' : 'true'"><x-bs-admin::icon name="ri-subtract" class="size-ic shrink-0" /></x-bs-admin::button>
                                    <span class="grid min-w-10 place-items-center border-x border-border-input px-1 text-body font-semibold tabular-nums text-text-strong" x-text="held('{{ $f['key'] }}')">{{ $f['count'] }}</span>
                                    <x-bs-admin::button icon variant="ghost" color="secondary" x-on:click="step($el, 1)" :aria-label="__('admin.nw.own_add', ['name' => $f['name']])" :aria-disabled="$f['count'] < $f['max'] ? 'false' : 'true'" x-bind:aria-disabled="held('{{ $f['key'] }}') < {{ $f['max'] }} ? 'false' : 'true'"><x-bs-admin::icon name="ri-add" class="size-ic shrink-0" /></x-bs-admin::button>
                                </span>
                            @endif
                            <span class="flex min-w-0 basis-full flex-col text-body tabular-nums text-text-strong @min-[35rem]/nw:text-end"><span class="whitespace-nowrap">{{ $f['price'] }}</span><span class="text-small text-text-muted">{{ $f['per'] }}</span></span>
                        </div>
                    @endforeach
                </div>
                @foreach ($said as $words)
                    <x-bs-admin::alert color="info" icon="ri-information" role="status" data-nw-said wire:key="nw-said-{{ $loop->index }}">{{ $words }}</x-bs-admin::alert>
                @endforeach
                @if ($customRefused !== null)
                    <x-bs-admin::alert color="warning" icon="ri-price-tag-3" role="status" tabindex="-1" data-nw-notice data-nw-refusal="composition"><b>{{ __('admin.nw.cannot_buy') }}</b> {{ $customRefused }}</x-bs-admin::alert>
                @endif
                <x-bs-admin::alert color="danger" icon="ri-error-warning" role="note" x-show="stuck" style="display: none" data-nw-lost>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <span class="min-w-0 flex-[1_1_16.25rem]" x-ref="lost">{{ __('admin.nw.own_lost') }}</span>
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="price(0); go('[data-nw-custom]')">{{ __('admin.nw.retry') }}</x-bs-admin::button>
                    </div>
                </x-bs-admin::alert>
                @if ($custom['figures'] !== null)
                    <div class="transition-opacity motion-reduce:transition-none" x-bind:class="waits && 'opacity-60'" data-nw-figures>
                        <dl class="m-0 grid grid-cols-1 gap-px overflow-hidden rounded-md border border-border bg-border @min-[35rem]/nw:grid-cols-3">
                            @foreach ([[__('admin.nw.own_retail'), $custom['figures']['retail']], [$custom['figures']['savedLabel'], $custom['figures']['saved']], [$custom['figures']['priceLabel'], $custom['figures']['price']]] as [$what, $amount])
                                <div class="flex min-w-0 flex-col gap-0.5 bg-surface px-3.5 py-2.5"><dt class="text-small text-text-muted">{{ $what }}</dt><dd @class(['m-0 text-lead font-semibold tabular-nums', 'text-primary-text' => $loop->last, 'text-text-strong' => ! $loop->last])>{{ $amount }}</dd></div>
                            @endforeach
                        </dl>
                        @if ($custom['hint'] !== '')
                            <p class="{{ $hint }} mt-1.5">{{ $custom['hint'] }}</p>
                        @endif
                    </div>
                @endif
                @if ($custom['own'])
                    <div><x-bs-admin::button size="sm" variant="ghost" color="secondary" wire:click="asPlan" x-on:click="mend()" wire:loading.attr="disabled" wire:target="asPlan" data-nw-as-plan>{{ __('admin.nw.own_reset', ['plan' => $plan['name']]) }}</x-bs-admin::button></div>
                @endif
                @if ($custom['tip'] !== null)
                    <x-bs-admin::alert color="info" icon="ri-lightbulb" role="note" data-nw-tip>
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                            <span class="min-w-0 flex-[1_1_16.25rem]">{{ $custom['tip'] }}</span>
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="takeTip" x-bind:disabled="waits">{{ __('admin.nw.own_take') }}</x-bs-admin::button>
                        </div>
                    </x-bs-admin::alert>
                @endif
            </div>
        @endif
    </div>
</div>
