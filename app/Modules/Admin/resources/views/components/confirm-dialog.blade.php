@props([
    'model' => null,
    'state' => null,
    'title' => '',
    'icon' => 'ri-information',
    'danger' => false,
    'warning' => false,
    'ok' => '',
    'confirm',
    'cancel',
    'cancelLabel' => null,
    'okIcon' => 'ri-delete-bin',
    'changeIcon' => null,
    'busy' => null,
    'off' => null,
    'offWhy' => null,
    'wide' => false,
])
@php
    // A question before a change (design 21 .tm-dlg.sm, role=alertdialog): an icon box, the
    // question as its title, one line per consequence (the slot: <x-bs-admin::confirm-line>), then
    // [Hủy] and the change. Hủy takes the focus first, so Enter never makes the change by
    // accident; Escape and the backdrop cancel. A change that cannot be undone is `danger` (the
    // red button with the bin) and says so in its lines; `warning` tints only the icon box for a
    // change that can be undone but takes something off the website. `model` is the host's open flag
    // (entangled); `confirm` and `cancel` are the host's public methods. Below 600px it is a sheet
    // from the bottom with its buttons stacked, the change on top. The `alt` slot holds a second
    // way through (buttons between Hủy and the change). `cancel-label` renames Hủy where the
    // question itself is about cancelling something ("Giữ lời mời"). `ok` false = there is nothing to go on to:
    // the dialog only says why, with its one button to close it. `ok-icon` names the danger
    // button's icon when the change is not a delete ("Kết thúc phiên": ri-logout-box-r). `wide`: 520px,
    // for three buttons with long words on one line.
    //
    // A screen that keeps its state in the browser passes `state` instead of `model`: an Alpine
    // expression for its question object { title, ok, danger } — the dialog is open while it is set
    // and draws its title, its change button and its danger look from it; `confirm` and `cancel`
    // are then Alpine calls ("askOk()"); `warning` tints its icon box, and `change-icon` draws an icon
    // on the change's plain button ("Chọn tệp thay thế": ri-upload-2). Focus goes back to where it was when the dialog closes.
    // `busy` (Alpine only, optional) is an expression that holds while the host's answer is on its
    // way: Hủy and the change are then aria-busy and aria-disabled (faded, still focusable), so a press
    // or Escape that has to wait for it shows why (the host's `alt` buttons bind the same themselves).
    // `off` (Alpine only, optional) holds while the change cannot be made at all: its button is then
    // aria-disabled (faded, still focusable: the focus is not lost when it turns off under it), the host's
    // `confirm` does nothing, and the slot says why, in the element whose id is `off-why`.
    $alpine = $state !== null;
    $busyBind = $alpine && $busy !== null
        ? ['x-bind:aria-busy' => "({$busy}) ? 'true' : 'false'", 'x-bind:aria-disabled' => "({$busy}) ? 'true' : 'false'"]
        : [];
    $changeBind = $alpine && $off !== null
        ? ['x-bind:aria-disabled' => '('.($busy !== null ? "({$busy}) || " : '')."({$off})) ? 'true' : 'false'"] + $busyBind
            + ($offWhy !== null ? ['x-bind:aria-describedby' => "({$off}) ? '{$offWhy}' : null"] : [])
        : $busyBind;
    $seed = substr(md5((string) ($model ?? $state)), 0, 8);
    $tid = 'confirm-title-'.$seed;
    $did = 'confirm-lines-'.$seed;
    //
    // `open` is whether the question is shown (what the page's lock asks every dialog, DialogLock). With
    // `model` the host's flag is `flag`: Hủy, Escape and the backdrop hide the dialog in the browser at once (`shut`), then
    // call the host's `cancel`, which resets the question on the server (#[Renderless] where nothing it
    // resets is drawn outside the dialog). The next time the server opens it, `shut` is dropped; a cancel
    // that fails (lost connection, a refused guard) shows the dialog again, as the server still has it open.
    $cancelCall = $alpine ? $cancel : 'dismiss()';
    $release = \App\Modules\Admin\Support\DialogLock::RELEASE;
    $data = $alpine
        ? '{ get open() { return !!('.$state.'); }, '.$release.' }'
        : "{ flag: \$wire.entangle('".$model."').live, shut: false, get open() { return !! this.flag && ! this.shut; }, opener: null,"
            ." init() { this.\$watch('flag', (v) => { if (v) { this.shut = false; } });"
            // the trap gives the focus back to what had it as it started: nothing, when the opener was turned off by then
            ." this.\$watch('open', (v) => { if (v) { this.opener = window.bsOpener?.(this.\$root) ?? null; return; }"
            ." const back = this.opener; this.opener = null; this.\$nextTick(() => setTimeout(() => { const at = document.activeElement; if (back && back.isConnected && (at === document.body || this.\$root.contains(at))) back.focus(); })); }); }, dismiss() { this.shut = true; this.\$wire.".$cancel.'().catch(() => { this.shut = false; }); }, '.$release.' }';
