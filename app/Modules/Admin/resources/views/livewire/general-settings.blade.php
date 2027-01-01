@php
    use App\Modules\Admin\Livewire\GeneralSettings;
    use App\Modules\Admin\Support\LangBar;
    use App\Modules\Admin\Support\Locales;
    use App\Modules\Tenancy\Context\SiteLocale;
    use App\Modules\Tenancy\Support\BusinessHours;
    use Illuminate\Support\Facades\Lang;
    use Illuminate\Support\Js;

    // "Thông tin chung" (design: settings section `general`): the language bar on a site with more
    // than one language, then one card per group (one open at a time, the first by default), each
    // with its fields in two columns on a wide page and one on a narrow one, and the page's own
    // save bar. Per-language fields carry the language code; on another language than the source
    // the shared fields are read-only and marked "Chung". A field's explanation opens in place
    // under its name with the (i) button.
    $glyph = 'size-[min(1.5rem,calc(1rem+var(--user-text-boost)))] shrink-0';
    $localeNames = (array) config('locales.labels');
    $nameOf = static fn (string $lc): string => (string) ($localeNames[$lc] ?? strtoupper($lc));
    $multi = count($locales) > 1;
    $onSource = $lang === $defaultLocale;
    $lockShared = $multi && ! $onSource;

    // Examples of a value's shape, not words to translate.
    $examples = ['taxCode' => '0312345678', 'licenseNo' => '0312345678', 'licenseDate' => '14/03/2019', 'moitUrl' => 'http://online.gov.vn/Home/WebDetails/12345',
        'phone' => '0901 234 567', 'facebook' => 'https://facebook.com/tencongty', 'youtube' => 'https://youtube.com/@tencongty',
        'tiktok' => 'https://tiktok.com/@tencongty', 'instagram' => 'https://instagram.com/tencongty', 'linkedin' => 'https://linkedin.com/company/tencongty', 'zalo' => '0901 234 567'];
    $placeholder = static fn (string $key): string => isset($examples[$key]) ? __('admin.gs.ph.example', ['value' => $examples[$key]]) : (Lang::has('admin.gs.ph.'.$key) ? __('admin.gs.ph.'.$key) : '');

    $hintOf = static function (string $key) use ($province, $provinces, $addressInFooter, $onSource, $i18nDraft, $lang, $defaultLocale): ?string {
        return match (true) {
            $key === 'wardId' => $province !== null ? __('admin.gs.hint.wardId', ['province' => $province->name]) : __('admin.gs.hint.wardFirst'),
            $key === 'provinceId' && $provinces->isEmpty() => __('admin.gs.no_catalog'),
            // the classic footer prints the address without a name, and a footer may leave the contact lines out
            $key === 'address_label' && ! $addressInFooter => null,
            // in another language an empty name shows the main language's, when there is one
            $key === 'address_label' && ! $onSource && trim($i18nDraft[$defaultLocale]['address_label'] ?? '') !== '' => __('admin.places.lang_note', ['lang' => Locales::label($lang), 'source' => Locales::label($defaultLocale)]),
            // what the footer prints instead, in the words of the language being filled in
            $key === 'address_label' => __('admin.gs.hint.address_label', ['name' => __('storefront.head_office', [], $lang)]),
            Lang::has('admin.gs.hint.'.$key) => __('admin.gs.hint.'.$key),
            default => null,
        };
    };

    $noHours = in_array($form['days'], ['', 'appointment'], true);
    $groupKeys = array_keys(GeneralSettings::GROUPS);
    $errorCount = count($errors->keys());
    $firstErrorGroup = 'name';
    foreach ($groupErrors as $g => $n) {
        $firstErrorGroup = $g;
        break;
    }

    $readOnly = 'bg-surface-muted text-text-muted';

    // The language bar: each language's state from how many of its own fields hold words. The name of the address
    // may stay empty, so it is a field to fill only once the main language has one.
    $langRows = [];
    $optional = trim($i18nDraft[$defaultLocale]['address_label'] ?? '') === '' ? ['address_label' => ''] : [];
    $langFields = array_map(static fn (array $row): array => array_diff_key($row, $optional), $i18nDraft);
    foreach ($langFields as $lc => $row) {
        $langRows[$lc] = ['done' => count(array_filter($row, static fn (string $v): bool => $v !== '')), 'mark' => null, 'live' => false];
    }
    $langBar = LangBar::items($langRows, $locales, $defaultLocale, app(SiteLocale::class)->public(), $lang,
        count(reset($langFields) ?: []), static fn (): string => '#');
    // where a link from another screen lands (data-jump, resources/js/admin-jump.js)
    $jumps = ['phone' => 'phone', 'address_line' => 'address'];
