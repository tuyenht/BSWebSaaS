@php
    // «Tạo website mới» (design board c-tao-website-chon-goi): details, plan, confirmation, then the order to pay.
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $body = 'flex min-w-0 flex-col gap-3.5 p-4';
    $h2 = 'm-0 text-lead font-semibold leading-[1.4] text-text-strong [overflow-wrap:anywhere]';
    $hint = 'm-0 text-small text-text-muted';
    $lab = 'mb-1.5 block text-body font-medium text-text';
    $seg = 'flex min-h-control cursor-pointer items-center gap-1.5 px-3.5 py-1.5 text-body text-text any-pointer-coarse:min-h-hit has-[:checked]:bg-primary has-[:checked]:text-white has-[:focus-visible]:outline-2 has-[:focus-visible]:-outline-offset-4 has-[:focus-visible]:outline-current';
    $shownName = $website !== '' ? $website : (trim($name) === '' ? __('admin.nw.unnamed') : trim($name));
    $form = $mode === 'form';
@endphp
<div class="@container/nw mx-auto flex w-full max-w-[70rem] min-w-0 flex-col gap-4" data-nw-mode="{{ $mode }}"
     x-data="{
         go(at) { setTimeout(() => { const t = $el.querySelector(at); t?.focus(); t?.scrollIntoView({ block: 'nearest' }); }, 30); },
         {{-- written by the features' own script (admin-new-plan.js): a price is on its way; it could not be worked out --}}
         waits: false,
         stuck: false,
     }"
     {{-- «Thử lại» of a part that did not arrive goes away with its press: to the heading of what it stands in --}}
     x-on:click="if ($event.target.closest('[data-bs-lazy-retry]')) go($event.target.closest('[data-bs-lazy=bsNewPlan]') ? '[data-nw-custom]' : '[data-nw-focus]')"
     x-on:nw-focus.window="go($event.detail.at)">
    <div class="min-w-0">
        <h1 class="m-0 text-[calc(1.25rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong">{{ __('admin.nw.title') }}</h1>
        <p class="{{ $hint }} mt-1">{{ __('admin.nw.lead') }}</p>
    </div>

    @if ($mode === 'gate')
        <x-bs-admin::state-card state="noperm" align="start" :title="__('admin.nw.gate_title')" tabindex="-1" data-nw-gate>
            <p class="m-0 max-w-[62ch] text-body">
                @if (in_array($gate, ['support_session', 'no_owner'], true))
                    {{ __('provisioning.paid_website.'.$gate) }}
                @else
                    {{ $owner === null ? __('admin.nw.gate_text_nobody') : __('admin.nw.gate_text', ['owner' => $owner]) }}
                @endif
            </p>
            <x-slot:actions>
                @if ($ask !== null && $ask['sentOn'] === null)
                    <x-bs-admin::button color="primary" wire:click="askOwner" wire:loading.attr="disabled" wire:target="askOwner" data-nw-ask><x-bs-admin::icon name="ri-mail-send" class="size-ic shrink-0" /> {{ __('admin.nw.ask_button', ['owner' => $ask['owner']]) }}</x-bs-admin::button>
                @elseif ($ask !== null)
                    <span class="self-center text-body text-text-muted" tabindex="-1" data-nw-asked>{{ __('admin.nw.ask_sent', ['day' => $ask['sentOn']]) }}</span>
                @endif
                <x-bs-admin::button variant="outline" color="secondary" :href="route('admin.dashboard')">{{ __('admin.state.back') }}</x-bs-admin::button>
            </x-slot:actions>
        </x-bs-admin::state-card>
    @elseif ($mode === 'closed')
        <x-bs-admin::alert color="warning" icon="ri-bank-card" role="status" tabindex="-1" data-nw-focus data-nw-notice>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <span class="flex-[1_1_16.25rem]"><b>{{ __('admin.nw.cannot_buy') }}</b> {{ __('billing.refusal.checkout_off') }}</span>
                @if ($contact !== '')
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" :href="$contact" :navigate="false">{{ __('admin.nw.contact') }}</x-bs-admin::button>
                @endif
            </div>
        </x-bs-admin::alert>
        <div><x-bs-admin::button variant="outline" color="secondary" :href="route('admin.dashboard')">{{ __('admin.state.back') }}</x-bs-admin::button></div>
    @elseif ($mode === 'error')
        <x-bs-admin::state-card state="error" icon="ri-error-warning" align="start" :title="$unread" tabindex="-1" data-nw-focus wire:loading.remove wire:target="reload">
            <p>{{ __('admin.nw.error_text') }}</p>
            <x-slot:actions>
                <x-bs-admin::button color="primary" wire:click="reload"><x-bs-admin::icon name="ri-refresh" class="size-ic shrink-0" /> {{ __('admin.nw.retry') }}</x-bs-admin::button>
            </x-slot:actions>
        </x-bs-admin::state-card>
        <div class="{{ $card }}" wire:loading.block wire:target="reload">
            <div class="{{ $body }}" aria-hidden="true"><x-bs-admin::skeleton class="h-3.5 w-1/3" /><x-bs-admin::skeleton class="h-3.5 w-11/12" /><x-bs-admin::skeleton class="h-3.5 w-3/4" /></div>
            <x-bs-admin::sr-live>{{ __('admin.nw.loading') }}</x-bs-admin::sr-live>
        </div>
    @elseif ($mode === 'running')
        @include('admin::livewire.websites.partials.ask', ['every' => 2500])
        <x-bs-admin::sr-live>{{ __('admin.nw.running', ['name' => $shownName]) }}</x-bs-admin::sr-live>
        <div class="{{ $card }}">
            <div class="{{ $body }}">
                <h2 class="{{ $h2 }}" tabindex="-1" data-nw-focus>{{ __('admin.nw.running', ['name' => $shownName]) }}</h2>
                <p class="{{ $hint }}">{{ __('admin.nw.running_text') }}</p>
                <div role="progressbar" aria-label="{{ __('admin.nw.progress') }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}" class="h-2 overflow-hidden rounded bg-surface-hover">
                    <div class="h-full bg-primary transition-[width] motion-reduce:transition-none" style="width: {{ $percent }}%"></div>
                </div>
                @if ($address !== '')
                    <p class="{{ $hint }} [overflow-wrap:anywhere]">{{ __('admin.nw.preparing', ['host' => \App\Modules\Admin\Support\Sites\NewWebsiteAddress::host($address)]) }}</p>
                @endif
            </div>
        </div>
    @elseif ($mode === 'opened')
        @include('admin::livewire.websites.partials.opened')
    @elseif ($mode === 'over')
        @if ($end === 'paid' && $opens)
            {{-- paying opens a paused website a moment later: the link to it comes then; one still paused after ten minutes is paused for another reason --}}
            @include('admin::livewire.websites.partials.ask', ['every' => 30000, 'most' => 20])
        @endif
        <x-bs-admin::state-card state="empty" icon="ri-check" align="start" :title="__($end === '' ? 'admin.nw.over_title' : 'admin.nw.'.$end.'_title')" tabindex="-1" data-nw-focus data-nw-end="{{ $end }}">
            <p>{{ __($end === '' ? 'admin.nw.over_text' : 'admin.nw.'.$end.'_text', ['name' => $name]) }}</p>
            <x-slot:actions>
                @if ($end === 'paid' && $adminUrl !== null)
                    <x-bs-admin::button color="primary" :href="$adminUrl" :navigate="false" target="_blank" rel="noopener"><x-bs-admin::icon name="ri-external-link" class="size-ic shrink-0" /> {{ __('admin.nw.open_admin') }}</x-bs-admin::button>
                @endif
                <x-bs-admin::button variant="outline" color="secondary" wire:click="another">{{ __('admin.nw.another') }}</x-bs-admin::button>
            </x-slot:actions>
        </x-bs-admin::state-card>
    @elseif ($mode === 'order')
        @include('admin::livewire.websites.partials.'.($paper === null ? 'pay' : 'request'))
    @else
        <ol class="m-0 flex list-none flex-wrap gap-2 p-0" aria-label="{{ __('admin.nw.steps') }}">
            @foreach ([1, 2, 3] as $n)
                <li @if ($step === $n) aria-current="step" @endif @class([
                    'flex items-center gap-2 rounded-full px-3 py-1.5 text-body font-medium',
                    'bg-primary text-white' => $step === $n,
                    'bg-success-soft text-success-text' => $step > $n,
                    'bg-surface-hover text-text-muted' => $step < $n,
                ])><b class="tabular-nums">{{ $n }}</b> {{ __('admin.nw.step_'.$n) }}</li>
            @endforeach
        </ol>

        @if ($notice !== null)
            <x-bs-admin::alert :color="$notice['color']" :icon="$notice['icon']" tabindex="-1" data-nw-notice data-nw-refusal="{{ $refusal }}">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <span class="min-w-0 flex-[1_1_16.25rem]"><b>{{ $notice['title'] }}</b> {{ $notice['text'] }}</span>
                    @if ($notice['does'] === 'press')
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="press" wire:loading.attr="disabled" wire:target="press">{{ __('admin.nw.retry') }}</x-bs-admin::button>
                    @elseif ($notice['does'] === 'contact' && $contact !== '')
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" :href="$contact" :navigate="false">{{ __('admin.nw.contact') }}</x-bs-admin::button>
                    @endif
                </div>
            </x-bs-admin::alert>
        @endif

        @include('admin::livewire.websites.partials.step-'.$step.($free ? '-free' : ''))

        <div class="{{ $card }} relative flex flex-wrap items-center justify-between gap-x-3 gap-y-2 p-4">
            {{-- read out by the live line, which holds the same words --}}
            <span class="min-w-0 text-small text-text-muted [overflow-wrap:anywhere]" aria-hidden="true" x-show="! waits">@foreach (explode(' · ', $foot) as $part)@if (! $loop->first) · @endif<span @class(['whitespace-nowrap' => ! $loop->first])>{{ $part }}</span>@endforeach</span>
            <span class="text-small text-text-muted" x-show="waits && ! stuck" style="display: none">{{ __('admin.nw.own_counting') }}</span>
            <span class="min-w-0 text-small text-danger-text [overflow-wrap:anywhere]" aria-hidden="true" x-show="stuck" style="display: none">{{ __('admin.nw.own_lost') }}</span>
            {{-- the one line read out: how many of a feature there are now, then what the answer says --}}
            <x-bs-admin::sr-live x-ref="say">{{ $custom !== null && $custom['own'] ? $custom['live'] : $foot }}</x-bs-admin::sr-live>
            <div class="flex flex-wrap gap-2">
                @if ($step > 1)
                    <x-bs-admin::button variant="outline" color="secondary" wire:click="back" wire:loading.attr="disabled" wire:target="press"><x-bs-admin::icon name="ri-arrow-left" class="size-ic shrink-0" /> {{ __('admin.back') }}</x-bs-admin::button>
                @endif
                <x-bs-admin::button variant="ghost" color="secondary" :href="route('admin.dashboard')">{{ __('admin.cancel') }}</x-bs-admin::button>
                @if ($step === 3)
                    <x-bs-admin::button color="primary" wire:click="press" wire:loading.attr="disabled" wire:target="press,back" data-nw-press>{{ __($free ? 'admin.nw.free_press' : 'admin.nw.press') }}</x-bs-admin::button>
                @else
                    <x-bs-admin::button color="primary" wire:click="next" x-bind:disabled="waits" wire:loading.attr="disabled" wire:target="next,back,planCode,cycle,asPlan,takeTip" data-nw-next>{{ __($step === 1 ? 'admin.nw.next_plan' : 'admin.nw.next') }} <x-bs-admin::icon name="ri-arrow-right" class="size-ic shrink-0" /></x-bs-admin::button>
                @endif
            </div>
        </div>
    @endif

    {{-- on every draw: the question stands down by itself once nothing entered is at stake --}}
    <x-bs-admin::unsaved-dialog :count="$form && $typed ? 1 : 0" :label="__('admin.nw.title')" :saveable="false" discard="discard"
        :body="__('admin.nw.leave')" :discard-label="__('admin.nw.leave_discard')" />
</div>
