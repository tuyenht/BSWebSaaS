{{-- The builder's right panel (board 27:680-826). A block chosen in «Bố cục» shows its name, «Bỏ chọn»
     and its form — the same fields and «Trình bày» as the form under its row in the editor
     (builder/block-form, ids prefixed `pb-`, no «Lên» / «Xuống»: the rows move blocks), its fields in
     board 27's foldable groups (FieldGroups, the same groups in the phone drawer); a shared block
     says what it is and opens in the block library. With nothing chosen: «Khung trang» of a page, where the website's colours
     and type are set (for a member who may change them), «Trang này» and how to choose a block. Every
     block's form is drawn while the builder is open ($builderOpen: never for an editor that does not
     open it) and only the chosen one shown, so choosing needs no round trip. A drawer at 1023px and
     below. Takes $builder, $builderOpen, $blocks, $kinds, $schemas, $looks, $blockImageUrls,
     $refs, $prose, $frameCard, $sharedLock, $sharedWhy and $localeLabel. --}}
@php
    $idp = 'pb-';
    $moves = false;
    $grouped = true;
@endphp
<div class="pb-right" id="pb-right" role="complementary" aria-label="{{ __('entries.pb.panel') }}">
    <span class="pb-dclose">
        <button type="button" class="pb-ib pb-ib--sq border-0" x-ref="rightClose" x-on:click="closeDrawer()" title="{{ __('entries.pb.close_panel') }}" aria-label="{{ __('entries.pb.close_panel') }}">
            <x-bs-admin::icon name="ri-close" class="size-5" />
        </button>
    </span>

    {{-- the forms could not be drawn (formsKeeper in admin-builder.js): why, and «Thử lại». An alert only
         while it says something: the page is not drawn with an error box in it --}}
    <div class="shrink-0 px-[15px] pt-[15px]" x-show="formsErr !== null" style="display: none">
        <x-bs-admin::alert color="danger" icon="ri-error-warning" role="" x-bind:role="formsErr !== null ? 'alert' : null">
            <p class="m-0 mb-2" x-text="formsErr !== null ? formsText() : ''"></p>
            <x-bs-admin::button variant="outline" color="secondary" size="sm" x-on:click="formsRetry()">
                <x-bs-admin::icon name="ri-refresh" class="size-4" /> {{ __('catalog.ed.retry') }}
            </x-bs-admin::button>
        </x-bs-admin::alert>
    </div>

    @if (! $prose && $builderOpen)
        @foreach ($blocks as $i => $block)
            @php
                $i = (int) $i;
                $kind = $kinds[$block['type']] ?? \App\Modules\Admin\Support\BlockKinds::of($block['type']);
                $isRef = \App\Modules\Theme\Components\BlockReference::is($block);
                $refUlid = $isRef ? \App\Modules\Theme\Components\BlockReference::ulid($block) : null;
                $ref = $refUlid !== null ? (($refs ?? [])[$refUlid] ?? null) : null;
                $selName = $isRef ? ($ref['name'] ?? __('entries.ref.gone_name')) : $kind['label'];
            @endphp
            <div class="flex min-h-0 flex-1 flex-col" wire:key="pb-insp-{{ $i }}" x-show="sel === {{ $i }}" style="display: none"
                 role="group" aria-labelledby="pb-sel-{{ $i }}" data-pb-insp="{{ $i }}" x-on:pb-at="panelAt($event.detail)">
                <div class="pb-sel">
                    <span class="pb-sel__ic {{ $isRef ? 'bg-[color-mix(in_srgb,var(--color-primary-text)_12%,var(--color-surface))] text-primary-text' : $kind['tint'] }}" aria-hidden="true">
                        <x-bs-admin::icon :name="$isRef ? 'ri-stack' : $kind['icon']" class="size-[calc(1rem+var(--user-text-boost)*0.5)]" />
                    </span>
                    <span class="pb-sel__n" id="pb-sel-{{ $i }}">{{ $selName }}</span>
                    {{-- one line (board 27:734-738): the name wraps inside its own column, then «Sao chép khối» and
                         «Bỏ chọn khối» as icons with a tip and a name --}}
                    <span class="pb-sel__acts">
                        {{-- «Sao chép khối»: kept on the server for this member on this website, pasted from «Dán khối
                             đã sao chép» on another page --}}
                        <button type="button" class="pb-ib pb-ib--sq" x-on:click="copy({{ $i }})" x-bind:disabled="busy" data-pb-copy="{{ $i }}"
                                title="{{ __('entries.pb.copy') }}" aria-label="{{ __('entries.pb.copy_label') }}">
                            <x-bs-admin::icon name="ri-file-copy" class="size-[calc(0.875rem+var(--user-text-boost)*0.5)]" />
                        </button>
                        {{-- in the drawer of a narrow screen the one ✕ is «Đóng ngăn»: this one goes back, in words --}}
                        <button type="button" class="pb-ib pb-ib--sq pb-desel" x-on:click="deselect()" title="{{ __('entries.pb.deselect_tip') }}" aria-label="{{ __('entries.pb.deselect_label') }}">
                            <x-bs-admin::icon name="ri-close" class="pb-desel__x size-[calc(1.25rem+var(--user-text-boost)*0.5)]" />
                            <span class="pb-desel__t"><x-bs-admin::icon name="ri-arrow-go-back" class="size-[calc(0.875rem+var(--user-text-boost)*0.5)]" />{{ __('entries.pb.deselect') }}</span>
                        </button>
                    </span>
                </div>
                <div class="pb-sc">
                    <div class="pb-form">
                        @if ($isRef)
                            @include('admin::livewire.entries.partials.builder.ref-panel')
                        @else
                            @include('admin::livewire.entries.partials.builder.block-form')
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    @endif

    <div class="pb-sc p-[15px]" x-show="sel === null">
        @if ($frameCard !== null)
            @include('admin::livewire.entries.partials.builder.frame-card')
        @endif
        @if ($builder['theme'])
            <section class="pb-card" aria-labelledby="pb-theme-h">
                <h2 class="pb-card__h" id="pb-theme-h"><x-bs-admin::icon name="ri-palette" class="size-[calc(1rem+var(--user-text-boost)*0.5)] text-primary-text" />{{ __('entries.pb.theme_title') }}</h2>
                <p class="pb-card__x">{{ __('entries.pb.theme_text') }}</p>
                <a href="{{ $builder['theme'] }}" target="_blank" rel="noopener" class="pb-ib no-underline">
                    <x-bs-admin::icon name="ri-external-link" class="size-4" />{{ __('entries.pb.theme_open') }}<span class="sr-only"> {{ __('entries.pb.new_tab') }}</span>
                </a>
            </section>
        @endif
        @include('admin::livewire.entries.partials.builder.page-card')
        <p class="pb-pick m-0">
            <span aria-hidden="true"><x-bs-admin::icon name="ri-cursor" class="size-[calc(1.375rem+var(--user-text-boost)*0.5)]" /></span>
            {{ __('entries.pb.pick_hint') }}
        </p>
    </div>
</div>
