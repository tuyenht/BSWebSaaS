{{--
    A paused free-trial website that stayed paused for this member (design board 02 «Tổng quan», the
    .tq-pz card): the icon, what holds it, what to do next, then the actions. One main button at most
    («Liên hệ hỗ trợ» to ask for a paid plan, as no screen of a paused website opens, or «Thử lại», which
    loads the page asked for again); the support desk is the quiet
    one beside it. Who may not take a plan reads whom to ask on a line of its own in the button's place.
    Below 440px of the card the buttons take its full width. Every sentence comes from
    AdminErrorPages::sitePaused().
--}}
@php
    /** @var array<string, mixed> $page */
    $card = $page['card'];
    $primary = $page['primary'];
@endphp
<div class="flex w-full justify-center py-[clamp(0.5rem,4vw,3rem)]" data-te-page="{{ $page['key'] }}">
    <section class="w-full min-w-0 max-w-[35rem] rounded-md border border-border bg-surface shadow-card @container" aria-labelledby="te-pz-t">
        <div class="flex flex-col items-start gap-3 p-[clamp(1rem,4vw,2rem)]">
            <span class="inline-flex size-14 shrink-0 items-center justify-center rounded-full bg-surface-hover text-primary-text" aria-hidden="true">
                <x-bs-admin::icon :name="$page['icon']" class="size-7" />
            </span>
            <h1 id="te-pz-t" class="m-0 text-[calc(1.25rem+var(--user-text-boost))] font-bold leading-[1.4] text-text-strong [overflow-wrap:anywhere]">{{ $page['title'] }}</h1>
            <p role="note" class="m-0 text-body leading-[1.6] text-text [overflow-wrap:anywhere]">{{ $page['line'] }}</p>
            <p class="m-0 text-body leading-[1.6] text-text [overflow-wrap:anywhere]">{{ $card['next'] }}</p>
            @if ($primary !== null || $card['upgrade'] !== null || $card['ask'] !== null || $card['call'] !== null)
                <div class="flex w-full flex-wrap gap-2 @max-[27.4375rem]:[&>*]:w-full">
                    @if ($card['upgrade'] !== null)
                        <x-bs-admin::plan-lock size="md" tone="primary" icon="ri-customer-service-2" :href="$card['upgrade']" :offer="true" :label="__('admin.pu.contact')" />
                    @elseif ($card['ask'] !== null)
                        <p data-plan-lock-ask class="m-0 basis-full text-small leading-normal text-text-muted [overflow-wrap:anywhere]">{{ $card['ask'] }}</p>
                    @endif
                    @if ($primary !== null)
                        <x-bs-admin::button data-te-action="{{ $primary['action'] }}">
                            <x-bs-admin::icon :name="$primary['icon']" class="size-ic" /><span>{{ $primary['label'] }}</span>
                        </x-bs-admin::button>
                    @endif
                    @if ($card['call'] !== null)
                        <x-bs-admin::button variant="outline" color="neutral" :href="$card['call']['href']" :navigate="false" class="max-w-full">
                            <x-bs-admin::icon :name="$card['call']['icon']" class="size-ic" /><span>{{ $card['call']['label'] }}</span>
                        </x-bs-admin::button>
                    @endif
                </div>
            @endif
        </div>
    </section>
</div>
