{{--
    The "Trình bày" panel of one block (StyleProps; labels from the page-builder design): colour set,
    background photo, layout and the advanced choices. Each choice goes through Editor::setLook (a
    value that is not listed is ignored); the anchor is typed and made valid on blur.
    In the page builder's panel ($grouped) it is the whole of «Trình bày»: «Kiểu bố cục» first, and the
    kind's own choices and list settings (LookRows, Editor::setBlockChoice) inside «Bố cục».
    $i = block index, $block, $look = Editor::looks()[$i], $schemeColours = Editor::schemeColours().
--}}
@php
    $props = $block['props'];
    $photoBlock = in_array($block['type'], ['page_header', 'hero_slider'], true);
    $pressed = fn (string $prop, string $value): string => ($props[$prop] ?? null) === $value ? 'true' : 'false';
    $choiceRow = [
        'width' => ['narrow', 'contained', 'full'],
        'align' => ['left', 'center'],
    ];
    // board 27's order: the site's choice, none, the rule across the row, then the shapes
    $decor = ['inherit', 'none', ...\App\Modules\Theme\Theming\HeadingDecor::RULE_STYLES, ...\App\Modules\Theme\Theming\HeadingDecor::STYLES];
    $headDecor = in_array($props['heading_decor'] ?? null, $decor, true) ? $props['heading_decor'] : 'inherit';
    $hideOn = $props['hide_on'] ?? 'none';
    $motion = in_array($props['motion'] ?? null, \App\Modules\Theme\Components\StyleProps::MOTION, true) ? $props['motion'] : 'auto';
    $autoMotion = \App\Modules\Theme\Components\StyleProps::autoMotion($block['type']);
    $summary = __('entries.look_summary_hide_'.(in_array($hideOn, ['none', 'mobile', 'desktop'], true) ? $hideOn : 'none'))
        .' · '.__('entries.look_summary_motion_'.($motion === 'auto' ? $autoMotion : $motion))
        .(! empty($props['anchor_id']) ? ' · #'.$props['anchor_id'] : '');
    $inPanel = $grouped ?? false;
    $ownSchema = $inPanel ? ($schemas[$block['type']] ?? []) : [];
    $layoutRow = $inPanel ? \App\Modules\Admin\Support\Builder\LookRows::layout($block['type'], $ownSchema, $props) : null;
    $kindRows = $inPanel ? \App\Modules\Admin\Support\Builder\LookRows::choices($block['type'], $ownSchema, $props) : [];
    // the list's settings follow the tabs only where the page draws them (two sub-categories with posts)
    $tabsDrawn = $inPanel && $block['type'] === 'entry_grid' && app(\App\Modules\Admin\Support\Builder\ListCount::class)->drawsTabs($props, $fgLocale);
    // a plain list draws a heading of its own until an alignment or a decoration is chosen: neither alignment is marked
    $headAlign = match (true) {
        in_array($props['heading_align'] ?? null, ['left', 'center'], true) => $props['heading_align'],
        ! \App\Modules\Admin\Support\Builder\LookRows::headingLeft($block['type'], $props, $tabsDrawn) => 'center',
        $headDecor === 'inherit' => null,
        default => 'left',
    };
    // a choice that would change nothing on this block is not offered
    $offered = static fn (string $prop, string $value = ''): bool => ! \App\Modules\Admin\Support\Builder\LookRows::idle($block['type'], $prop, $value, $props);
    // what the list is now is asked only in the panel; the count is read only when a row needs it
    $listRows = $inPanel ? \App\Modules\Admin\Support\Builder\LookRows::display($block['type'], $ownSchema, $props, $tabsDrawn,
        fn (): int => app(\App\Modules\Admin\Support\Builder\ListCount::class)->of($block['type'], $props, $fgLocale)) : [];
    // board 27: how big a partner logo is drawn on each screen
    $logoSizes = $inPanel && $block['type'] === 'partners' ? \App\Modules\Admin\Support\Builder\LookRows::logoSizes($props) : null;
    $legendIcon = 'size-[calc(1rem+var(--user-text-boost)*0.5)] shrink-0 text-primary-text';
