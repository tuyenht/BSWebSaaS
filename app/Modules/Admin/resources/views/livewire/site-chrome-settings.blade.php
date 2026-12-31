@php
    use App\Modules\Admin\Support\Settings\BranchList;
    use App\Modules\Admin\Support\Settings\SiteChromeDraft;
    use App\Modules\Theme\Chrome\StorefrontChrome;

    // «Đầu trang & chân trang» (board c-dau-trang-chan-trang): the frame draws the section's name, note and
    // save bar; the page holds the language of the words, then four cards: the top bar's items, the header,
    // the footer, the branches. Two states the board does not draw: an item whose sizes are none of the five
    // choices, and a company value that is not filled in yet.
    $glyph = 'size-[calc(1rem+var(--user-text-boost))] shrink-0';
    $crumb = 'flex flex-wrap items-center gap-1 text-small text-text-muted';
    $h2 = 'm-0 text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong';
    $cardBox = 'flex flex-col gap-2 rounded-md border border-border bg-surface shadow-card';
    $lab = 'mb-1.5 flex flex-wrap items-baseline gap-x-1.5 text-small font-semibold text-text-strong';
    $hint = 'm-0 mt-1 text-small text-text-muted';
    $input = 'field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text';
    $seg = 'inline-flex max-w-full flex-wrap overflow-hidden rounded border border-border-input bg-surface';
    $segItem = 'inline-flex min-h-control cursor-pointer items-center gap-1.5 px-3 text-body text-text transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-hit has-[:checked]:bg-admin-primary has-[:checked]:font-semibold has-[:checked]:text-white has-[:focus-visible]:outline-2 has-[:focus-visible]:-outline-offset-2 has-[:focus-visible]:outline-primary-text';
    $two = 'grid grid-cols-1 gap-3 @min-[45rem]/ch:grid-cols-2';
    $three = 'grid grid-cols-1 gap-3 @min-[45rem]/ch:grid-cols-2 @min-[60rem]/ch:grid-cols-3';
    $act = 'inline-flex size-control shrink-0 cursor-pointer items-center justify-center rounded border border-border-input bg-surface text-text transition-colors hover:bg-surface-hover disabled:cursor-not-allowed disabled:opacity-45 any-pointer-coarse:size-hit';
    $preview = 'rounded border border-dashed border-border-input bg-surface px-3 py-2.5 text-small text-text-strong [overflow-wrap:anywhere]';
    $empty = 'flex flex-col items-start gap-1.5 rounded-md border border-dashed border-border-input p-3.5';
    $link = 'inline-flex min-h-control items-center gap-1.5 font-semibold text-primary-text underline underline-offset-2 any-pointer-coarse:min-h-hit';
    $kindIcons = ['address' => 'ri-map-pin', 'phone' => 'ri-phone', 'email' => 'ri-mail', 'link' => 'ri-links'];
    $localeNames = (array) config('locales.labels');
    $nameOf = static fn (string $lc): string => (string) ($localeNames[$lc] ?? strtoupper($lc));
