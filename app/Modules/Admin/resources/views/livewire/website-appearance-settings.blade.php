@php
    use App\Modules\Admin\Livewire\WebsiteAppearanceSettings;
    use App\Modules\Admin\Support\LangBar;
    use App\Modules\Admin\Support\LangName;
    use App\Modules\Admin\Support\Settings\SetNoticeBar;
    use App\Modules\Tenancy\Context\SiteLocale;
    use Illuminate\Support\Js;

    // "Giao diện website" (design: settings section `appearance`): first the preview of the website in
    // the draft brand colour, font pair, density and corners, then the cards, in the frame "Thông tin chung" and
    // "Google & mạng xã hội" use: the row that says when the section was last saved (with
    // "Khôi phục mặc định"; on phones the row shows only once something was saved and the button
    // moves into the "⋮" of the title row), one card per group and the page's own save bar. Each
    // image slot holds one picture from the Image library: "Đổi ảnh" / the empty box open it for that
    // slot, "Gỡ ảnh" empties it; the change is kept in the draft until saved. The share image is set
    // in "Google & mạng xã hội": its row here only leads there. The card "Hiển thị" holds the notice bar's
    // switch and, while it is on (or its text is in error), its text in the language chosen on the card's
    // language bar.
    $glyph = 'size-[min(1.5rem,calc(1rem+var(--user-text-boost)))] shrink-0';
    $label = 'text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong';
    $errorCount = count($errors->keys());
    $groups = ['color' => ['brand_color', 'fonts'], 'layout' => ['density', 'corners', 'motion'], 'brand' => [...WebsiteAppearanceSettings::SLOTS, 'share']];
    $noticeBad = preg_grep('/\Anotice(\.|\z)/', $errors->keys()) !== [];
    $groups['show'] = $noticeOn === true || $noticeBad ? ['notice_on', 'notice_text'] : ['notice_on'];
    // "Có tìm kiếm" and the phone menu's tone and accent: only for a site that has a header setting.
    if ($hasMenu) {
        $groups['menu'] = ['search', 'tone', 'accent'];
    }
    // The error keys each card answers for: its badge counts its own errors, the banner counts the page's.
    $errorKeys = ['color' => '/\A(brand|fonts)\z/', 'layout' => '/\A(density|corners|motion)\z/', 'brand' => '/\Aimages(\.|\z)/', 'menu' => '/\A(tone|accent)\z/', 'show' => '/\A(noticeOn|notice)(\.|\z)/'];
    $imagesBad = preg_grep($errorKeys['brand'], $errors->keys()) !== [];
    $showBad = preg_grep($errorKeys['show'], $errors->keys()) !== [];
    $infoBox = 'rounded-lg border border-border bg-surface px-3 py-2.5 text-caption leading-relaxed text-text [overflow-wrap:break-word]';
    // Each choice: its options in the design's order (value → swatch, when it has one).
    $choices = [
        'fonts' => ['inter' => null, 'bvp' => null, 'lora' => null],
        'density' => ['airy' => null, 'normal' => null, 'compact' => null],
        'corners' => ['square' => null, 'soft' => null, 'round' => null],
        'tone' => ['auto' => null, 'light' => null, 'dark' => null],
        'accent' => ['neutral' => 'var(--color-text-muted)', 'brand' => $shownBrand],
    ];