@endphp
<fieldset class="block-look" wire:key="look-{{ $i }}">
    <legend @class(['sr-only' => $inPanel])>{{ __('entries.look_heading') }}</legend>
    @if ($layoutRow !== null)
        <div class="block-look__setting" role="group" aria-labelledby="{{ $idp ?? '' }}look-{{ $i }}-kind">
            <span class="block-look__label" id="{{ $idp ?? '' }}look-{{ $i }}-kind">{{ $layoutRow['label'] }}</span>
            <div class="pb-kinds">
                @foreach ($layoutRow['options'] as $option)
                    <button type="button" class="pb-kind" wire:click="setBlockChoice({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($layoutRow['prop']) }}, {{ \Illuminate\Support\Js::from($option['value']) }})" aria-pressed="{{ $layoutRow['now'] === $option['value'] ? 'true' : 'false' }}">{{ $option['label'] }}</button>
                @endforeach
            </div>
            @if ($layoutRow['note'] !== '')
                <p class="block-look__hint">{{ $layoutRow['note'] }}</p>
            @endif
        </div>
    @endif

    @if ($offered('scheme'))
    <fieldset class="block-look__group">
        <legend>@if ($inPanel)<x-bs-admin::icon name="ri-palette" :class="$legendIcon" />@endif{{ __('entries.look_scheme') }}</legend>
        <div class="block-look__schemes">
            @foreach (\App\Modules\Theme\Components\StyleProps::SCHEMES as $set)
                @continue(! $offered('scheme', $set))
                @php
                    $c = $schemeColours[$set];
                    $desc = __('entries.look_scheme_'.$set.'_desc');
                    // null: the colours cannot be measured, so the card says nothing either way
                    $read = $c['readable'] === null ? null : __($c['readable'] ? 'entries.look_easy_to_read' : 'entries.look_hard_to_read');
                @endphp
                <button type="button" class="block-look__scheme" wire:click="setLook({{ $i }}, 'scheme', '{{ $set }}')" aria-pressed="{{ $look['scheme'] === $set ? 'true' : 'false' }}"@if ($inPanel) title="{{ $desc }}{{ $read !== null ? ' · '.$read : '' }}" aria-description="{{ $desc }}"@endif @if ($inPanel && ! $look['image']) data-pb-look="{{ $i }}" data-pb-set="{{ $set }}"@endif>
                    <span class="block-look__sample" style="background:{{ $c['bg'] }};color:{{ $c['head'] }}" aria-hidden="true">
                        <b>{{ __('entries.look_sample_title') }}</b>
                        <span style="color:{{ $c['body'] }}">{{ __('entries.look_sample_body') }}</span>
                        <span class="block-look__buttons">
                            <span style="background:{{ $c['button'] }};color:{{ $c['button_text'] }}">{{ __('entries.look_sample_button') }}</span>
                            <span style="color:{{ $c['secondary'] }};box-shadow:inset 0 0 0 1.5px {{ $c['secondary'] }}">{{ __('entries.look_sample_secondary') }}</span>
                        </span>
                    </span>
                    <span>{{ __('entries.look_scheme_'.$set) }}</span>
                    @if ($read !== null)
                        {{-- the warning colour is too light for words on the chosen card: it is the glyph's only --}}
                        <span @class(['block-look__read', 'text-success-text' => $c['readable'], 'text-text' => ! $c['readable']])>
                            <x-bs-admin::icon :name="$c['readable'] ? 'ri-checkbox-circle-line' : 'ri-error-warning'" :class="'size-[calc(0.75rem+var(--user-text-boost))] shrink-0'.($c['readable'] ? '' : ' text-warning-text')" />{{ $read }}
                        </span>
                    @endif
                    @unless ($inPanel)
                        <span class="block-look__hint">{{ $desc }}</span>
                    @endunless
                </button>
            @endforeach
        </div>
        @if ($look['clash'])
            <p class="block-look__warn">{{ __('entries.look_scheme_clash', ['scheme' => __('entries.look_scheme_'.$look['scheme'])]) }}</p>
        @endif
        @if ($look['image'])
            <p class="block-look__hint">{{ __('entries.look_image_on_note') }}</p>
        @elseif (\App\Modules\Admin\Support\Builder\LookRows::photoBehind($block['type'], $props))
            <p class="block-look__hint">{{ __('entries.look_photo_on_note') }}</p>
        @endif
        <p class="block-look__hint">{{ __('entries.look_scheme_note') }}</p>
    </fieldset>
    @endif
    @unless ($photoBlock || ! $offered('bg_image'))
        <fieldset class="block-look__group" data-picker-home>
            <legend>@if ($inPanel)<x-bs-admin::icon name="ri-image" :class="$legendIcon" />@endif{{ __('entries.look_image') }}</legend>
            @if ($look['image'])
                @if (is_int($props['bg_image'] ?? null) && ! empty($blockImageUrls[$props['bg_image']]))
                    <img src="{{ $blockImageUrls[$props['bg_image']] }}" alt="" class="block-look__photo" width="160" height="90" style="width:160px;height:90px;object-fit:cover;display:block">
                @endif
                <div class="block-look__actions">
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:island="mediaPicker" wire:click="openBlockImagePicker('{{ $i }}.props.bg_image')">{{ __('entries.look_image_change') }}</x-bs-admin::button>
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="removeLookImage({{ $i }})">{{ __('entries.look_image_remove') }}</x-bs-admin::button>
                </div>
                <div class="block-look__setting" role="group" aria-labelledby="{{ $idp ?? '' }}look-{{ $i }}-overlay">
                    <span class="block-look__label" id="{{ $idp ?? '' }}look-{{ $i }}-overlay">{{ __('entries.look_overlay') }}</span>
                    <div class="seg seg-soft">
                        @foreach (['0', '75', '90'] as $value)
                            <button type="button" wire:click="setLook({{ $i }}, 'overlay', '{{ $value }}')" aria-pressed="{{ ($props['overlay'] ?? '0') === $value ? 'true' : 'false' }}">{{ __('entries.look_overlay_'.$value) }}</button>
                        @endforeach
                    </div>
                </div>
            @else
                <div class="block-look__actions">
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:island="mediaPicker" wire:click="openBlockImagePicker('{{ $i }}.props.bg_image')">{{ __('entries.look_image_add') }}</x-bs-admin::button>
                </div>
                <p class="block-look__hint">{{ __('entries.look_image_hint') }}</p>
            @endif
        </fieldset>
    @endunless

    <fieldset class="block-look__group">
        <legend>@if ($inPanel)<x-bs-admin::icon name="ri-layout-4" :class="$legendIcon" />@endif{{ __('entries.look_layout') }}</legend>
        @foreach ($look['split'] ? ['spacing_top', 'spacing_bottom'] : ['spacing'] as $row)
            <div class="block-look__setting" role="group" aria-labelledby="{{ $idp ?? '' }}look-{{ $i }}-{{ $row }}">
                <span class="block-look__label" id="{{ $idp ?? '' }}look-{{ $i }}-{{ $row }}">{{ __('entries.look_'.$row) }}</span>
                <div class="seg seg-soft">
                    @foreach (['none', 's', 'm', 'l', 'xl'] as $value)
                        <button type="button" wire:click="setLook({{ $i }}, '{{ $row }}', '{{ $value }}')" aria-pressed="{{ $pressed($row === 'spacing' ? 'spacing_top' : $row, $value) }}">{{ __('entries.look_spacing_'.$value) }}</button>
                    @endforeach
                </div>
            </div>
        @endforeach
        @if (! isset($props['spacing_top']) && ! isset($props['spacing_bottom']))
            <p class="block-look__hint">{{ __('entries.look_spacing_unset') }}</p>
        @endif
        @foreach ($choiceRow as $prop => $values)
            @continue(! $offered($prop))
            <div class="block-look__setting" role="group" aria-labelledby="{{ $idp ?? '' }}look-{{ $i }}-{{ $prop }}">
                <span class="block-look__label" id="{{ $idp ?? '' }}look-{{ $i }}-{{ $prop }}">{{ __('entries.look_'.$prop) }}</span>
                <div class="seg seg-soft">
                    @foreach ($values as $value)
                        @continue(! $offered($prop, $value))
                        <button type="button" wire:click="setLook({{ $i }}, '{{ $prop }}', '{{ $value }}')" aria-pressed="{{ ($props[$prop] ?? $values[$prop === 'width' ? 1 : 0]) === $value ? 'true' : 'false' }}">{{ __('entries.look_'.$prop.'_'.$value) }}</button>
                    @endforeach
                </div>
                @if ($inPanel && $prop === 'width' && \App\Modules\Admin\Support\Builder\LookRows::widerOnly($block['type'], $props))
                    {{-- the desktop preview is narrower than a wide page, where the widths differ --}}
                    <p class="block-look__hint" x-show="device === 'desktop'">{{ __('entries.look_width_note') }}</p>
                @endif
            </div>
        @endforeach
        @foreach ($kindRows as $row)
            @include('admin::livewire.entries.partials.look-choice')
        @endforeach
        @if ($look['heading'] ?? false)
            {{-- board 27: a block that draws a section heading — its alignment, then its decoration --}}
            <div class="block-look__setting" role="group" aria-labelledby="{{ $idp ?? '' }}look-{{ $i }}-heading_align">
                <span class="block-look__label" id="{{ $idp ?? '' }}look-{{ $i }}-heading_align">{{ __('entries.prop.heading_align') }}</span>
                <div class="seg seg-soft">
                    @foreach (['center', 'left'] as $value)
                        <button type="button" wire:click="setLook({{ $i }}, 'heading_align', '{{ $value }}')" aria-pressed="{{ $headAlign === $value ? 'true' : 'false' }}">{{ __('entries.look_align_'.$value) }}</button>
                    @endforeach
                </div>
            </div>
            <div class="block-look__setting">
                <label class="block-look__label" for="{{ $idp ?? '' }}look-{{ $i }}-heading_decor">{{ __('entries.prop.heading_decor') }}</label>
                <select id="{{ $idp ?? '' }}look-{{ $i }}-heading_decor" wire:change="setLook({{ $i }}, 'heading_decor', $event.target.value)" class="field block w-full rounded border border-border-input bg-surface px-3 font-normal text-text transition-colors focus:border-primary-text">
                    @foreach ($decor as $value)
                        <option value="{{ $value }}" @selected($headDecor === $value)>{{ in_array($value, ['inherit', 'none'], true) ? __('entries.look_heading_decor_'.$value) : __('entries.opt_heading_decor_'.$value) }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @foreach ($listRows as $row)
            @include('admin::livewire.entries.partials.look-choice')
        @endforeach
        @if ($logoSizes !== null)
            @include('admin::livewire.entries.partials.look-choice', ['row' => $logoSizes])
        @endif
        <div>
            <x-bs-admin::switch row wire:click="toggleLookSplit({{ $i }})" :checked="$look['split']">{{ __('entries.look_split') }}</x-bs-admin::switch>
            @foreach (['corner', 'shadow'] as $prop)
                @php
                    $on = ($props[$prop] ?? 'none') === 'soft';
                    $noted = $on && $prop === 'corner' && ! \App\Modules\Admin\Support\Builder\LookRows::edgeChosen($props);
                @endphp
                <x-bs-admin::switch row wire:click="setLook({{ $i }}, '{{ $prop }}', '{{ $on ? 'none' : 'soft' }}')" :checked="$on" :aria-describedby="$noted ? ($idp ?? '').'look-corner-note-'.$i : null">{{ __('entries.look_'.$prop) }}</x-bs-admin::switch>
                @if ($noted)
                    <p class="block-look__hint" id="{{ $idp ?? '' }}look-corner-note-{{ $i }}">{{ __('entries.look_corner_note') }}</p>
                @endif
            @endforeach
        </div>
    </fieldset>

    {{-- wire:ignore.self: a choice re-renders the panel, and the section stays as the user left it. --}}
    <details class="block-look__group" wire:ignore.self>
        <summary>{{ __('entries.look_advanced') }} <span class="block-look__hint">{{ $summary }}</span></summary>
        <div class="block-look__setting" role="group" aria-labelledby="{{ $idp ?? '' }}look-{{ $i }}-hide_on">
            <span class="block-look__label" id="{{ $idp ?? '' }}look-{{ $i }}-hide_on">{{ __('entries.look_hide_on') }}</span>
            <div class="seg seg-soft">
                @foreach (['none', 'desktop', 'mobile'] as $value)
                    <button type="button" wire:click="setLook({{ $i }}, 'hide_on', '{{ $value }}')" aria-pressed="{{ $hideOn === $value ? 'true' : 'false' }}">{{ __('entries.look_hide_on_'.$value) }}</button>
                @endforeach
            </div>
        </div>
        <div class="block-look__setting" role="group" aria-labelledby="{{ $idp ?? '' }}look-{{ $i }}-motion">
            <span class="block-look__label" id="{{ $idp ?? '' }}look-{{ $i }}-motion">{{ __('entries.look_motion') }}</span>
            <div class="seg seg-soft">
                @foreach (['auto', 'none', 'fade', 'rise'] as $value)
                    <button type="button" wire:click="setLook({{ $i }}, 'motion', '{{ $value }}')" aria-pressed="{{ $motion === $value ? 'true' : 'false' }}">{{ __('entries.look_motion_'.$value) }}</button>
                @endforeach
            </div>
            @if ($look['first'])
                <p class="block-look__hint">{{ __('entries.look_motion_first') }}</p>
            @elseif (app(\App\Modules\Theme\Theming\ThemeResolver::class)->motionOff())
                <p class="block-look__hint">{{ __('entries.look_motion_site_off') }}</p>
            @elseif ($motion === 'auto')
                <p class="block-look__hint">{{ __('entries.look_motion_auto_hint', ['effect' => __('entries.look_summary_motion_'.$autoMotion)]) }}</p>
            @endif
        </div>
        <label class="block-look__setting">
            <span class="block-look__label">{{ __('entries.look_anchor') }}</span>
            <span class="block-look__anchor">#<input type="text" wire:model.blur.live.blur="blocks.{{ $i }}.props.anchor_id" placeholder="lien-he" class="field" maxlength="64" autocapitalize="off" spellcheck="false"@error("blocks.{$i}.props.anchor_id") aria-invalid="true" aria-describedby="{{ $idp ?? '' }}look-{{ $i }}-anchor-e"@enderror></span>
        </label>
        @error("blocks.{$i}.props.anchor_id") <p class="error" id="{{ $idp ?? '' }}look-{{ $i }}-anchor-e">{{ $message }}</p> @enderror
        <p class="block-look__hint">{{ __('entries.look_anchor_hint') }}</p>
    </details>
</fieldset>
