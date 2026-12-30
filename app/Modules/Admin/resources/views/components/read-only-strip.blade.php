@props([
    // what is read only and why, as two sentences of the screen's own
    'title',
    'text',
    // where the button leads: null = «Gói & mức dùng», and only while the platform invites to a higher plan and
    // the member may take one (UpgradeInvitation::asksMember()), else whom to ask; that screen needs `settings.manage`,
    // so a member who handles only the payments writes to the support mailbox instead; a string = that address; false = no button
    'href' => null,
    // whether the member is asked to take a higher plan, when the screen has asked already; null = asked here
    'offer' => null,
    // whom to ask, when the screen has its own words for it; null = whoever handles the website's payments
    'ask' => null,
])
@php
    // The «chỉ xem» strip over a screen the website's plan lets the member read but not write. It draws only
    // what it is told: the plan is the screen's question, and the server refuses the writes on its own.
    $invitation = app(\App\Modules\Admin\Support\UpgradeInvitation::class);
    $asked = $href === null && ($offer ?? $invitation->asksMember());
    $to = $href ?? match (true) {
        ! $asked => false,
        \Illuminate\Support\Facades\Gate::allows('settings.manage') => route('admin.settings.plan-usage').'#pu-plans',
        default => \App\Modules\Admin\Errors\SupportChannels::all()['mailto'],
    };
    $line = $href === null ? $invitation->askLine($asked) : null;
    $ask = $line === null ? null : ($ask ?? $line);
@endphp
<div {{ $attributes->class('flex flex-wrap items-start gap-x-3 gap-y-2 rounded-md border border-l-4 border-border border-l-warning-base bg-surface-muted px-3.5 py-2.5 text-[calc(0.875rem+var(--user-text-boost))] leading-normal text-text') }} role="status" data-read-only-strip>
    <x-bs-admin::icon name="ri-eye" class="mt-0.5 size-[calc(1.125rem+var(--user-text-boost))] shrink-0 text-warning-text" />
    <div class="min-w-0 flex-[1_1_220px] [overflow-wrap:anywhere]">
        <strong class="block font-semibold">{{ $title }}</strong>
        <span>{{ $text }}</span>
        @if ($ask !== null)
            <span data-plan-lock-ask>{{ $ask }}</span>
        @endif
    </div>
    @if ($to !== false && $to !== '')
        <x-bs-admin::button size="sm" variant="outline" color="secondary" class="max-w-full shrink-0 self-center" :href="$to">
            {{-- the button names where it goes: the plan screen, or else the support mailbox --}}
            <span>{{ __($href !== null || \Illuminate\Support\Facades\Gate::allows('settings.manage') ? 'admin.ro_strip.cta' : 'admin.pu.contact') }}</span><x-bs-admin::icon name="ri-arrow-right-up" class="size-4 shrink-0" />
        </x-bs-admin::button>
    @endif
</div>