@endphp
<div>
    @if (! $allowed)
        <div class="flex flex-col gap-4">
            <header class="flex flex-col gap-1">
                <nav aria-label="{{ __('admin.breadcrumb') }}" class="{{ $crumb }}">
                    <span>{{ __('admin.domains_crumb_settings') }}</span>
                    <x-bs-admin::icon name="ri-arrow-right-s" :class="$glyph" />
                    <span>{{ __('admin.set.g.general') }}</span>
                    <x-bs-admin::icon name="ri-arrow-right-s" :class="$glyph" />
                    <span aria-current="page" class="text-text-strong">{{ __('admin.chrome.title') }}</span>
                </nav>
                <x-bs-admin::title-row :title="__('admin.chrome.title')"></x-bs-admin::title-row>
                <p class="m-0 max-w-[72ch] text-body text-text-muted [text-wrap:pretty]">{{ __('admin.set.desc.chrome') }}</p>
            </header>
            <div class="{{ $cardBox }} items-start p-5">
                <x-bs-admin::icon name="ri-forbid" class="size-6 text-text-muted" />
                <h2 class="{{ $h2 }}">{{ __('admin.pl.noperm_title') }}</h2>
                <p class="m-0 text-text-muted">{{ __('admin.chrome.noperm_body', ['role' => $role !== '' ? $role : __('admin.domains_noperm_role_none')]) }}</p>
            </div>
        </div>
    @else
    <x-bs-admin::settings-shell active="chrome" card="none" :unsaved="count($dirty)" :invalid="count($errors->keys())" first-error="chrome-first-error">
    {{-- `open`: the branch whose fields are shown. The first field in error gets the focus after a refused
         save (and from the save bar), its branch opened first. --}}
    <div class="@container/ch flex flex-col gap-3.5" x-data="{ open: '', first() { const f = this.$root.querySelector('[aria-invalid=true]'); if (! f) { return } const row = f.closest('[data-ch-row]'); if (row) { this.open = row.dataset.chRow } this.$nextTick(() => { f.focus(); f.scrollIntoView({ block: 'center' }) }) } }"
         x-on:chrome-first-error.window="$nextTick(() => first())"
         x-on:chrome-branch-added.window="open = $event.detail.id; $nextTick(() => document.getElementById('ch-' + $event.detail.id + '-title')?.focus())">
        @if ($failed)
            <div role="alert" class="{{ $cardBox }} items-start p-5">
                <x-bs-admin::icon name="ri-wifi-off" class="size-6 text-danger-text" />
                <h2 class="{{ $h2 }}">{{ __('admin.chrome.error_title') }}</h2>
                <p class="m-0 text-text-muted">{{ __('admin.chrome.error_body') }}</p>
                <x-bs-admin::button variant="outline" color="primary" wire:click="retry" wire:loading.attr="disabled" wire:target="retry">
                    <x-bs-admin::icon name="ri-refresh" :class="$glyph" />
                    <span>{{ __('admin.pl.retry') }}</span>
                </x-bs-admin::button>
            </div>
        @else
            @if (count($locales) > 1)
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <span id="ch-loc-l" class="font-semibold text-text-strong">{{ __('admin.chrome.words_in') }}</span>
                    <div class="{{ $seg }}" role="radiogroup" aria-labelledby="ch-loc-l">
                        @foreach ($locales as $lc)
                            <label wire:key="ch-loc-{{ $lc }}" class="{{ $segItem }}"><input type="radio" name="ch-loc" value="{{ $lc }}" class="sr-only" @checked($lc === $locale) wire:click="setLocale('{{ $lc }}')">{{ $nameOf($lc) }}</label>
                        @endforeach
                    </div>
                    <span class="text-small text-text-muted">{{ __('admin.chrome.words_note') }}</span>
                </div>
            @endif

            {{-- 1. Thanh trên cùng --}}
            <section class="{{ $cardBox }} p-4" aria-labelledby="ch-top-h">
                <div class="flex flex-wrap items-center gap-2">
                    <x-bs-admin::icon name="ri-layout-top" class="size-5 shrink-0 text-primary-text" />
                    <h2 id="ch-top-h" class="{{ $h2 }}">{{ __('admin.chrome.top_h') }}</h2>
                    <x-bs-admin::badge soft>{{ __('admin.chrome.top_count', ['n' => count($order['top']), 'max' => StorefrontChrome::MAX_TOP_BAR_ITEMS]) }}</x-bs-admin::badge>
                    @if (in_array('top', $dirty, true))<x-bs-admin::badge color="warning" soft><x-bs-admin::icon name="ri-edit-2" class="size-3.5" />{{ __('admin.chrome.unsaved') }}</x-bs-admin::badge>@endif
                    <p class="m-0 w-full text-small text-text-muted">{{ __('admin.chrome.top_desc') }}</p>
                </div>
                <div class="flex flex-col gap-3">
                    @error('top')<x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>@enderror
                    @if ($order['top'] === [])
                        <div class="{{ $empty }}"><b class="text-text-strong">{{ __('admin.chrome.top_empty') }}</b><span class="text-text-muted">{{ __('admin.chrome.top_empty_body') }}</span></div>
                    @endif
                    @foreach ($order['top'] as $i => $id)
                        @php
                            $t = $top[$id];
                            $kind = $t['kind'];
                            $known = isset($kindIcons[$kind]);
                            $kindName = __('admin.chrome.kind.'.($known ? $kind : 'other'));
                            $synced = $kind !== 'link' && $t['sync'] === '1';
                            $words = (string) ($t['text'][$locale] ?? '');
                            $rowBad = $errors->has("top.$id.*");
                            $textBad = $errors->has("top.$id.text");
                            $valueBad = $errors->has("top.$id.value");
                        @endphp
                        <div wire:key="ch-{{ $id }}" class="flex flex-col gap-3 rounded-md border p-3 {{ $rowBad ? 'border-danger-text' : 'border-border' }}">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-bs-admin::icon :name="$kindIcons[$kind] ?? 'ri-information'" class="size-5 shrink-0 text-primary-text" />
                                <span class="min-w-0 flex-[1_1_12rem] font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $i + 1 }}. {{ $kindName }}@if ($synced) · {{ __('admin.chrome.from_company') }}@elseif ($words !== '') · {{ $words }}@endif</span>
                                <div class="flex gap-2">
                                    <button type="button" class="{{ $act }}" wire:click="move('top', '{{ $id }}', -1)" @disabled($i === 0) title="{{ __('admin.chrome.up') }}" aria-label="{{ __('admin.chrome.up_aria', ['name' => ($i + 1).' ('.$kindName.')']) }}"><x-bs-admin::icon name="ri-arrow-up" class="size-5" /></button>
                                    <button type="button" class="{{ $act }}" wire:click="move('top', '{{ $id }}', 1)" @disabled($loop->last) title="{{ __('admin.chrome.down') }}" aria-label="{{ __('admin.chrome.down_aria', ['name' => ($i + 1).' ('.$kindName.')']) }}"><x-bs-admin::icon name="ri-arrow-down" class="size-5" /></button>
                                    <button type="button" class="{{ $act }} text-danger-text" wire:click="remove('top', '{{ $id }}')" title="{{ __('admin.chrome.top_remove') }}" aria-label="{{ __('admin.chrome.remove_aria', ['name' => ($i + 1).' ('.$kindName.')']) }}"><x-bs-admin::icon name="ri-delete-bin" class="size-5" /></button>
                                </div>
                            </div>
                            <div class="{{ $three }}">
                                <div>
                                    <label class="{{ $lab }}" for="ch-{{ $id }}-k">{{ __('admin.chrome.f_kind') }}</label>
                                    <select id="ch-{{ $id }}-k" class="{{ $input }}" wire:model.live="top.{{ $id }}.kind">
                                        @if (! $known)<option value="{{ $kind }}">{{ $kindName }}</option>@endif
                                        @foreach (SiteChromeDraft::KINDS as $k)<option value="{{ $k }}">{{ __('admin.chrome.kind.'.$k) }}</option>@endforeach
                                    </select>
                                </div>
                                @if ($kind !== 'link')
                                    <div>
                                        <span class="{{ $lab }}" id="ch-{{ $id }}-s">{{ __('admin.chrome.f_from') }}</span>
                                        <div class="{{ $seg }}" role="radiogroup" aria-labelledby="ch-{{ $id }}-s">
                                            @foreach (['1' => 'company', '0' => 'own'] as $v => $word)
                                                <label class="{{ $segItem }}"><input type="radio" name="ch-{{ $id }}-sync" value="{{ $v }}" class="sr-only" wire:model.live="top.{{ $id }}.sync">{{ __('admin.chrome.'.$word) }}</label>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif
                                <div>
                                    <label class="{{ $lab }}" for="ch-{{ $id }}-f">{{ __('admin.chrome.f_show') }}</label>
                                    <select id="ch-{{ $id }}-f" class="{{ $input }}" wire:model.live="top.{{ $id }}.show">
                                        @foreach (array_keys(SiteChromeDraft::SHOWS) as $v)<option value="{{ $v }}">{{ __('admin.chrome.show.'.str_replace('+', '_', $v)) }}</option>@endforeach
                                        @if ($t['show'] === SiteChromeDraft::SHOW_OTHER)<option value="{{ SiteChromeDraft::SHOW_OTHER }}">{{ __('admin.chrome.show.other') }}</option>@endif
                                    </select>
                                </div>
                            </div>
                            @if ($synced)
                                <div class="{{ $preview }}"><span class="mb-0.5 block text-caption font-semibold text-text-muted">{{ __(($companyHas[$id] ?? false) || ($companyValues[$id] ?? '') === '' ? 'admin.chrome.company_now' : 'admin.chrome.company_words') }}</span>{{ ($companyValues[$id] ?? '') !== '' ? $companyValues[$id] : __('admin.chrome.company_empty') }}</div>
                            @else
                                <div class="{{ $two }}">
                                    <div>
                                        <label class="{{ $lab }}" for="ch-{{ $id }}-text"><span>{{ __($kind === 'link' ? 'admin.chrome.f_link_text' : 'admin.chrome.f_text') }}</span><span class="text-danger-text" aria-hidden="true">*</span><span class="ms-auto text-caption font-normal tabular-nums {{ mb_strlen($words) > StorefrontChrome::MAX_TOP_BAR_TEXT ? 'text-danger-text' : 'text-text-muted' }}">{{ mb_strlen($words) }}/{{ StorefrontChrome::MAX_TOP_BAR_TEXT }}</span></label>
                                        <input id="ch-{{ $id }}-text" type="text" class="{{ $input }}" wire:key="ch-{{ $id }}-text-{{ $locale }}" wire:model.live.blur="top.{{ $id }}.text.{{ $locale }}" aria-required="true" @if ($known) placeholder="{{ __('admin.chrome.ex.'.$kind) }}" @endif @if ($textBad) aria-invalid="true" @endif aria-describedby="ch-{{ $id }}-text-d">
                                        @if ($textBad)<x-bs-admin::field-error id="ch-{{ $id }}-text-d" class="mt-1">{{ $errors->first("top.$id.text") }}</x-bs-admin::field-error>@else<p id="ch-{{ $id }}-text-d" class="{{ $hint }}">{{ __('admin.chrome.h_text') }}</p>@endif
                                    </div>
                                    @if ($known && $kind !== 'address')
                                        <div>
                                            <label class="{{ $lab }}" for="ch-{{ $id }}-value"><span>{{ __('admin.chrome.value.'.$kind) }}</span><span class="text-danger-text" aria-hidden="true">*</span></label>
                                            <input id="ch-{{ $id }}-value" type="text" class="{{ $input }}" wire:model.live.blur="top.{{ $id }}.value" aria-required="true" placeholder="{{ ['phone' => '0912345678', 'email' => __('admin.fc.ph_email'), 'link' => '/bang-gia'][$kind] }}" inputmode="{{ ['phone' => 'tel', 'email' => 'email', 'link' => 'url'][$kind] }}" dir="ltr" spellcheck="false" autocapitalize="off" @if ($valueBad) aria-invalid="true" @endif aria-describedby="ch-{{ $id }}-value-d">
                                            @if ($valueBad)<x-bs-admin::field-error id="ch-{{ $id }}-value-d" class="mt-1">{{ $errors->first("top.$id.value") }}</x-bs-admin::field-error>@else<p id="ch-{{ $id }}-value-d" class="{{ $hint }}">{{ __('admin.chrome.value_hint.'.$kind) }}</p>@endif
                                        </div>
                                    @endif
                                </div>
                            @endif
                            @if ($errors->has("top.$id.kind"))<x-bs-admin::field-error>{{ $errors->first("top.$id.kind") }}</x-bs-admin::field-error>@endif
                        </div>
                    @endforeach
                    @php $topFull = count($order['top']) >= StorefrontChrome::MAX_TOP_BAR_ITEMS; @endphp
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <x-bs-admin::button variant="outline" color="primary" wire:click="addTop" :disabled="$topFull" wire:loading.attr="disabled" wire:target="addTop"><x-bs-admin::icon name="ri-add" :class="$glyph" /><span>{{ __('admin.chrome.top_add') }}</span></x-bs-admin::button>
                        @if ($topFull)<span class="text-small text-text-muted">{{ __('admin.chrome.top_full', ['max' => StorefrontChrome::MAX_TOP_BAR_ITEMS]) }}</span>@endif
                    </div>
                    <x-bs-admin::alert color="info" icon="ri-information" role="note">{{ __('admin.chrome.top_note') }}</x-bs-admin::alert>
                </div>
            </section>

            {{-- 2. Đầu trang --}}
            <section class="{{ $cardBox }} p-4" aria-labelledby="ch-hd-h">
                <div class="flex flex-wrap items-center gap-2">
                    <x-bs-admin::icon name="ri-window" class="size-5 shrink-0 text-primary-text" />
                    <h2 id="ch-hd-h" class="{{ $h2 }}">{{ __('admin.chrome.header_h') }}</h2>
                    @if (in_array('header', $dirty, true))<x-bs-admin::badge color="warning" soft><x-bs-admin::icon name="ri-edit-2" class="size-3.5" />{{ __('admin.chrome.unsaved') }}</x-bs-admin::badge>@endif
                </div>
                @foreach (['sticky', 'text_size'] as $field)
                    <label class="flex min-h-control cursor-pointer items-start gap-2.5 py-1.5"><input type="checkbox" class="tick-box mt-0.5" wire:model.live="header.{{ $field }}"><span><b class="text-text-strong">{{ __('admin.chrome.'.$field) }}</b><span class="block text-small text-text-muted">{{ __('admin.chrome.'.$field.'_hint') }}</span></span></label>
                @endforeach
                <div>
                    <span class="{{ $lab }}" id="ch-corner-l">{{ __('admin.chrome.corner_l') }}</span>
                    <div class="{{ $seg }}" role="radiogroup" aria-labelledby="ch-corner-l">
                        @foreach (['call' => 'ri-phone', 'search' => 'ri-search', 'cart' => 'ri-shopping-cart-2', 'none' => 'ri-close'] as $corner => $icon)
                            <label class="{{ $segItem }}"><input type="radio" name="ch-corner" value="{{ $corner }}" class="sr-only" wire:model.live="header.mobile_corner"><x-bs-admin::icon :name="$icon" :class="$glyph" />{{ __('admin.chrome.corner.'.$corner) }}</label>
                        @endforeach
                    </div>
                    <p class="{{ $hint }}">{{ __('admin.chrome.corner_hint.'.$header['mobile_corner']) }}</p>
                </div>
                <p class="m-0 flex flex-wrap items-center gap-x-2 gap-y-1 text-small text-text-muted"><span>{{ __('admin.chrome.look_note') }}</span><a class="{{ $link }}" href="{{ route('admin.settings.appearance') }}" wire:navigate>{{ __('admin.website_look') }}<x-bs-admin::icon name="ri-arrow-right" :class="$glyph" /></a></p>
            </section>

            {{-- 3. Chân trang --}}
            @php
                $about = (string) ($footer['about'][$locale] ?? '');
                $own = static fn (string $field): string => SiteChromeDraft::current($footer[$field], $locale, $defaultLocale);
                $inherited = static fn (string $field, string $else): string => $locale !== $defaultLocale && trim((string) ($footer[$field][$defaultLocale] ?? '')) !== '' ? trim($footer[$field][$defaultLocale]) : $else;
                $start = preg_match('/\A\d{4}\z/', trim($footer['year'])) === 1 ? (int) trim($footer['year']) : null;
                $holder = $own('holder') !== '' ? $own('holder') : $siteName;
                $line = $start !== null && $start >= 1900 && $start < $year
                    ? __('storefront.copyright_range', ['from' => $start, 'to' => $year, 'name' => '§'], $locale)
                    : __('storefront.copyright', ['year' => $year, 'name' => '§'], $locale);
                $bold = static fn (string $text, string $name): string => str_replace('§', '<b>'.e($name).'</b>', e($text));
            @endphp
            <section class="{{ $cardBox }} p-4" aria-labelledby="ch-ft-h">
                <div class="flex flex-wrap items-center gap-2">
                    <x-bs-admin::icon name="ri-layout-bottom" class="size-5 shrink-0 text-primary-text" />
                    <h2 id="ch-ft-h" class="{{ $h2 }}">{{ __('admin.chrome.footer_h') }}</h2>
                    @if (in_array('footer', $dirty, true))<x-bs-admin::badge color="warning" soft><x-bs-admin::icon name="ri-edit-2" class="size-3.5" />{{ __('admin.chrome.unsaved') }}</x-bs-admin::badge>@endif
                </div>
                <div class="flex flex-col gap-3">
                    <div>
                        <label class="{{ $lab }}" for="ch-about"><span>{{ __('admin.chrome.about') }}</span><span class="ms-auto text-caption font-normal tabular-nums {{ mb_strlen($about) > StorefrontChrome::MAX_FOOTER_TEXT ? 'text-danger-text' : 'text-text-muted' }}">{{ mb_strlen($about) }}/{{ StorefrontChrome::MAX_FOOTER_TEXT }}</span></label>
                        <x-bs-admin::textarea id="ch-about" wire:key="ch-about-{{ $locale }}" wire:model.live.blur="footer.about.{{ $locale }}" :placeholder="$inherited('about', __('admin.chrome.about_ph'))" :aria-invalid="$errors->has('footer.about') ? 'true' : null" aria-describedby="ch-about-d" />
                        @if ($errors->has('footer.about'))<x-bs-admin::field-error id="ch-about-d" class="mt-1">{{ $errors->first('footer.about') }}</x-bs-admin::field-error>@else<p id="ch-about-d" class="{{ $hint }}">{{ __('admin.chrome.about_hint') }}</p>@endif
                    </div>
                    <div class="{{ $two }}">
                        @foreach ([
                            ['holder', "holder.$locale", $inherited('holder', $siteName), []],
                            ['year', 'year', '2019', ['inputmode' => 'numeric']],
                            ['credit', "credit.$locale", $inherited('credit', __('admin.chrome.credit_ph')), []],
                            ['credit_url', 'credit_url', 'https://…', ['inputmode' => 'url', 'dir' => 'ltr', 'spellcheck' => 'false', 'autocapitalize' => 'off']],
                            ['issuer', "issuer.$locale", $inherited('issuer', __('admin.chrome.issuer_ph')), []],
                        ] as [$field, $model, $ph, $extra])
                            <div>
                                <label class="{{ $lab }}" for="ch-{{ $field }}">{{ __('admin.chrome.'.$field) }}</label>
                                <input id="ch-{{ $field }}" type="text" class="{{ $input }}{{ $field === 'year' ? ' max-w-45' : '' }}" wire:key="ch-{{ $field }}-{{ $model }}" wire:model.live.blur="footer.{{ $model }}" placeholder="{{ $ph }}" @foreach ($extra as $a => $v) {{ $a }}="{{ $v }}" @endforeach @if ($errors->has("footer.$field")) aria-invalid="true" @endif aria-describedby="ch-{{ $field }}-d">
                                @if ($errors->has("footer.$field"))<x-bs-admin::field-error id="ch-{{ $field }}-d" class="mt-1">{{ $errors->first("footer.$field") }}</x-bs-admin::field-error>@else<p id="ch-{{ $field }}-d" class="{{ $hint }}">{{ __('admin.chrome.'.$field.'_hint') }}</p>@endif
                            </div>
                        @endforeach
                        <label class="flex min-h-control cursor-pointer items-start gap-2.5 self-start py-1.5 @min-[45rem]/ch:mt-6"><input type="checkbox" class="tick-box mt-0.5" wire:model.live="footer.show_contact"><span>{{ __('admin.chrome.show_contact') }}</span></label>
                    </div>
                    <div class="{{ $preview }}"><span class="mb-0.5 block text-caption font-semibold text-text-muted">{{ __('admin.chrome.last_line') }}</span>{!! $bold($line, $holder) !!}@if ($own('credit') !== '') - {!! $bold(__('storefront.credit', ['name' => '§'], $locale), $own('credit')) !!}@endif</div>
                    <p class="m-0 flex flex-wrap items-center gap-x-2 gap-y-1 text-small text-text-muted"><span>{{ __($mainMenuLinks ? 'admin.chrome.menu_note' : 'admin.chrome.menu_note_own') }}</span>@if ($canMenus)<a class="{{ $link }}" href="{{ route('admin.menus.index') }}" wire:navigate>{{ __('admin.chrome.menu_link') }}<x-bs-admin::icon name="ri-arrow-right" :class="$glyph" /></a>@endif</p>
                </div>
            </section>

            {{-- 4. Chi nhánh / Nhà máy --}}
            <section class="{{ $cardBox }} p-4" aria-labelledby="ch-br-h">
                <div class="flex flex-wrap items-center gap-2">
                    <x-bs-admin::icon name="ri-building-4" class="size-5 shrink-0 text-primary-text" />
                    <h2 id="ch-br-h" class="{{ $h2 }}">{{ __('admin.chrome.br_h') }}</h2>
                    <x-bs-admin::badge soft>{{ __('admin.chrome.br_count', ['n' => count($order['branches']), 'max' => BranchList::MAX_ITEMS]) }}</x-bs-admin::badge>
                    @if (in_array('branches', $dirty, true))<x-bs-admin::badge color="warning" soft><x-bs-admin::icon name="ri-edit-2" class="size-3.5" />{{ __('admin.chrome.unsaved') }}</x-bs-admin::badge>@endif
                    <p class="m-0 w-full text-small text-text-muted">{{ __('admin.chrome.br_desc', ['max' => BranchList::MAX_ITEMS, 'footer' => StorefrontChrome::MAX_FACTORIES]) }}</p>
                </div>
                @error('branches')<x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>@enderror
                @if ($order['branches'] === [])
                    <div class="{{ $empty }}"><b class="text-text-strong">{{ __('admin.chrome.br_empty') }}</b><span class="text-text-muted">{{ __('admin.chrome.br_empty_body') }}</span></div>
                @else
                    <div class="flex flex-col divide-y divide-border overflow-hidden rounded-md border border-border">
                        @foreach ($order['branches'] as $i => $id)
                            @include('admin::livewire.settings.chrome-branch', ['b' => $branches[$id]])
                        @endforeach
                    </div>
                @endif
                @php $brFull = count($order['branches']) >= BranchList::MAX_ITEMS; @endphp
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <x-bs-admin::button variant="outline" color="primary" wire:click="addBranch" :disabled="$brFull" wire:loading.attr="disabled" wire:target="addBranch"><x-bs-admin::icon name="ri-add" :class="$glyph" /><span>{{ __('admin.chrome.br_add') }}</span></x-bs-admin::button>
                    @if ($brFull)<span class="text-small text-text-muted">{{ __('admin.chrome.br_full', ['max' => BranchList::MAX_ITEMS]) }}</span>@endif
                </div>
            </section>

            @if ($savedAt !== '' && $dirty === [])
                <p role="status" class="m-0 flex items-center gap-1.5 text-caption text-success-text"><x-bs-admin::icon name="ri-checkbox-circle" class="size-4 shrink-0" />{{ __('admin.chrome.saved_at', ['time' => $savedAt]) }}</p>
            @endif
        @endif
    </div>
    </x-bs-admin::settings-shell>
    <x-bs-admin::toast :message="$toast" :tone="$toastTone" :seq="$toastSeq" dismiss="dismissToast" :undo="$undo !== null ? 'undoRemove' : null" />
    {{-- Before the first save on a website that still shows the classic header or footer. --}}
    <x-bs-admin::confirm-dialog model="askFirst" :title="__('admin.chrome.first_title')" icon="ri-layout-top" warning :ok="__('admin.chrome.first_ok')" ok-icon="ri-check" confirm="confirmFirst" cancel="cancelFirst">
        @foreach ($first as $part)
            <x-bs-admin::confirm-line :icon="$part === 'header' ? 'ri-layout-top' : 'ri-layout-bottom'">{{ __('admin.chrome.first_'.$part) }}</x-bs-admin::confirm-line>
        @endforeach
        <x-bs-admin::confirm-line icon="ri-information">{{ __('admin.chrome.first_back') }}</x-bs-admin::confirm-line>
    </x-bs-admin::confirm-dialog>
    @if (! $failed && $canPick)
        @include('admin::partials.media-picker-modal', ['pickedIds' => []])
    @endif
    @endif
</div>