@endphp
<x-bs-admin::settings-shell active="appearance" :unsaved="$changes" :invalid="$errorCount" live-errors first-error="look-first-error">
    <x-slot:more><x-bs-admin::settings-restore-more :name="__('admin.website_look')" /></x-slot:more>

    @assets
        @vite('resources/css/admin-website-look.css')
    @endassets

    <div class="@container/look flex flex-col gap-4" data-set-form
         x-data="{ open: 'color', info: null }"
         x-on:look-first-error.window="open = {{ Js::from($errors->has('brand') || $errors->has('fonts') ? 'color' : ($errors->has('density') || $errors->has('corners') || $errors->has('motion') ? 'layout' : ($showBad && ! $imagesBad ? 'show' : ($errors->has('tone') || $errors->has('accent') ? 'menu' : 'brand')))) }}; $nextTick(() => $el.querySelector('[data-ferr-focus]')?.focus())">

        <x-bs-admin::settings-stamp :stamp="$stamp" />

        @if ($errorCount > 0)
            <x-bs-admin::alert color="danger" icon="ri-error-warning">{{ __('admin.gs.banner', ['count' => $errorCount]) }}</x-bs-admin::alert>
        @endif

        {{-- The preview is a picture of the website: each frame is read as its label only and holds nothing to focus. --}}
        <div class="flex flex-col gap-2.5" data-look-preview data-density="{{ $shownDensity }}" data-corners="{{ $shownCorners }}" data-fonts="{{ $shownFonts }}" style="@foreach ($preview['colors'] as $role => $color)--pv-{{ $role }}: {{ $color }}; @endforeach">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-[calc(0.8125rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('admin.look.pv.title') }}</h2>
                <span class="text-caption text-text-muted">{{ __('admin.look.pv.note') }}</span>
            </div>
            <div class="look-pv">
                @foreach (['computer' => 'ri-computer', 'phone' => 'ri-smartphone'] as $frame => $icon)
                    <figure class="look-pv-frame look-pv-{{ $frame }}" role="img" aria-label="{{ __('admin.look.pv.aria_'.$frame) }}" data-look-frame="{{ $frame }}">
                        <div aria-hidden="true">
                            <div class="look-pv-cap"><x-bs-admin::icon :name="$icon" class="size-ic-sm" />{{ __('admin.look.pv.'.$frame) }}</div>
                            <div class="look-pv-hdr">
                                <span class="look-pv-logo">{{ $preview['site'] }}</span>
                                @if ($frame === 'computer')
                                    @foreach (['services', 'projects', 'contact'] as $item)
                                        <span class="look-pv-nav">{{ __('admin.look.pv.'.$item) }}</span>
                                    @endforeach
                                    <span class="look-pv-btn">{{ __('admin.look.pv.quote') }}</span>
                                @else
                                    <span class="look-pv-btn look-pv-btn-out">{{ __('admin.look.pv.menu') }}</span>
                                @endif
                            </div>
                            <div class="look-pv-hero">
                                <span class="look-pv-chip">{{ __('admin.look.pv.chip') }}</span>
                                <span class="look-pv-h">{{ __('admin.look.pv.headline') }}</span>
                                @if ($frame === 'computer')
                                    <span class="look-pv-p">{{ __('admin.look.pv.lead') }}</span>
                                    <span class="flex flex-wrap gap-2">
                                        <span class="look-pv-btn">{{ __('admin.look.pv.quote') }}</span>
                                        <span class="look-pv-btn look-pv-btn-out">{{ __('admin.look.pv.see_projects') }}</span>
                                    </span>
                                @else
                                    <span class="look-pv-btn">{{ __('admin.look.pv.quote') }}</span>
                                @endif
                            </div>
                            <div class="look-pv-cards">
                                @foreach ($frame === 'computer' ? ['turning', 'milling'] : ['turning'] as $card)
                                    <div class="look-pv-card">
                                        <span class="look-pv-title">{{ __('admin.look.pv.'.$card) }}</span>
                                        @if ($frame === 'computer')
                                            <span class="look-pv-p">{{ __('admin.look.pv.'.$card.'_d') }}</span>
                                        @endif
                                        <span class="look-pv-link">{{ __('admin.look.pv.more') }}</span>
                                    </div>
                                @endforeach
                            </div>
                            <div class="look-pv-foot">
                                @if ($frame === 'computer')
                                    <span>{{ $preview['site'] }} · 0901 234 567</span>
                                @endif
                                <span class="look-pv-foot-link">{{ __('admin.look.pv.privacy') }}</span>
                            </div>
                        </div>
                    </figure>
                @endforeach
            </div>
            <p class="text-caption text-text-muted" data-look-motion>{{ __($shownMotion ? 'admin.look.pv.motion_on' : 'admin.look.pv.motion_off') }}</p>
        </div>

        <div class="flex flex-col gap-3">
            @foreach ($groups as $group => $fields)
                @php
                    $bodyId = 'look-g-'.$group;
                    $groupBad = count(preg_grep($errorKeys[$group], $errors->keys()) ?: []);
                @endphp
                {{-- "Hiển thị" clips nothing: the language bar's panel reaches past the card. --}}
                <div class="{{ $group === 'show' ? '' : 'overflow-hidden ' }}rounded-[9px] border bg-surface"
                     x-bind:class="open === {{ Js::from($group) }} ? 'border-primary-text/25 shadow-card' : 'border-border'"
                     x-on:bs-jump-open="open = {{ Js::from($group) }}">
                    <h2>
                        <button type="button" class="{{ $group === 'show' ? 'rounded-t-[8px] aria-[expanded=false]:rounded-b-[8px] ' : '' }}flex min-h-control-row w-full items-center gap-2.5 px-4 py-3 text-start hover:bg-surface-hover"
                                x-bind:class="open === {{ Js::from($group) }} && 'bg-primary-soft/60'"
                                x-on:click="open = open === {{ Js::from($group) }} ? null : {{ Js::from($group) }}"
                                x-bind:aria-expanded="open === {{ Js::from($group) }} ? 'true' : 'false'" aria-controls="{{ $bodyId }}">
                            <span class="inline-flex shrink-0 text-text-muted" x-show="open !== {{ Js::from($group) }}" x-cloak><x-bs-admin::icon name="ri-add" :class="$glyph" /></span>
                            <span class="inline-flex shrink-0 text-primary-text" x-show="open === {{ Js::from($group) }}"><x-bs-admin::icon name="ri-subtract" :class="$glyph" /></span>
                            <span class="min-w-0 flex-1 text-[calc(0.875rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('admin.look.g.'.$group) }}</span>
                            @if ($groupBad > 0)
                                <span class="shrink-0 rounded-full bg-danger-soft px-2 py-0.5 text-caption font-bold whitespace-nowrap text-danger-text">{{ __('admin.gs.errs', ['count' => $groupBad]) }}</span>
                            @endif
                            <span class="shrink-0 text-caption whitespace-nowrap text-text-muted">{{ __('admin.gs.items', ['count' => count($fields)]) }}</span>
                        </button>
                    </h2>
                    <div id="{{ $bodyId }}" x-show="open === {{ Js::from($group) }}"
                         class="grid items-start gap-x-5 gap-y-4 border-t border-border px-4 pt-4 pb-[18px]">
                        @foreach ($fields as $key)
                            @php
                                $fid = 'look-'.$key;
                                $errId = $fid.'-err';
                            @endphp

                            @if ($key === 'brand_color')
                                {{-- "Màu thương hiệu": the picker and the code box are one value; the ten steps come from it. --}}
                                @php
                                    $bad = $errors->has('brand');
                                @endphp
                                <div class="flex min-w-0 flex-col gap-2.5" wire:key="look-f-brand-color" data-look-color data-jump="brand-color">
                                    <div class="flex flex-wrap items-end gap-3">
                                        <div class="flex flex-col gap-1.5">
                                            <label for="look-color-pick" class="{{ $label }}">{{ __('admin.look.f.brand_color') }}</label>
                                            <input type="color" id="look-color-pick" value="{{ $shownBrand }}" x-effect="$el.value = $wire.shownBrand"
                                                   x-on:change="$wire.set('brand', $event.target.value)" aria-label="{{ __('admin.look.color_pick') }}"
                                                   class="h-control w-14 cursor-pointer rounded border border-border-input bg-surface p-0.5">
                                        </div>
                                        <div class="flex min-w-35 flex-[0_1_11.25rem] flex-col gap-1.5">
                                            <label for="look-color-code" class="{{ $label }}">{{ __('admin.look.color_code') }}</label>
                                            <input type="text" id="look-color-code" wire:model.blur.live.blur="brand" maxlength="20" spellcheck="false" autocomplete="off"
                                                   placeholder="{{ WebsiteAppearanceSettings::EXAMPLE_COLOR }}" aria-invalid="{{ $bad ? 'true' : 'false' }}" data-jump-focus
                                                   @if ($bad) data-ferr-focus aria-describedby="look-color-err" @endif
                                                   class="field w-full min-w-0 rounded-md border bg-surface px-3 font-mono text-text placeholder:text-placeholder focus:border-primary-text {{ $bad ? 'border-danger-text' : 'border-border-input' }}">
                                        </div>
                                        <div class="flex min-w-0 flex-[1_1_15rem] items-center gap-2 rounded bg-success-soft px-3 py-2.5 text-[calc(0.8125rem+var(--user-text-boost))] leading-normal text-success-text">
                                            <x-bs-admin::icon name="ri-magic" class="size-ic-sm shrink-0" /><span class="min-w-0">{{ __('admin.look.color_readable') }}</span>
                                        </div>
                                    </div>
                                    @error('brand')
                                        <span id="look-color-err" data-ferr class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                                            <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $message }}</span>
                                        </span>
                                    @enderror
                                    <div role="list" aria-label="{{ __('admin.look.steps_aria') }}" class="flex flex-wrap gap-1.5">
                                        @foreach ($preview['steps'] as $step)
                                            @php
                                                $stepName = __($step['mine'] ? 'admin.look.step_mine' : 'admin.look.step', ['step' => $step['step'], 'hex' => $step['hex']]);
                                            @endphp
                                            <div role="listitem" title="{{ $stepName }}" class="relative flex h-control min-w-12 flex-[1_1_3rem] items-center justify-center gap-[3px] rounded text-caption font-semibold"
                                                 style="background: {{ $step['hex'] }}; color: {{ $step['ink'] }}" @if ($step['mine']) data-look-pin @endif>
                                                <span class="sr-only">{{ $stepName }}</span>
                                                <span aria-hidden="true">{{ $step['step'] }}</span>
                                                @if ($step['mine'])
                                                    <x-bs-admin::icon name="ri-map-pin-2-fill" class="size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" />
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                    <span class="text-caption leading-normal text-text-muted">{{ __('admin.look.steps_note') }}</span>
                                </div>
                                @continue
                            @endif

                            @if ($key === 'notice_on')
                                @php
                                    $bad = $errors->has('noticeOn');
                                @endphp
                                <div class="col-span-full flex items-start justify-between gap-4" wire:key="look-f-notice-on" data-look-notice data-jump="notice-bar">
                                    <div class="flex min-w-0 flex-col gap-1">
                                        <span id="{{ $fid }}-l" class="text-[calc(0.84375rem+var(--user-text-boost))] font-medium text-text-strong">{{ __('admin.look.f.notice_on') }}</span>
                                        @error('noticeOn')
                                            <span id="{{ $errId }}" data-ferr class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                                                <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $message }}</span>
                                            </span>
                                        @enderror
                                    </div>
                                    <x-bs-admin::switch :checked="$noticeOn === true" aria-labelledby="{{ $fid }}-l" wire:click="toggleNotice" data-jump-focus :data-ferr-focus="$bad" :aria-describedby="$bad ? $errId : null" />
                                </div>
                                @continue
                            @endif

                            @if ($key === 'notice_text')
                                @php
                                    $bag = 'notice.'.$noticeLang;
                                    $bad = $errors->has($bag) || $errors->has('notice');
                                    $multi = count($locales) > 1;
                                @endphp
                                <div class="flex min-w-0 flex-col gap-2.5" wire:key="look-f-notice-text">
                                    @if ($multi)
                                        @php
                                            $langRows = [];
                                            foreach ($noticeTexts as $code => $text) {
                                                $langRows[$code] = ['done' => $text !== '' ? 1 : 0, 'mark' => null, 'live' => false];
                                            }
                                            $siteLocale = app(SiteLocale::class);
                                            $langBar = LangBar::items($langRows, $locales, $siteLocale->default(), $siteLocale->public(), $noticeLang, 1, static fn (): string => '#');
                                        @endphp
                                        <x-bs-admin::lang-bar :langs="$langBar" :manage="route('admin.settings.languages')" pick="setNoticeLang">
                                            <x-slot:note></x-slot:note>
                                        </x-bs-admin::lang-bar>
                                    @endif
                                    <div class="flex min-w-0 flex-col gap-1.5" wire:key="look-f-notice-text-{{ $noticeLang }}">
                                        <span class="flex flex-wrap items-center gap-x-[7px] gap-y-1 {{ $label }}">
                                            <label for="{{ $fid }}" class="cursor-pointer">{{ __('admin.look.f.notice_text') }}</label>
                                            @if ($multi)
                                                <span class="inline-flex shrink-0 items-center rounded-sm bg-primary-soft px-1.5 py-px text-caption font-bold text-primary-text">{{ LangName::short($noticeLang) }}</span>
                                            @endif
                                        </span>
                                        <input id="{{ $fid }}" type="text" wire:model.live.blur="{{ $bag }}" maxlength="{{ SetNoticeBar::TEXT_MAX }}" lang="{{ $noticeLang }}"
                                               aria-invalid="{{ $bad ? 'true' : 'false' }}" @if ($bad) data-ferr-focus aria-describedby="{{ $errId }}" @endif
                                               class="field w-full min-w-0 rounded-md border bg-surface px-2.5 text-text {{ $bad ? 'border-danger-text' : 'border-border-input' }}">
                                        @if ($bad)
                                            <span id="{{ $errId }}" data-ferr class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                                                <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $errors->first($bag) ?: $errors->first('notice') }}</span>
                                            </span>
                                        @endif
                                    </div>
                                </div>
                                @continue
                            @endif

                            @if (in_array($key, ['search', 'motion'], true))
                                {{-- "Có tìm kiếm" and "Hiệu ứng chuyển động" (design: toggle field): the switch flips the draft; its explanation opens under "Chi tiết". --}}
                                @php
                                    $infoId = $fid.'-info';
                                    $bad = $errors->has($key);
                                @endphp
                                <div class="col-span-full flex items-start justify-between gap-4" wire:key="look-f-{{ $key }}" data-look-{{ $key }}>
                                    <div class="flex min-w-0 flex-col gap-1">
                                        <span id="{{ $fid }}-l" class="text-[calc(0.84375rem+var(--user-text-boost))] font-medium text-text-strong">{{ __('admin.look.f.'.$key) }}</span>
                                        <button type="button" class="hit-area-row inline-flex items-center gap-1 self-start text-caption text-text-muted hover:text-primary-text"
                                                x-on:click="info = info === '{{ $infoId }}' ? null : '{{ $infoId }}'" x-bind:aria-expanded="info === '{{ $infoId }}' ? 'true' : 'false'"
                                                aria-controls="{{ $infoId }}" aria-label="{{ __('admin.gs.detail_aria', ['label' => __('admin.look.f.'.$key)]) }}">
                                            <x-bs-admin::icon name="ri-information" class="size-ic-sm" />{{ __('admin.gs.detail') }}
                                        </button>
                                        <div id="{{ $infoId }}" role="note" x-show="info === '{{ $infoId }}'" x-cloak class="{{ $infoBox }}">{{ __('admin.look.hint.'.$key) }}</div>
                                        @error($key)
                                            <span id="{{ $errId }}" data-ferr class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                                                <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $message }}</span>
                                            </span>
                                        @enderror
                                    </div>
                                    <x-bs-admin::switch :checked="$key === 'search' ? $search : $shownMotion" aria-labelledby="{{ $fid }}-l" wire:click="{{ $key === 'search' ? 'toggleSearch' : 'toggleMotion' }}" :data-ferr-focus="$bad" :aria-describedby="$bad ? $errId : null" />
                                </div>
                                @continue
                            @endif

                            @if (in_array($key, ['fonts', 'density', 'corners', 'tone', 'accent'], true))
                                {{-- One choice (the font pair, the density, the corners, or one of the phone menu): radio cards (design: choice field), the draft is kept on the server. --}}
                                @php
                                    $current = match ($key) { 'fonts' => $fonts, 'density' => $density, 'corners' => $corners, 'tone' => $tone, default => $accent };
                                    // The design gives the font pair's, the density's and the corners' choices no line under them.
                                    $hinted = ! in_array($key, ['fonts', 'density', 'corners'], true);
                                    $bad = $errors->has($key);
                                    $described = trim(($bad ? $errId.' ' : '').($hinted ? $fid.'-hint' : ''));
                                @endphp
                                <div role="radiogroup" aria-labelledby="{{ $fid }}-l" @if ($described !== '') aria-describedby="{{ $described }}" @endif class="flex min-w-0 flex-col gap-2" wire:key="look-f-{{ $key }}" data-look-choice="{{ $key }}">
                                    <span id="{{ $fid }}-l" class="{{ $label }}">{{ __('admin.look.f.'.$key) }}</span>
                                    <div class="grid gap-2 [grid-template-columns:repeat(auto-fit,minmax(min(100%,10.5rem),1fr))]">
                                        @foreach ($choices[$key] as $value => $swatch)
                                            @php
                                                $on = $current === $value;
                                            @endphp
                                            <label wire:key="look-o-{{ $key }}-{{ $value }}" @class([
                                                'flex min-h-control cursor-pointer items-start gap-2.5 rounded-md bg-surface px-3 py-2.5 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary-text',
                                                'border-2 border-primary-text bg-primary-soft/60' => $on,
                                                'border border-border-strong hover:border-primary-text' => ! $on,
                                                'border-danger-text' => $bad && ! $on,
                                            ])>
                                                <input type="radio" name="look-{{ $key }}" value="{{ $value }}" wire:model.live="{{ $key }}" @checked($on) class="sr-only" @if ($loop->first && $bad) data-ferr-focus @endif>
                                                @if ($on)
                                                    <x-bs-admin::icon name="ri-checkbox-circle" :class="$glyph.' text-primary-text'" />
                                                @else
                                                    <span aria-hidden="true" class="{{ $glyph }} rounded-full border-2 border-border-strong"></span>
                                                @endif
                                                @if ($swatch !== null)
                                                    <span aria-hidden="true" class="size-[22px] shrink-0 rounded-sm border border-border-strong" style="background: {{ $swatch }}"></span>
                                                @endif
                                                <span class="flex min-w-0 flex-col gap-0.5">
                                                    <span class="text-[calc(0.84375rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong">{{ __('admin.look.'.$key.'.'.$value) }}</span>
                                                    <span class="text-caption leading-normal text-text-muted">{{ __('admin.look.'.$key.'.'.$value.'_d') }}</span>
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                    @if ($hinted)
                                        <span id="{{ $fid }}-hint" class="text-caption leading-normal text-text-muted">{{ __('admin.look.hint.'.$key) }}</span>
                                    @endif
                                    @error($key)
                                        <span id="{{ $errId }}" data-ferr class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                                            <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $message }}</span>
                                        </span>
                                    @enderror
                                </div>
                                @continue
                            @endif

                            @if ($key === 'share')
                                {{-- The share image lives in "Google & mạng xã hội": this row only leads there. --}}
                                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5 rounded-lg border border-border bg-surface-muted px-[15px] py-[13px]" wire:key="look-f-share" data-look-share>
                                    <div class="flex min-w-0 flex-[1_1_16rem] flex-col gap-0.5">
                                        <span class="text-[calc(0.84375rem+var(--user-text-boost))] font-medium text-text-strong">{{ __('admin.look.f.share') }}</span>
                                        <span class="text-caption leading-normal text-text-muted">{{ __('admin.look.hint.share') }}</span>
                                    </div>
                                    <x-bs-admin::button variant="outline" color="secondary" :href="route('admin.settings.seo').'#share-image'" class="shrink-0">
                                        <x-bs-admin::icon name="ri-arrow-right" class="size-[min(1.5rem,calc(0.9375rem+var(--user-text-boost)))] shrink-0" /><span>{{ __('admin.look.share_open') }}</span>
                                    </x-bs-admin::button>
                                </div>
                                @continue
                            @endif

                            @php
                                $picture = $pictures[$key];
                                $name = __('admin.look.f.'.$key);
                                $bad = $errors->has('images.'.$key);
                            @endphp
                            <div class="flex min-w-0 flex-col gap-1.5" wire:key="look-f-{{ $key }}" data-look-slot="{{ $key }}" data-jump="{{ str_replace('_', '-', $key) }}">
                                <span id="{{ $fid }}-l" class="{{ $label }}">{{ $name }}</span>
                                @if ($picture !== null)
                                    <div role="group" aria-labelledby="{{ $fid }}-l" class="flex flex-wrap items-center gap-3.5 rounded-lg border bg-surface p-3 {{ $bad ? 'border-danger-text' : 'border-border' }}"
                                         @if ($bad && ! $canPick) tabindex="-1" data-ferr-focus aria-describedby="{{ $errId }}" @endif>
                                        @if ($picture['thumb'] !== null)
                                            <img src="{{ $picture['thumb'] }}" alt="" class="size-[58px] shrink-0 rounded-md border border-border bg-surface-muted object-contain" loading="lazy" decoding="async">
                                        @else
                                            <span class="inline-flex size-[58px] shrink-0 items-center justify-center rounded-md border border-border bg-surface-muted text-text-muted"><x-bs-admin::icon name="ri-image-edit" class="size-6" /></span>
                                        @endif
                                        <div class="flex min-w-[8rem] flex-1 flex-col gap-0.5">
                                            <span class="text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong [overflow-wrap:anywhere]">{{ $picture['name'] }}</span>
                                            <span class="text-caption text-text-muted">{{ $picture['meta'] }}</span>
                                        </div>
                                        <div class="flex shrink-0 items-center gap-[7px]">
                                            @if ($canPick)
                                                <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="pickFor({{ Js::from($key) }})" data-look-change data-jump-focus
                                                                    :data-ferr-focus="$bad" :aria-describedby="trim(($bad ? $errId.' ' : '').$fid.'-hint')">{{ __('admin.seoset.share_change') }}</x-bs-admin::button>
                                            @endif
                                            <x-bs-admin::tooltip :text="__('admin.seoset.share_remove')">
                                                <x-bs-admin::button size="sm" variant="outline" color="secondary" icon wire:click="removeImage({{ Js::from($key) }})" :aria-label="__('admin.look.remove_aria', ['name' => $name])" data-look-remove>
                                                    <x-bs-admin::icon name="ri-delete-bin-6" class="size-[min(1.5rem,calc(0.9375rem+var(--user-text-boost)))]" />
                                                </x-bs-admin::button>
                                            </x-bs-admin::tooltip>
                                        </div>
                                    </div>
                                @elseif ($canPick)
                                    <button type="button" wire:click="pickFor({{ Js::from($key) }})" data-look-change data-jump-focus aria-labelledby="{{ $fid }}-l {{ $fid }}-pick"
                                            @if ($bad) data-ferr-focus @endif aria-describedby="{{ trim(($bad ? $errId.' ' : '').$fid.'-hint') }}"
                                            class="flex min-h-control w-full items-center gap-3.5 rounded-lg border border-dashed bg-surface p-4 text-start hover:border-primary-text {{ $bad ? 'border-danger-text' : 'border-border-strong' }}">
                                        <x-bs-admin::icon name="ri-image-add" class="size-6 shrink-0 text-text-muted" />
                                        <span id="{{ $fid }}-pick" class="min-w-0 text-[calc(0.78125rem+var(--user-text-boost))] text-text-muted">{{ __('admin.seoset.share_pick') }}</span>
                                    </button>
                                @else
                                    <div class="flex items-center gap-3.5 rounded-lg border border-dashed border-border-strong bg-surface-muted p-4"
                                         @if ($bad) tabindex="-1" data-ferr-focus aria-describedby="{{ $errId }}" @endif>
                                        <x-bs-admin::icon name="ri-image-add" class="size-6 shrink-0 text-text-muted" />
                                        <span class="min-w-0 text-[calc(0.78125rem+var(--user-text-boost))] text-text-muted">{{ __('admin.look.none') }}</span>
                                    </div>
                                @endif
                                <span id="{{ $fid }}-hint" class="text-caption leading-normal text-text-muted">{{ __('admin.look.hint.'.$key) }}</span>
                                @error('images.'.$key)
                                    <span id="{{ $errId }}" data-ferr class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                                        <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $message }}</span>
                                    </span>
                                @enderror
                            </div>
                        @endforeach
                        @error('images')
                            <span id="look-images-err" data-ferr data-ferr-focus tabindex="-1" class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                                <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $message }}</span>
                            </span>
                        @enderror
                    </div>
                </div>
            @endforeach
        </div>

    </div>

    {{-- The shared Image library, opened by an image slot (one picture goes back). --}}
    @include('admin::partials.media-picker-modal', ['pickedIds' => []])

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" :undo="$undo !== null ? 'undoRestore' : null" />
</x-bs-admin::settings-shell>
