@props([
    'color' => 'primary',
    'variant' => 'solid',
    'size' => 'md',
    'type' => 'button',
    'href' => null,
    'icon' => false,
    'navigate' => true,
    'label' => null,
    'short' => null,
    'framedNarrow' => false,
])
@php
    // Mirrors Velzon .btn / .btn-soft-* / .btn-outline-* / .btn-ghost-*.
    // Deviation: Velzon solid hover uses the per-color *-text-emphasis shade; we use
    // hover:brightness-95 (uniform darken) to avoid per-color shade tokens — same effect.
    // The brand navy as TEXT, BORDER or RING is `accent` (the dark scheme lightens it — navy on
    // the dark surface reads 1.8:1); as a FILL under white text it stays `admin-primary`.
    // Semantic colors the same way: white text sits on the `*-solid` fill, the hue as text or
    // border is `*-text`; warning keeps its fill and takes dark text (white on it reads 1.8:1).
    // Keyboard focus is the shared focus ring (app.css :focus-visible), not a per-color ring.
    // Heights come from the control-size tokens (app.css, docs/notes/design-tokens.md §2.5), which
    // grow with the user's text size: md is a main button (40 → 44), sm a button on a list row or
    // inline (36 → 44). The touch area stays 44 through hit-area. A long label wraps instead of
    // running out of the button; `icon` makes a square button for a lone icon with an aria-label.
    // A link opens in place through wire:navigate; `:navigate="false"` keeps it a plain link (a
    // page on the public website in a new tab). A mailto: or tel: link is always left to the browser.
    // `label` draws the words after the slot (the icon); with `short` too, below 768px the button shows only
    // the short word ("+ Thêm") while its name stays the full label (in a span read by screen readers only),
    // and the short word contains in every language a word of that name (label in name). When the label does
    // not hold the short word (the board names the button «Tạo nhóm», phones show «+ Thêm»), the short word is
    // read too, before the label, so the name on a phone still holds what is seen.
    // The `end` slot draws after the words (the ▾ of a button that opens a menu).
    // A toggle (aria-pressed) shows its on state: the accent edge and ink on a soft accent fill, bold.
    // `variant="outline" color="neutral"` is the quiet button beside a main one (design 01's "Bỏ thay
    // đổi"; the dashboard's and notifications' row buttons): the field edge (>= 3:1 on the card), the
    // card fill and body ink, a light grey on hover; its icon sits 6px from its words, and a label
    // that wraps keeps the page's alignment (as the hand-built copies it replaced drew it).
    // `variant="outline" color="secondary"` is the same button: every board draws a bordered button
    // beside a main one, or on a list row (board 10's «Sửa» / «Mục con»), as the plain `.sx-btn` (field
    // edge, card fill, body ink, its icon 6px from its words), never in the secondary hue.
    // `framed-narrow` gives a ghost button the field edge on the card fill where its container is
    // narrower than 900px (56.25rem), as board 10 draws «Thu gọn» beside «Lọc» on one tools row;
    // wider, it stays the plain ghost button. Off by default: every other ghost button is unchanged.
    // A button marked `aria-disabled="true"` (kept focusable so a tap can say why it is off) looks off
    // as the boards draw it (`.sx-btn[aria-disabled="true"]`): faded, with the not-allowed cursor.
    $neutral = $variant === 'outline' && in_array($color, ['neutral', 'secondary'], true);
    $base = 'hit-area inline-flex items-center justify-center '.($neutral ? 'gap-1.5' : 'gap-2 text-center').' rounded font-medium leading-tight transition-colors disabled:opacity-60 disabled:pointer-events-none aria-disabled:opacity-60 aria-disabled:cursor-not-allowed aria-disabled:filter-none aria-pressed:border-primary-text aria-pressed:bg-primary-soft aria-pressed:font-semibold aria-pressed:text-primary-text';

    $sizes = $icon ? [
        'sm' => 'size-control-row shrink-0 text-caption',
        'md' => 'size-control shrink-0 text-body',
        'lg' => 'size-hit shrink-0 text-lead',
    ] : [
        'sm' => 'min-h-control-row px-2.5 py-1 text-caption',
        'md' => 'min-h-control px-3.5 py-1.5 text-body',
        'lg' => 'min-h-hit px-5 py-2 text-lead',
    ];

    $solid = [
        'primary' => 'bg-admin-primary text-white shadow-sm hover:brightness-95',
        'secondary' => 'bg-admin-secondary-solid text-white shadow-sm hover:brightness-95',
        'success' => 'bg-admin-success-solid text-white shadow-sm hover:brightness-95',
        'info' => 'bg-admin-info-solid text-white shadow-sm hover:brightness-95',
        'warning' => 'bg-admin-warning text-admin-dark shadow-sm hover:brightness-95',
        'danger' => 'bg-admin-danger-solid text-white shadow-sm hover:brightness-95',
        'dark' => 'bg-admin-dark text-white shadow-sm hover:brightness-95',
        'light' => 'bg-admin-light text-admin-dark shadow-sm hover:brightness-95',
    ];

    $soft = [
        'primary' => 'bg-admin-primary/10 text-accent hover:bg-admin-primary hover:text-white',
        'secondary' => 'bg-admin-secondary/10 text-admin-secondary-text hover:bg-admin-secondary-solid hover:text-white',
        'success' => 'bg-admin-success/10 text-admin-success-text hover:bg-admin-success-solid hover:text-white',
        'info' => 'bg-admin-info/10 text-admin-info-text hover:bg-admin-info-solid hover:text-white',
        'warning' => 'bg-admin-warning/10 text-admin-warning-text hover:bg-admin-warning hover:text-admin-dark',
        'danger' => 'bg-admin-danger/10 text-admin-danger-text hover:bg-admin-danger-solid hover:text-white',
    ];

    $quiet = 'border border-border-input bg-surface text-text hover:bg-surface-hover hover:text-text-strong';
    $outline = [
        'primary' => 'border border-accent text-accent hover:bg-admin-primary hover:text-white',
        'secondary' => $quiet,
        'success' => 'border border-admin-success-text text-admin-success-text hover:bg-admin-success-solid hover:text-white',
        'danger' => 'border border-admin-danger-text text-admin-danger-text hover:bg-admin-danger-solid hover:text-white',
        'neutral' => $quiet,
    ];

    $ghost = [
        'primary' => 'text-accent hover:bg-admin-primary/10',
        'danger' => 'text-admin-danger-text hover:bg-admin-danger/10',
    ];

    $tone = match ($variant) {
        'soft' => $soft[$color] ?? $soft['primary'],
        'outline' => $outline[$color] ?? $outline['primary'],
        'ghost' => ($ghost[$color] ?? $ghost['primary']).($framedNarrow ? ' @max-[56.24rem]:border @max-[56.24rem]:border-border-input @max-[56.24rem]:bg-surface' : ''),
        default => $solid[$color] ?? $solid['primary'],
    };

    // drawn off, it does not light up under the mouse as a button that works; a solid one keeps its class, which
    // the off look cancels, as the browser may turn it on later without drawing it again
    if ($variant !== 'solid' && $attributes->get('aria-disabled') === 'true') {
        $tone = trim((string) preg_replace('/(?<!\S)hover:\S+\s*/', '', $tone));
    }

    $classes = trim($base.' '.($sizes[$size] ?? $sizes['md']).' '.$tone);
@endphp
@php
    // the words after the icon: the full label, or (with `short`) the full label for screen readers below 768
    // beside the short word drawn instead
    $words = match (true) {
        $label === null => '',
        $short === null => '<span>'.e($label).'</span>',
        mb_stripos($label, $short) !== false => '<span class="max-md:sr-only">'.e($label).'</span><span class="md:hidden" aria-hidden="true">'.e($short).'</span>',
        default => '<span class="md:hidden">'.e($short).'</span><span class="max-md:sr-only">'.e($label).'</span>',
    };
@endphp
@if ($href)
    <a href="{{ $href }}" @if ($navigate && ! preg_match('/^(mailto|tel):/i', (string) $href)) wire:navigate @endif {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}{!! $words !!}{{ $end ?? '' }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}{!! $words !!}{{ $end ?? '' }}</button>
@endif
