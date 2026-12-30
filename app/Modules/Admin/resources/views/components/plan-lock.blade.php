@props([
    // where the button leads: null = the plans on «Gói & mức dùng», or the support mailbox for a member who may not
    // open that screen (UpgradeInvitation::way()), a string = that address, false = no button (the feature is off for
    // this website, nothing to offer)
    'href' => null,
    // the button's words; «Xem gói nâng cấp» unless the screen says otherwise, and always «Liên hệ hỗ trợ» where
    // the lock itself leads to the support mailbox
    'label' => null,
    // the button's own icon, as each board draws it (none by default)
    'icon' => null,
    // quiet = the bordered .sx-btn (field edge, card fill) · accent = board «Gói & tính năng»'s .gt-mkb (brand
    // edge and ink) · primary = the main button of a plan dialog
    'tone' => 'quiet',
    'size' => 'sm',
    // a picture of the button (board «Gói & tính năng»'s preview of what a website sees): drawn, not a link
    'mock' => false,
    // with a title or words in the slot, the lock row: the lock, the feature's name, the line, then the button
    'title' => null,
    // stack = the button under the words (board «Gói & tính năng» .gt-mkr) · line = beside them, wrapping
    // under on a narrow screen (board «Thành viên» .tv-pl)
    'layout' => 'stack',
    'lock' => 'ri-lock-2',
    // whether this member may take a higher plan, when the screen has asked already; null = asked here, once there
    // is a button to draw (UpgradeInvitation::mayTake()). Who may not gets no button and reads whom to ask instead
    'offer' => null,
    // whom to ask, when the screen has its own words for it; null = whoever handles the website's payments
    'ask' => null,
])
@php
    // One plan lock for every admin screen that shows a feature outside the website's plan: what the feature
    // is, that the plan does not have it and, when there is a plan to offer, the bordered «Xem gói nâng cấp»
    // button (or «Liên hệ hỗ trợ», for a member who may not open the plans' screen). It draws only what it is told:
    // whether the plan has the feature is the screen's decision, and
    // every write behind a locked feature is still refused on the server. The button itself is only for a member who
    // may take a higher plan, asked here so that no screen can offer one to anybody else.
    $asks = ! $mock && $href !== false && ! ($offer ?? \App\Modules\Admin\Support\UpgradeInvitation::mayTake());
    $way = $href === null && ! $mock && ! $asks ? \App\Modules\Admin\Support\UpgradeInvitation::way() : null;
    $to = $way['href'] ?? $href;
    $words = $way !== null && ! $way['plans'] ? $way['label'] : ($label ?? __('admin.plan_lock.cta'));
    $icon = $icon !== null ? ($way['icon'] ?? $icon) : null;
    $glyph = $size === 'sm' ? 'size-[min(1.5rem,calc(0.875rem+var(--user-text-boost)))] shrink-0' : 'size-[min(1.5rem,calc(1rem+var(--user-text-boost)))] shrink-0';
    $row = $title !== null || $slot->isNotEmpty();
    $ctaAttrs = $row ? new \Illuminate\View\ComponentAttributeBag : $attributes;
    [$variant, $color] = match ($tone) {
        'accent' => ['outline', 'primary'],
        'primary' => ['solid', 'primary'],
        default => ['outline', 'secondary'],
    };
@endphp
@if ($row)
    <div data-plan-lock {{ $attributes->class([
        'flex min-w-0 items-start gap-2.5' => $layout === 'stack',
        'flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2' => $layout === 'line',
    ]) }}>
    @if ($layout === 'stack')
        <x-bs-admin::icon :name="$lock" class="mt-0.5 size-[calc(1.125rem+var(--user-text-boost))] shrink-0 text-text-muted" />
        <div class="flex min-w-0 flex-col items-start gap-1 text-caption">
            @if ($title !== null)<b class="text-text-strong">{{ $title }}</b>@endif
            @if ($slot->isNotEmpty())<span class="text-text-muted">{{ $slot }}</span>@endif
    @else
        <p class="m-0 flex min-w-0 items-start gap-1.5 text-small text-text-muted">
            <x-bs-admin::icon :name="$lock" class="mt-0.5 size-4 shrink-0" />
            <span>@if ($title !== null)<b class="text-text-strong">{{ $title }}</b> @endif{{ $slot }}</span>
        </p>
    @endif
@endif
@if ($mock)
    <span data-plan-lock-cta {{ $ctaAttrs->class(['inline-flex w-max max-w-full min-h-control-row items-center gap-1.5 rounded border border-primary-text px-2.5 font-semibold text-primary-text', 'mt-1' => $row && $layout === 'stack']) }}>
        @if ($icon)<x-bs-admin::icon :name="$icon" :class="$glyph" />@endif<span>{{ $words }}</span>
    </span>
@elseif ($asks)
    <span data-plan-lock-ask class="min-w-0 text-small text-text [overflow-wrap:anywhere]">{{ $ask ?? __('admin.plan_lock.ask') }}</span>
@elseif ($to !== null && $to !== false && $to !== '')
    <x-bs-admin::button data-plan-lock-cta :size="$size" :variant="$variant" :color="$color" :href="$to" :navigate="$way !== null" :attributes="$ctaAttrs->class(['max-w-full', 'mt-1' => $row && $layout === 'stack'])">
        @if ($icon)<x-bs-admin::icon :name="$icon" :class="$glyph" />@endif<span>{{ $words }}</span>
    </x-bs-admin::button>
@endif
@if ($row)
    @if ($layout === 'stack')
        </div>
    @endif
    </div>
@endif
