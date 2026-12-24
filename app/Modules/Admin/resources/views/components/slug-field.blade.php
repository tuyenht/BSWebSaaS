@props([
    'id',                  // the input's id; the hint and the notices take ids from it
    'label',
    'base',                // the public address before the slug, host first, no scheme (SeoFields::address()['base'])
    'live' => null,        // where visitors reach this version now, without the scheme (the published route), or null
    'saved' => '',         // the slug as saved
    'value' => '',         // the slug in the field now (the first paint, before the script takes over)
    'locale',
    'model' => 'slug',     // the Livewire property, sent as the field is left
    'chip' => null,        // the language code beside the label on a multi-language website
    'home' => null,        // the Home page: its locked path ("/", "/en"), shown instead of the field
    'homeHint' => null,
    'hint' => null,        // the line under the field (how a blank one is made)
    'placeholder' => null,
    'readonly' => false,
    'opens' => true,       // false: visitors cannot open the live address (its language, or the website's plan), so it is text
    'held' => false,       // a save goes into the pending change (EditsPendingChange): the live address moves only when that is applied
])
@php
    // ONE address field for every editor that gives content its own address (board 07 «Đường dẫn», used
    // by the post/page editor and the product editor): the part of the address before the slug inside the
    // field, the slug, then the whole address with «Mở trang» in a new tab and «Sao chép», or «có hiệu lực
    // sau khi đăng» while nothing is published. A live version whose address changes says, before the save,
    // that a 301 redirect will keep the old one working, and after the save that it was made (publishing
    // writes it: RouteSync). While the saves go into a pending change the save moves nothing, so the
    // promise is not made; once the change is applied the live address moves and the notice says so. A version in another language than the website's main one says its prefix;
    // Japanese and Chinese ask for a Latin address.
    $Js = \Illuminate\Support\Js::class;
    // every address is shown whole, as visitors open it (https:// first)
    $full = fn (string $address): string => preg_match('#^https?://#', $address) === 1 ? $address : 'https://'.$address;
    $host = strstr($base, '/', true);
    $host = $host === false ? $base : $host;
    $prefix = substr($base, strlen($host)) ?: '/';
    $base = $full($base);
    $origin = $full($host);
    $liveFull = $live !== null ? $full($live) : null;
    $default = app(\App\Modules\Tenancy\Context\SiteLocale::class)->default();
    $lang = \App\Modules\Admin\Support\LangBar::name($locale);
    // a sentence with the two addresses as code: its words around them, split at markers
    $split = fn (string $key): array => explode("\u{1}", str_replace("\u{2}", "\u{1}", __($key, ['old' => "\u{1}", 'new' => "\u{2}"])));
    $todo = $split('entries.ed.slug_301_todo');
    $done = $split('entries.ed.slug_301_done');
    $now = $home !== null ? $origin.$home : (trim((string) $value) === '' ? '' : $base.trim((string) $value));
    $isOpen = $opens && $liveFull !== null && $now === $liveFull;
    $code = 'font-mono [overflow-wrap:anywhere]';
    $note = 'mt-2 flex items-start gap-1.5 rounded-md px-2.5 py-[7px] text-caption leading-snug';
    $glyph = 'mt-px size-[1.15em] shrink-0';
    $config = [
        'base' => $base,
        'home' => $home !== null ? $origin.$home : null,
        'live' => $liveFull,
        'saved' => $saved,
        'copied' => __('entries.link_copied', ['url' => '__URL__']),
        'fail' => __('entries.ed.slug_copy_fail'),
    ];
