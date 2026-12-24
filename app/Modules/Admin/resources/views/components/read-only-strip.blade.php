@props([
    // what is read only and why, as two sentences of the screen's own
    'title',
    'text',
    // where the button leads: null = the platform's support mailbox, and only while the platform invites to a
    // higher plan and the member may see the plan (as PlanOffer); a string = that address; false = no button
    'href' => null,
    // whether the platform invites to a higher plan, when the screen has asked already; null = asked here
    'offer' => null,
])
@php
    // The «chỉ xem» strip over a screen the website's plan lets the member read but not write. It draws only
    // what it is told: the plan is the screen's question, and the server refuses the writes on its own.
    $to = $href ?? (($offer ?? app(\App\Modules\Admin\Support\UpgradeInvitation::class)->isOn()) && \Illuminate\Support\Facades\Gate::allows('settings.manage') ? \App\Modules\Admin\Errors\SupportChannels::all()['mailto'] : false);
@endphp
<div {{ $attributes->class('flex flex-wrap items-start gap-x-3 gap-y-2 rounded-md border border-l-4 border-border border-l-warning-base bg-surface-muted px-3.5 py-2.5 text-[calc(0.875rem+var(--user-text-boost))] leading-normal text-text') }} role="status" data-read-only-strip>
    <x-bs-admin::icon name="ri-eye" class="mt-0.5 size-[calc(1.125rem+var(--user-text-boost))] shrink-0 text-warning-text" />
    <div class="min-w-0 flex-[1_1_220px] [overflow-wrap:anywhere]">
        <strong class="block font-semibold">{{ $title }}</strong>
        <span>{{ $text }}</span>
    </div>
    @if ($to !== false && $to !== '')
        <x-bs-admin::button size="sm" variant="outline" color="secondary" class="max-w-full shrink-0 self-center" :href="$to" :navigate="false">
            <span>{{ __('admin.ro_strip.cta') }}</span><x-bs-admin::icon name="ri-arrow-right-up" class="size-4 shrink-0" />
        </x-bs-admin::button>
    @endif
</div>