@endphp
<x-bs-admin::settings-shell active="general" :unsaved="$changes" :invalid="$errorCount" live-errors first-error="gs-first-error" :first-error-detail="['group' => $firstErrorGroup]">
    <x-slot:more><x-bs-admin::settings-restore-more :name="__('admin.gs.title')" /></x-slot:more>
    <div class="@container/gs flex flex-col gap-4" data-set-form
         x-data="{ open: {{ Js::from($groupKeys[0]) }}, info: null }"
         x-on:gs-first-error.window="open = $event.detail.group; $nextTick(() => $el.querySelector('[aria-invalid=true]:not([disabled])')?.focus())"
         x-on:keydown.escape="if (info) { const b = $el.querySelector('[aria-controls=\'' + info + '\']'); info = null; b?.focus() }">

        <x-bs-admin::settings-stamp :stamp="$stamp" />

        {{-- The language being edited (only on a site with more than one): the shared language bar, switching in place --}}
        @if ($multi)
            <x-bs-admin::lang-bar :langs="$langBar" :manage="route('admin.settings.languages')" pick="setLang" />
        @endif

        @if ($errorCount > 0)
            <x-bs-admin::alert color="danger" icon="ri-error-warning">{{ __('admin.gs.banner', ['count' => $errorCount]) }}</x-bs-admin::alert>
        @endif

        <div class="flex flex-col gap-3">
            @foreach (GeneralSettings::GROUPS as $group => $fields)
                @php
                    $visible = array_values(array_filter($fields, fn (array $f): bool => $f[1] !== 'note' && ($f[0] !== 'moitUrl' || $form['moitOn'] === true)));
                    $bodyId = 'gs-g-'.$group;
                @endphp
                <x-bs-admin::settings-group :key="$group" :id="$bodyId" :title="__('admin.gs.g.'.$group)" :count="count($visible)" :bad="$groupErrors[$group] ?? 0"
                                            :first="$group === $groupKeys[0]" class="grid items-start gap-x-5 gap-y-4 @min-[45rem]/gs:grid-cols-2">
                        @foreach ($fields as [$key, $kind, $perLang, $required])
                            @continue($key === 'moitUrl' && $form['moitOn'] !== true)
                            @php
                                $bag = $perLang ? "i18n.{$lang}.{$key}" : "form.{$key}";
                                $fid = 'gs-'.$key;
                                $hint = $kind === 'note' ? null : $hintOf($key);
                                $infoId = $fid.'-info';
                                $errId = $fid.'-err';
                                $bad = $errors->has($bag);
                                $locked = ! $perLang && $lockShared;
                                $label = __('admin.gs.f.'.$key).($required && (! $perLang || $onSource) ? ' *' : '');
                                $wide = in_array($kind, ['textarea', 'toggle', 'note'], true);
                                $describedBy = trim(($bad ? $errId : '').' '.($hint !== null ? $infoId : ''));
                                $source = $perLang && ! $onSource ? ($i18nDraft[$defaultLocale][$key] ?? '') : '';
                                $ph = $source !== '' ? $source : $placeholder($key);
                            @endphp

                            @if ($kind === 'note')
                                <p class="col-span-full flex items-start gap-2 rounded-md border border-info-text/30 bg-info-soft px-3 py-2.5 text-caption leading-relaxed text-info-text" role="note">
                                    <x-bs-admin::icon name="ri-information" class="mt-px size-ic-sm shrink-0" />
                                    <span class="min-w-0">{{ $key === 'region_note' ? __('admin.gs.region_note', ['name' => $nameOf($defaultLocale)]) : __('admin.gs.'.$key) }}</span>
                                </p>
                                @continue
                            @endif

                            @if ($kind === 'toggle')
                                <div class="col-span-full flex items-start justify-between gap-4" wire:key="gs-f-{{ $key }}">
                                    <div class="flex min-w-0 flex-col gap-1">
                                        <span id="{{ $fid }}-l" class="text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong">{{ $label }}</span>
                                        @if ($hint !== null)
                                            <button type="button" class="hit-area-row inline-flex items-center gap-1 self-start text-caption text-text-muted hover:text-primary-text"
                                                    x-on:click="info = info === '{{ $infoId }}' ? null : '{{ $infoId }}'" x-bind:aria-expanded="info === '{{ $infoId }}' ? 'true' : 'false'"
                                                    aria-controls="{{ $infoId }}" aria-label="{{ __('admin.gs.detail_aria', ['label' => __('admin.gs.f.'.$key)]) }}">
                                                <x-bs-admin::icon name="ri-information" class="size-ic-sm" />{{ __('admin.gs.detail') }}
                                            </button>
                                            <div id="{{ $infoId }}" role="note" x-show="info === '{{ $infoId }}'" x-cloak
                                                 class="rounded-lg border border-border bg-surface px-3 py-2.5 text-caption leading-relaxed text-text [overflow-wrap:break-word]">{{ $hint }}</div>
                                        @endif
                                    </div>
                                    <x-bs-admin::switch :checked="$form[$key] === true" aria-labelledby="{{ $fid }}-l"
                                        :disabled="$locked" wire:click="toggleMoit" />
                                </div>
                                @continue
                            @endif

                            <div @class(['flex min-w-0 flex-col gap-1.5', 'col-span-full' => $wide, 'max-md:gap-3.5' => $hint !== null]) wire:key="gs-f-{{ $key }}-{{ $perLang ? $lang : 'shared' }}" @if (isset($jumps[$key])) data-jump="{{ $jumps[$key] }}" @endif>
                                <span class="flex min-h-control flex-wrap items-center gap-x-[7px] max-md:min-h-7 gap-y-1 text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong">
                                    <label for="{{ $fid }}" class="cursor-pointer">{{ $label }}</label>
                                    @if ($perLang && $multi)
                                        <span class="inline-flex shrink-0 items-center rounded-sm bg-primary-soft px-1.5 py-px text-caption font-bold text-primary-text">{{ \App\Modules\Admin\Support\LangName::short($lang) }}</span>
                                    @endif
                                    @if ($locked)
                                        <span class="inline-flex shrink-0 items-center gap-1 rounded-sm bg-surface-muted px-1.5 py-px text-caption font-bold text-text-muted" title="{{ __('admin.gs.shared_title') }}">
                                            <x-bs-admin::icon name="ri-lock" class="size-[min(1.5rem,calc(0.75rem+var(--user-text-boost)))]" />{{ __('admin.gs.shared') }}
                                        </span>
                                    @endif
                                    @if ($hint !== null)
                                        <button type="button" class="hit-area inline-flex size-control shrink-0 items-center justify-center rounded-md text-text-muted hover:text-primary-text aria-expanded:text-primary-text max-md:size-7"
                                                x-on:click="info = info === '{{ $infoId }}' ? null : '{{ $infoId }}'" x-bind:aria-expanded="info === '{{ $infoId }}' ? 'true' : 'false'"
                                                aria-controls="{{ $infoId }}" aria-label="{{ __('admin.gs.info_aria') }}">
                                            <x-bs-admin::icon name="ri-information" class="size-ic-sm" />
                                        </button>
                                    @endif
                                </span>
                                @if ($hint !== null)
                                    <div id="{{ $infoId }}" role="note" x-show="info === '{{ $infoId }}'" x-cloak
                                         class="rounded-lg border border-border bg-surface px-3 py-2.5 text-caption leading-relaxed text-text [overflow-wrap:break-word]">{{ $hint }}</div>
                                @endif

                                @if ($kind === 'textarea')
                                    <textarea id="{{ $fid }}" rows="3" wire:model.live.blur="{{ $bag }}" placeholder="{{ $ph }}" maxlength="{{ GeneralSettings::MAX }}"
                                              @if ($perLang) lang="{{ $lang }}" @endif aria-invalid="{{ $bad ? 'true' : 'false' }}" @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
                                              class="field w-full min-w-0 rounded-md border bg-surface px-2.5 text-text placeholder:text-placeholder min-h-[5.5rem] resize-y py-2 {{ $bad ? 'border-danger-text' : 'border-border-input' }}"></textarea>
                                @elseif ($kind === 'text')
                                    <input id="{{ $fid }}" type="{{ in_array($key, ['facebook', 'youtube', 'tiktok', 'instagram', 'linkedin', 'moitUrl'], true) ? 'url' : ($key === 'email' ? 'email' : ($key === 'phone' ? 'tel' : 'text')) }}"
                                           wire:model.live.blur="{{ $bag }}" placeholder="{{ $ph }}" maxlength="{{ GeneralSettings::MAX }}" @if ($locked) readonly @endif
                                           @if ($perLang) lang="{{ $lang }}" @endif @if ($key === 'licenseDate') inputmode="numeric" @endif
                                           aria-invalid="{{ $bad ? 'true' : 'false' }}" @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
                                           class="field w-full min-w-0 rounded-md border bg-surface px-2.5 text-text placeholder:text-placeholder {{ $bad ? 'border-danger-text' : 'border-border-input' }} {{ $locked ? $readOnly : '' }}">
                                @else
                                    @php
                                        $disabled = $locked
                                            || ($key === 'wardId' && $province === null)
                                            || ($key === 'provinceId' && $provinces->isEmpty())
                                            || (in_array($key, ['opens', 'closes'], true) && $noHours);
                                    @endphp
                                    <select id="{{ $fid }}" wire:model.live="{{ $bag }}" @disabled($disabled)
                                            aria-invalid="{{ $bad ? 'true' : 'false' }}" @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
                                            class="field w-full min-w-0 rounded-md border bg-surface px-2.5 text-text placeholder:text-placeholder cursor-pointer disabled:cursor-not-allowed {{ $bad ? 'border-danger-text' : 'border-border-input' }} {{ $disabled ? $readOnly : '' }}">
                                        @switch($key)
                                            @case('provinceId')
                                                <option value="">{{ __('admin.gs.pick_province') }}</option>
                                                @foreach ($provinces as $p)
                                                    <option value="{{ $p->id }}">{{ $p->name }}</option>
                                                @endforeach
                                                @break
                                            @case('wardId')
                                                <option value="">{{ $province !== null ? __('admin.gs.pick_ward') : __('admin.gs.pick_ward_first') }}</option>
                                                @foreach ($wards as $w)
                                                    <option value="{{ $w->id }}">{{ $w->name }}</option>
                                                @endforeach
                                                @break
                                            @case('days')
                                                <option value="">{{ __('admin.gs.days.none') }}</option>
                                                @foreach (array_keys(BusinessHours::DAYS) as $d)
                                                    <option value="{{ $d }}">{{ __('admin.gs.days.'.$d) }}</option>
                                                @endforeach
                                                @break
                                            @case('opens')
                                            @case('closes')
                                                @foreach (BusinessHours::TIMES as $t)
                                                    <option value="{{ $t }}">{{ $t }}</option>
                                                @endforeach
                                                @break
                                            @case('timezone')
                                                @foreach ($zones as $z)
                                                    <option value="{{ $z }}">{{ Lang::has('admin.gs.tz.'.$z) ? __('admin.gs.tz.'.$z) : $z }}</option>
                                                @endforeach
                                                @break
                                            @case('dateFormat')
                                                @foreach (\App\Modules\Tenancy\Context\SiteTime::DATE_FORMATS as $df)
                                                    <option value="{{ $df }}">{{ __('admin.gs.df.'.$df) }}</option>
                                                @endforeach
                                                @break
                                        @endswitch
                                    </select>
                                @endif

                                @error($bag)
                                    <span id="{{ $errId }}" data-ferr class="inline-flex items-start gap-[5px] text-caption text-danger-text">
                                        <x-bs-admin::icon name="ri-error-warning" class="mt-px size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0" /><span class="min-w-0">{{ $message }}</span>
                                    </span>
                                @enderror
                            </div>
                        @endforeach
                        @if ($group === 'contact')
                            {{-- «Địa điểm khác»: the way to the website's other places, a screen of its own. --}}
                            <div class="col-span-full flex flex-wrap items-center gap-x-4 gap-y-2.5 rounded-lg border border-border bg-surface-muted px-[0.9375rem] py-[0.8125rem]" data-jump="other-places">
                                <div class="min-w-0 flex-[1_1_16rem]">
                                    <span id="gs-places-l" class="block text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong">{{ __('admin.places.h') }}</span>
                                    <span id="gs-places-d" class="mt-0.5 block text-caption leading-relaxed text-text-muted">{{ $places > 0 ? __('admin.gs.places_some', ['count' => $places]).($placesInFooter ? ' '.__('admin.gs.places_used') : '') : __('admin.gs.places_none') }}</span>
                                </div>
                                <x-bs-admin::button variant="outline" color="neutral" :href="route('admin.settings.places')" data-jump-focus aria-describedby="gs-places-l gs-places-d">
                                    <x-bs-admin::icon :name="$places > 0 ? 'ri-arrow-right' : 'ri-add'" :class="$glyph" /><span>{{ __($places > 0 ? 'admin.places.manage' : 'admin.places.add') }}</span>
                                </x-bs-admin::button>
                            </div>
                        @endif
                </x-bs-admin::settings-group>
            @endforeach
        </div>

    </div>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" :undo="$undo !== null ? 'undoRestore' : null" />
</x-bs-admin::settings-shell>