@endphp
<div {{ $attributes->merge(['class' => 'min-w-0']) }} data-slug-field data-live="{{ $liveFull }}" data-saved="{{ $saved }}" data-held="{{ $held ? '1' : '0' }}" data-opens="{{ $opens ? '1' : '0' }}"
     x-data="{
        ...{{ $Js::from($config) }},
        held: {{ $held ? 'true' : 'false' }},
        opens: {{ $opens ? 'true' : 'false' }},
        moved: null,
        get slug() { return this.home !== null ? '' : String($wire.{{ $model }} ?? '').trim() },
        get url() { return this.home !== null ? this.home : (this.slug === '' ? '' : this.base + this.slug) },
        get open() { return this.opens && this.live !== null && this.url === this.live },
        get todo() { return ! this.held && this.home === null && this.live !== null && this.saved !== '' && this.slug !== '' && this.url !== this.live },
        init() {
            new MutationObserver(() => {
                const now = this.$el.dataset.live || null;
                this.saved = this.$el.dataset.saved || '';
                this.held = this.$el.dataset.held === '1';
                this.opens = this.$el.dataset.opens === '1';
                if (now !== this.live) {
                    this.moved = this.live !== null && now !== null ? { from: this.live, to: now } : null;
                    this.live = now;
                }
            }).observe(this.$el, { attributes: true, attributeFilter: ['data-live', 'data-saved', 'data-held', 'data-opens'] });
        },
        copy() {
            const say = (text) => document.dispatchEvent(new CustomEvent('bs-toast', { detail: { text } }));
            const url = this.url;
            (navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject()).then(() => say(this.copied.replace('__URL__', url)), () => say(this.fail));
        },
     }">
    @php
        $chipHtml = $chip ? '<span class="rounded-sm bg-primary-soft px-1.5 text-caption font-bold text-primary-text" title="'.e(__('admin.seo.locale_chip_title')).'">'.e($chip).'</span>' : '';
        $labelLook = 'mb-1.5 flex items-center gap-2 text-small font-semibold text-text';
    @endphp
    @if ($home !== null)
        <span id="{{ $id }}-l" class="{{ $labelLook }}">{{ $label }}{!! $chipHtml !!}</span>
    @else
        <label for="{{ $id }}" class="{{ $labelLook }}">{{ $label }}{!! $chipHtml !!}</label>
    @endif

    @if ($home !== null)
        {{-- The Home page is the website's root: its address is shown, locked, never changed --}}
        <p class="m-0 flex min-h-(--spacing-control) items-center gap-1.5 rounded border border-dashed border-border-strong bg-surface-muted px-3 font-mono text-small text-text-muted" aria-labelledby="{{ $id }}-l">
            <span dir="ltr">{{ $home }}</span><x-bs-admin::icon name="ri-lock" class="ms-auto size-4 shrink-0" />
        </p>
        @if ($homeHint)
            <p id="{{ $id }}-h" class="mt-1.5 mb-0 flex items-start gap-1.5 text-caption text-text-muted"><x-bs-admin::icon name="ri-lock" class="mt-0.5 size-3.5 shrink-0" />{{ $homeHint }}</p>
        @endif
    @else
        {{-- the part of the address before the slug sits inside the field (board 07); a long one wraps --}}
        <div class="flex min-w-0 flex-wrap items-center rounded border border-border-input bg-surface ps-3 has-disabled:bg-surface-muted focus-within:border-primary-text has-aria-invalid:border-danger-text">
            <span class="min-w-0 max-w-full font-mono text-small leading-snug text-text-muted [overflow-wrap:anywhere]" dir="ltr">{{ $prefix }}</span>
            <input type="text" id="{{ $id }}" wire:model.live.blur="{{ $model }}" @readonly($readonly) dir="ltr" spellcheck="false" autocomplete="off"
                   placeholder="{{ $placeholder }}"
                   aria-describedby="{{ $id }}-h {{ $id }}-u @error($model) {{ $id }}-e @enderror" @error($model) aria-invalid="true" @enderror
                   class="field min-w-[10ch] flex-1 border-0 bg-transparent ps-0.5 pe-3 font-mono text-text">
        </div>
        @error($model) <p id="{{ $id }}-e" class="mt-1.5 mb-0 flex items-start gap-1.5 text-small text-danger-text" role="alert"><x-bs-admin::icon name="ri-error-warning" class="{{ $glyph }}" /><span>{{ $message }}</span></p> @enderror
        @if ($hint)
            <p id="{{ $id }}-h" class="mt-1.5 mb-0 flex items-start gap-1.5 text-caption text-text-muted"><x-bs-admin::icon name="ri-magic" class="mt-0.5 size-3.5 shrink-0" />{{ $hint }}</p>
        @endif
    @endif

    {{-- the whole address: open in a new tab once it is the live one, copy at any time --}}
    <div id="{{ $id }}-u" class="mt-2 flex min-w-0 items-center gap-1.5 text-caption text-text-muted" x-show="url !== ''" @if ($now === '') style="display: none" @endif>
        <x-bs-admin::icon name="ri-global" class="size-[1.15em] shrink-0" />
        <a x-show="open" x-bind:href="url" href="{{ $now }}" target="_blank" rel="noopener" title="{{ __('entries.ed.slug_open') }}" @unless ($isOpen) style="display: none" @endunless
           class="hit-area min-w-0 truncate text-primary-text no-underline hover:underline" dir="ltr" x-text="url">{{ $now }}</a>
        <span x-show="open" class="inline-flex shrink-0" @unless ($isOpen) style="display: none" @endunless><x-bs-admin::icon name="ri-external-link" class="size-[1.05em]" /></span>
        <span x-show="! open" class="min-w-0 truncate" dir="ltr" x-text="url" @if ($isOpen) style="display: none" @endif>{{ $now }}</span>
        <span x-show="live === null" class="inline-flex min-w-0 items-center gap-1 [overflow-wrap:anywhere]" @if ($liveFull !== null) style="display: none" @endif><x-bs-admin::icon name="ri-lock-2" class="size-[1.05em] shrink-0" />{{ __('entries.ed.slug_not_live') }}</span>
        <button type="button" class="hit-area inline-flex size-6 shrink-0 items-center justify-center rounded text-text-muted hover:bg-surface-hover hover:text-primary-text"
                title="{{ __('entries.ed.slug_copy') }}" aria-label="{{ __('entries.ed.slug_copy') }}" x-on:click="copy()">
            <x-bs-admin::icon name="ri-file-copy" class="size-[1.1em]" />
        </button>
    </div>

    {{-- the 301 notice: before the save what will happen, after it what was done --}}
    <p class="{{ $note }} bg-success-soft text-success-text" x-show="todo || moved !== null" x-cloak role="status">
        <x-bs-admin::icon name="ri-route" class="{{ $glyph }}" />
        <span class="min-w-0 [overflow-wrap:anywhere]" x-show="todo">{{ $todo[0] }}<code class="{{ $code }}" dir="ltr" x-text="live"></code>{{ $todo[1] ?? '' }}<code class="{{ $code }}" dir="ltr" x-text="url"></code>{{ $todo[2] ?? '' }}</span>
        <span class="min-w-0 [overflow-wrap:anywhere]" x-show="moved !== null && ! todo">{{ $done[0] }}<code class="{{ $code }}" dir="ltr" x-text="moved?.from"></code>{{ $done[1] ?? '' }}<code class="{{ $code }}" dir="ltr" x-text="moved?.to"></code>{{ $done[2] ?? '' }}</span>
    </p>
    @if ($locale !== $default)
        <p class="{{ $note }} bg-info-soft text-info-text">
            <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" /><span class="min-w-0">{{ __('entries.ed.slug_locale_note', ['lang' => $lang, 'code' => strtolower($locale)]) }}</span>
        </p>
    @endif
    @if (in_array(strtolower($locale), ['ja', 'zh'], true) || str_starts_with(strtolower($locale), 'zh-'))
        <p class="{{ $note }} bg-surface-muted text-text-muted">
            <x-bs-admin::icon name="ri-translate-2" class="{{ $glyph }}" /><span class="min-w-0">{{ __('entries.ed.slug_cjk_note') }}</span>
        </p>
    @endif
</div>
