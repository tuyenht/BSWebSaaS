{{-- The builder's right panel (board 27:680-826). A block chosen in «Bố cục» shows its name, «Bỏ chọn»
     and its form — the same fields and «Trình bày» as the form under its row in the editor
     (builder/block-form, ids prefixed `pb-`, no «Lên» / «Xuống»: the rows move blocks); a shared block
     says what it is and opens in the block library. With nothing chosen: where the website's colours
     and type are set (for a member who may change them), «Trang này» and how to choose a block. Every
     block's form is drawn while the builder is open ($builderOpen: never for an editor that does not
     open it) and only the chosen one shown, so choosing needs no round trip. A drawer at 1023px and
     below. Takes $builder, $builderOpen, $blocks, $kinds, $schemas, $looks, $blockImageUrls,
     $goneProducts, $refs, $prose and $localeLabel. --}}
@php
    $idp = 'pb-';
    $moves = false;
@endphp
<div class="pb-right" id="pb-right" role="complementary" aria-label="{{ __('entries.pb.panel') }}">
    <span class="pb-dclose">
        <button type="button" class="pb-ib pb-ib--sq border-0" x-ref="rightClose" x-on:click="closeDrawer()" title="{{ __('entries.pb.close_panel') }}" aria-label="{{ __('entries.pb.close_panel') }}">
            <x-bs-admin::icon name="ri-close" class="size-5" />
        </button>
    </span>

    {{-- the forms could not be drawn (formsKeeper in admin-builder.js): why, and «Thử lại» --}}
    <span class="pb-vh" aria-live="assertive" x-text="formsErr !== null ? formsText() : ''"></span>
    <div class="shrink-0 px-[15px] pt-[15px]" x-show="formsErr !== null" style="display: none">
        <section class="pb-card">
            <p class="pb-card__x flex items-start gap-2"><x-bs-admin::icon name="ri-error-warning" class="size-5 shrink-0 text-danger-text" /><span x-text="formsErr !== null ? formsText() : ''"></span></p>
            <x-bs-admin::button variant="outline" color="secondary" size="sm" x-on:click="formsRetry()">
                <x-bs-admin::icon name="ri-refresh" class="size-4" /> {{ __('catalog.ed.retry') }}
            </x-bs-admin::button>
        </section>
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
                 role="group" aria-labelledby="pb-sel-{{ $i }}">
                <div class="pb-sel">
                    <span class="pb-sel__ic {{ $isRef ? 'bg-[color-mix(in_srgb,var(--color-primary-text)_12%,var(--color-surface))] text-primary-text' : $kind['tint'] }}" aria-hidden="true">
                        <x-bs-admin::icon :name="$isRef ? 'ri-stack' : $kind['icon']" class="size-[calc(1rem+var(--user-text-boost)*0.5)]" />
                    </span>
                    <span class="pb-sel__n" id="pb-sel-{{ $i }}">{{ $selName }}</span>
                    <button type="button" class="pb-ib ms-auto" x-on:click="deselect()" title="{{ __('entries.pb.deselect_tip') }}" aria-label="{{ __('entries.pb.deselect_label') }}">
                        <x-bs-admin::icon name="ri-close" class="size-4" />{{ __('entries.pb.deselect') }}
                    </button>
                </div>
                <div class="pb-sc">
                    <div class="pb-form">
                        @if ($isRef)
                            <p class="m-0 text-small text-text">{{ match (true) {
                                $ref === null => __('entries.ref.text_gone'),
                                ($ref['href'] ?? null) === null => __('entries.ref.text_nr'),
                                default => __('entries.ref.text_ok'),
                            } }}</p>
                            @if (($ref['href'] ?? null) !== null)
                                <a href="{{ $ref['href'] }}" target="_blank" rel="noopener" class="pb-ib self-start no-underline">
                                    <x-bs-admin::icon name="ri-external-link" class="size-4" />{{ __('entries.ref.open') }}<span class="sr-only"> {{ __('entries.pb.new_tab') }}</span>
                                </a>
                            @endif
                        @else
                            @include('admin::livewire.entries.partials.builder.block-form')
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    @endif

    <div class="pb-sc p-[15px]" x-show="sel === null">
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