@endphp
<div x-data="{{ $data }}" data-bs-modal
     x-effect="if (open) { document.body.style.overflow = 'hidden'; } else { unlock(); }"
     @keydown.escape.window="open && {{ $cancelCall }}">
    <div x-show="open" x-cloak class="fixed inset-0 z-90 flex items-end justify-center min-[600px]:items-center min-[600px]:p-4">
        <div x-show="open" x-transition.opacity @click="{{ $cancelCall }}" class="absolute inset-0 bg-gray-900/45"></div>

        <div x-show="open" x-transition x-trap="$drawn(open)"
             role="alertdialog" aria-modal="true" aria-labelledby="{{ $tid }}" aria-describedby="{{ $did }}"
             @class(['relative flex max-h-[92dvh] w-full flex-col rounded-t-xl bg-surface shadow-lg min-[600px]:max-h-[calc(100dvh-2rem)] min-[600px]:rounded-md', $wide ? 'min-[600px]:max-w-130' : 'min-[600px]:max-w-120'])>
            <div class="flex min-h-0 flex-1 flex-col gap-2.5 overflow-auto px-5.5 pt-5 pb-4">
                <div class="flex items-center gap-3">
                    @if ($alpine)
                        <span class="inline-flex size-9 shrink-0 items-center justify-center rounded-lg"
                              x-bind:class="({{ $state }})?.danger ? 'bg-danger-soft text-danger-text' : '{{ $warning ? 'bg-warning-soft text-warning-text' : 'bg-primary-soft text-primary-text' }}'">
                            <x-bs-admin::icon :name="$icon" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))]" />
                        </span>
                        <h2 id="{{ $tid }}" class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]" x-text="({{ $state }})?.title"></h2>
                    @else
                        <span @class([
                            'inline-flex size-9 shrink-0 items-center justify-center rounded-lg',
                            'bg-danger-soft text-danger-text' => $danger,
                            'bg-warning-soft text-warning-text' => $warning && ! $danger,
                            'bg-primary-soft text-primary-text' => ! $danger && ! $warning,
                        ])>
                            <x-bs-admin::icon :name="$icon" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))]" />
                        </span>
                        <h2 id="{{ $tid }}" class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]">{{ $title }}</h2>
                    @endif
                </div>
                <div id="{{ $did }}" class="flex flex-col gap-1.5 text-body leading-relaxed">{{ $slot }}</div>
            </div>
            <div class="flex flex-wrap justify-end gap-2 border-t border-border bg-surface-muted px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] max-[599.98px]:flex-col-reverse max-[599.98px]:*:w-full">
                @if ($alpine)
                    <x-bs-admin::button variant="outline" color="secondary" autofocus x-on:click="{{ $cancel }}" :attributes="new \Illuminate\View\ComponentAttributeBag($busyBind)">{{ $cancelLabel ?? __('admin.cancel') }}</x-bs-admin::button>
                    {{ $alt ?? '' }}
                    {{-- two buttons, so a danger confirm keeps the danger colours for hover and press too --}}
                    <x-bs-admin::button x-show="!({{ $state }})?.danger" x-on:click="{{ $confirm }}" :attributes="new \Illuminate\View\ComponentAttributeBag($changeBind)">
                        @if ($changeIcon)<x-bs-admin::icon :name="$changeIcon" class="size-[calc(1rem+var(--user-text-boost))]" />@endif
                        <span x-text="({{ $state }})?.ok || @js(__('admin.confirm'))">{{ __('admin.confirm') }}</span>
                    </x-bs-admin::button>
                    <x-bs-admin::button color="danger" x-show="({{ $state }})?.danger" x-cloak x-on:click="{{ $confirm }}" :attributes="new \Illuminate\View\ComponentAttributeBag($changeBind)">
                        <x-bs-admin::icon :name="$okIcon" class="size-ic" />
                        <span x-text="({{ $state }})?.ok || @js(__('admin.confirm'))">{{ __('admin.confirm') }}</span>
                    </x-bs-admin::button>
                @else
                    <x-bs-admin::button variant="outline" color="secondary" autofocus x-on:click="dismiss()">{{ $cancelLabel ?? __('admin.cancel') }}</x-bs-admin::button>
                    {{ $alt ?? '' }}
                    @if ($ok !== false)
                    <x-bs-admin::button :color="$danger ? 'danger' : 'primary'" wire:click="{{ $confirm }}">
                        @if ($danger)<x-bs-admin::icon :name="$okIcon" class="size-ic" />@endif
                        {{-- a host fills its labels only when it opens the dialog: closed, the button still has a name --}}
                        <span>{{ $ok !== '' ? $ok : __('admin.confirm') }}</span>
                    </x-bs-admin::button>
                    @endif
                @endif
            </div>
        </div>
    </div>
</div>
