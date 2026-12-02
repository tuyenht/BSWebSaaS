{{-- The right panel of «Trình dựng» for a chosen shared block (board 27:700-715): «Khối đang đặt ở đây» with
     its name, status, code, languages and how many places use it, what it means here, a draft's or a
     deleted block's warning, a missing language's note, then «Mở khối» (a new tab, for someone who may
     edit blocks) or, for a deleted block, «Bỏ khỏi trang»; «Trình bày» says why its look is not set here.
     Takes $i, $ref (what the block says, null when deleted), $selName, $askDelete, $localeLabel and $unit. --}}
@php
    $rpState = $ref === null ? 'gone' : ($ref['draft'] ? 'draft' : 'ok');
    $rpOpen = $ref['href'] ?? null;
    $rpGlyph = 'size-[calc(1rem+var(--user-text-boost)*0.5)] shrink-0';
@endphp
<section class="pb-card pb-card--ref" aria-labelledby="pb-ref-h-{{ $i }}" data-pb-ref="{{ $rpState }}">
    <h2 class="pb-card__h" id="pb-ref-h-{{ $i }}"><x-bs-admin::icon name="ri-stack" class="size-[calc(1rem+var(--user-text-boost)*0.5)] text-primary-text" />{{ __('entries.ref.panel_title') }}</h2>
    <p class="m-0 text-body font-bold text-text-strong [overflow-wrap:anywhere]">{{ $selName }}</p>
    <dl class="ref-card__dl">
        <div>
            <dt>{{ __('entries.ref.f_status') }}</dt>
            <dd>
                @if ($rpState === 'ok')
                    <x-bs-admin::icon name="ri-checkbox-circle" :class="$rpGlyph.' text-success-text'" />{{ __('entries.ref.st_published') }}
                @elseif ($rpState === 'draft')
                    <x-bs-admin::icon name="ri-draft" :class="$rpGlyph.' text-warning-text'" />{{ __('entries.ref.st_draft') }}
                @else
                    <x-bs-admin::icon name="ri-error-warning" :class="$rpGlyph.' text-danger-text'" />{{ __('entries.ref.st_gone') }}
                @endif
            </dd>
        </div>
        @if ($ref !== null)
            <div><dt>{{ __('entries.ref.f_key') }}</dt><dd><code>{{ $ref['key'] }}</code></dd></div>
            @if ($ref['langs'] !== '')
                <div><dt>{{ __('entries.ref.f_langs') }}</dt><dd>{{ $ref['langs'] }}</dd></div>
            @endif
            <div><dt>{{ __('entries.ref.f_uses') }}</dt><dd>{{ $ref['uses'] }}</dd></div>
        @endif
    </dl>
    <p class="m-0 text-small text-text">{{ match (true) {
        $ref === null => __('entries.ref.text_gone'),
        $rpOpen === null => __('entries.ref.text_nr'),
        default => __('entries.ref.text_ok'),
    } }}</p>
    @if ($rpState === 'draft')
        <p class="ref-card__w" data-k="draft"><x-bs-admin::icon name="ri-draft" :class="$rpGlyph" />{{ $rpOpen !== null ? __('entries.ref.warn_draft') : __('entries.ref.warn_draft_nr') }}</p>
    @elseif ($rpState === 'gone')
        <p class="ref-card__w" data-k="gone"><x-bs-admin::icon name="ri-delete-bin" :class="$rpGlyph" />{{ __('entries.ref.warn_gone') }}</p>
    @endif
    @if (($ref['loc'] ?? null) !== null)
        <p class="ref-card__w" data-k="loc"><x-bs-admin::icon name="ri-translate-2" :class="$rpGlyph" />{{ $ref['loc'] }}</p>
    @endif
    @if ($ref === null)
        <button type="button" class="pb-ib self-start text-danger-text" data-pb-ref-remove aria-label="{{ __('entries.ref.remove_named', ['name' => $selName]) }}"
                x-on:click="remove({{ $i }}, false, {{ \Illuminate\Support\Js::from($refUlid ?? null) }})" x-bind:disabled="busy">
            <x-bs-admin::icon name="ri-delete-bin" class="size-4" />{{ __('entries.ref.remove') }}
        </button>
    @elseif ($rpOpen !== null)
        <a href="{{ $rpOpen }}" target="_blank" rel="noopener" class="pb-ib self-start no-underline" data-pb-ref-open aria-label="{{ __('entries.ref.open_named', ['name' => $selName]) }}">
            <x-bs-admin::icon name="ri-external-link" class="size-4" />{{ __('entries.ref.open') }}
        </a>
        <p class="m-0 text-caption text-text-muted">{{ __('entries.ref.open_hint') }}</p>
    @endif
</section>
<section class="pb-card pb-card--ref" aria-labelledby="pb-ref-look-{{ $i }}">
    <h2 class="pb-card__h" id="pb-ref-look-{{ $i }}"><x-bs-admin::icon name="ri-palette" class="size-[calc(1rem+var(--user-text-boost)*0.5)] text-primary-text" />{{ __('entries.look_heading') }}</h2>
    <p class="pb-card__x">{{ __('entries.ref.look_note') }}</p>
</section>
