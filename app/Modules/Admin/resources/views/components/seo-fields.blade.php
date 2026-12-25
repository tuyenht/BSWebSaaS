@props([
    // The form's field names (Livewire properties). `excerpt` null = this form has no short description.
    'excerpt' => null,
    // whether the short description holds a text of «Trợ lý viết bài» that can be taken back (PutsAiDraftIntoForm)
    'aiUndo' => false,
    'titleModel' => 'seoTitle',
    'descriptionModel' => 'seoDescription',
    // The page's own title: the preview shows it while the Google title is empty.
    'pageTitleModel' => 'title',
    // The slug field: the preview's address ends with it as it is typed.
    'slugModel' => 'slug',
    // post · page · product: picks the short description's hint and example.
    'kind' => 'page',
    // The preview's address around the slug (SeoFields::address): the site's primary domain, the
    // language prefix and the path before the slug; `home` replaces it all for the home slug.
    'address' => ['base' => '', 'home' => null, 'homeSlug' => 'home'],
    'locale' => 'vi',
    'multiLocale' => false,
    // An Alpine expression giving the language the title and description are written in, for a form
    // that switches between its language versions (the categories drawer): each of the two labels
    // then carries the shared language chip, in place of the fixed chip on the card's head.
    'labelChip' => null,
    'id' => 'seo',
    // all · excerpt · card: a screen whose board puts other cards between the short description
    // and the Google card draws the two parts apart (same `id`, each part keeps its own ids).
    'part' => 'all',
    // the member may only read the form (a product editor's «Chỉ được xem»): the fields are locked
    'readonly' => false,
    // «Từ khóa muốn lên top» (design 07, posts and pages): the field's Livewire property, and the note
    // beside its label. Null = this form has no keyword field (products, categories, the settings).
    'keywordModel' => null,
    'keywordNote' => null,
    // «Ảnh chia sẻ» on the Google preview (designs 07 and 05, posts and pages): the picture a shared link
    // shows, its words and buttons (Editor::shareCard). Null = this form has none (products, the settings).
    'share' => null,
    // «Gợi ý tiêu đề & mô tả» (design 07, posts and pages): what the seo-suggest component draws, and `undo`
    // when «Hoàn tác bản AI» has something to put back. Null = this form has no suggestion.
    'suggest' => null,
])
@php
    use App\Modules\Admin\Support\SeoFields;
    use App\Modules\Cms\Validation\EntryContentRules;
    use Illuminate\Support\Js;

    // "Hiện thế nào trên Google" (design 07 #pe-seo, the post editor's view-model in 05, the product
    // editor's card in 09): the short description card (posts and pages), then the collapsible card
    // with the Google title and description, each with its length meter, and the Google preview.
    // Meters and preview run in the browser (admin-seo-fields.js) on the deferred wire:model values;
    // the limits are SeoFields::LIMITS, the one table. Nothing here is rendered unescaped.
    $limits = SeoFields::LIMITS;
    $excerptLimits = $limits['excerpt'];
    $cardFields = array_values(array_filter([$titleModel, $descriptionModel]));
    $config = SeoFields::clientConfig(
        ['excerpt' => $excerpt, 'title' => $titleModel, 'description' => $descriptionModel, 'pageTitle' => $pageTitleModel, 'slug' => $slugModel],
        $address,
        $errors->hasAny($cardFields),
    );
    $bandIcons = ['empty' => 'ri-edit', 'short' => 'ri-arrow-up', 'near' => 'ri-arrow-right-up', 'good' => 'ri-check', 'long' => 'ri-error-warning', 'over' => 'ri-close-circle'];
    // `field` (the shared size) is written on each control itself, so the size check sees it.
    $field = 'block w-full rounded-md border border-border-input bg-surface-muted px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text';
    $label = 'inline-flex min-w-0 max-w-full flex-wrap items-center gap-x-1.5 gap-y-1 text-small font-semibold';
    $labelRow = 'mb-1.5 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1';
    $error = 'mt-1 text-small text-danger-text';
    $chip = $multiLocale && $labelChip === null ? \App\Modules\Admin\Support\LangName::short($locale) : null;
@endphp
<div data-seo-fields class="flex flex-col gap-4" x-data="bsSeoFields({{ Js::from($config) }})">
    @if ($excerpt !== null && $part !== 'card')
        <section class="rounded-md border border-border bg-surface px-5 py-4 shadow-card">
            <div class="{{ $labelRow }}">
                <label for="{{ $id }}-excerpt" class="{{ $label }} text-text-strong">
                    <span>{{ __('admin.seo.excerpt_label') }}</span>
                    @if ($chip)
                        <span class="rounded-sm bg-primary-soft px-1.5 text-caption font-bold text-primary-text" title="{{ __('admin.seo.locale_chip_title') }}">{{ $chip }}</span>
                    @endif
                </label>
                <span id="{{ $id }}-excerpt-c" class="seo-count" :data-b="excerptMeter.band" data-b="empty">
                    @foreach ($bandIcons as $band => $icon)
                        <x-bs-admin::icon :name="$icon" x-show="excerptMeter.band === '{{ $band }}'" x-cloak />
                    @endforeach
                    <span x-text="excerptMeter.text"></span>
                </span>
            </div>
            @if ($aiUndo)
                <x-bs-admin::ai-undo part="excerpt" :to="$id.'-excerpt'" class="mb-1.5" />
            @endif
            <textarea id="{{ $id }}-excerpt" wire:model="{{ $excerpt }}" @readonly($readonly) rows="3" maxlength="{{ SeoFields::hardCap('excerpt') }}" lang="{{ $locale }}"
                      placeholder="{{ __($kind === 'post' ? 'admin.seo.excerpt_placeholder_post' : 'admin.seo.excerpt_placeholder_page') }}"
                      aria-describedby="{{ $id }}-excerpt-c {{ $id }}-excerpt-h @error($excerpt) {{ $id }}-excerpt-e @enderror" @error($excerpt) aria-invalid="true" @enderror
                      class="field {{ $field }} resize-y py-2.5"></textarea>
            <span class="seo-meter" :data-b="excerptMeter.band" aria-hidden="true">
                <span class="seo-meter__zone" :style="{ left: excerptMeter.lo + '%', width: excerptMeter.zw + '%' }"></span>
                <span class="seo-meter__fill" :style="{ width: excerptMeter.pct + '%' }"></span>
                <span class="seo-meter__tick" :style="{ left: excerptMeter.tick + '%' }"></span>
            </span>
            @error($excerpt) <p id="{{ $id }}-excerpt-e" class="{{ $error }}">{{ $message }}</p> @enderror
            <p id="{{ $id }}-excerpt-h" class="mt-1.5 text-caption text-text-muted">
                {{ __($kind === 'post' ? 'admin.seo.excerpt_hint_post' : 'admin.seo.excerpt_hint_page', ['lo' => $excerptLimits['best'][0], 'hi' => $excerptLimits['best'][1], 'cap' => SeoFields::hardCap('excerpt')]) }}
            </p>
        </section>
    @endif

    @if ($part !== 'excerpt')
    <section id="{{ $id }}-card" class="overflow-hidden rounded-md border border-border bg-surface shadow-card">
        <h2 class="m-0">
            <button type="button" id="{{ $id }}-head" x-on:click="toggle()" :aria-expanded="open ? 'true' : 'false'" aria-expanded="false" aria-controls="{{ $id }}-body"
                    class="flex min-h-hit w-full items-center gap-2.5 px-5 py-3 text-left transition-colors hover:bg-surface-hover">
                <x-bs-admin::icon name="ri-search-eye" class="size-(--icon-md) shrink-0 text-primary-text" />
                <span class="flex min-w-0 flex-col gap-0.5">
                    <span class="text-small font-semibold text-text-strong">{{ __('admin.seo.card_title') }}</span>
                    <span x-show="!open" class="text-caption text-text-muted">{{ __('admin.seo.card_hint') }}</span>
                </span>
                @if ($chip)
                    <span class="rounded-sm bg-primary-soft px-1.5 text-caption font-bold text-primary-text" title="{{ __('admin.seo.locale_chip_title') }}">{{ $chip }}</span>
                @endif
                <x-bs-admin::icon name="ri-arrow-down-s" class="seo-chev ms-auto size-(--icon-md) shrink-0 text-text-muted" ::data-open="open ? 'true' : 'false'" />
            </button>
        </h2>

        <div id="{{ $id }}-body" x-show="open" x-cloak role="region" aria-labelledby="{{ $id }}-head" class="flex flex-col gap-4 px-5 pt-1 pb-5">
            @if ($suggest !== null)
                <x-bs-admin::seo-suggest :ai="$suggest['ai']" :proposal="$suggest['proposal']" :failed="$suggest['failed']" :no-body="$suggest['noBody']"
                                         :filled="$suggest['filled']" :doc="$suggest['doc']" :locale="$locale" :id="$id" />
            @endif
            @if ($keywordModel !== null)
                {{-- The editor's own note for writing the page: the website never shows it (design 07: no length meter, no language chip). --}}
                <div>
                    <div class="{{ $labelRow }}">
                        <label for="{{ $id }}-keyword" class="{{ $label }} text-text">{{ __('entries.ed.keyword_label') }}</label>
                        @if ($keywordNote !== null)
                            <span id="{{ $id }}-keyword-h" class="text-caption text-text-muted">{{ $keywordNote }}</span>
                        @endif
                    </div>
                    <input type="text" id="{{ $id }}-keyword" wire:model="{{ $keywordModel }}" @readonly($readonly) maxlength="{{ EntryContentRules::FOCUS_KEYWORD_MAX }}" lang="{{ $locale }}"
                           placeholder="{{ __('entries.ed.keyword_ph') }}" aria-describedby="{{ $keywordNote !== null ? $id.'-keyword-h' : '' }} @error($keywordModel) {{ $id }}-keyword-e @enderror" @error($keywordModel) aria-invalid="true" @enderror
                           class="field {{ $field }}">
                    @error($keywordModel) <p id="{{ $id }}-keyword-e" class="{{ $error }}" x-init="open = true">{{ $message }}</p> @enderror
                </div>
            @endif

            <div>
                <div class="{{ $labelRow }}">
                    <label for="{{ $id }}-title" class="{{ $label }} text-text">{{ __('admin.seo.title_label') }}@if ($multiLocale && $labelChip !== null) <x-bs-admin::lang-chip :code="$locale" :x="$labelChip" />@endif</label>
                    <span id="{{ $id }}-title-c" class="seo-count" :data-b="titleMeter.band" data-b="empty">
                        @foreach ($bandIcons as $band => $icon)
                            <x-bs-admin::icon :name="$icon" x-show="titleMeter.band === '{{ $band }}'" x-cloak />
                        @endforeach
                        <span x-text="titleMeter.text"></span>
                    </span>
                </div>
                @if ($suggest['undo'] ?? false)
                    <x-bs-admin::button variant="outline" color="neutral" size="sm" class="mb-1.5" data-seo-undo title="{{ __('entries.seo_ai.undo_tip') }}"
                                        x-on:click="$wire.undoSeo().then(() => document.getElementById('{{ $id }}-title')?.focus())"><x-bs-admin::icon name="ri-arrow-go-back" class="size-(--icon-sm) shrink-0 text-text-muted" />{{ __('entries.seo_ai.undo') }}</x-bs-admin::button>
                @endif
                <input type="text" id="{{ $id }}-title" wire:model="{{ $titleModel }}" @readonly($readonly) maxlength="{{ SeoFields::hardCap('seoTitle') }}" lang="{{ $locale }}"
                       placeholder="{{ __('admin.seo.title_placeholder') }}" aria-describedby="{{ $id }}-title-c @error($titleModel) {{ $id }}-title-e @enderror" @error($titleModel) aria-invalid="true" @enderror
                       class="field {{ $field }}">
                <span class="seo-meter" :data-b="titleMeter.band" aria-hidden="true">
                    <span class="seo-meter__zone" :style="{ left: titleMeter.lo + '%', width: titleMeter.zw + '%' }"></span>
                    <span class="seo-meter__fill" :style="{ width: titleMeter.pct + '%' }"></span>
                    <span class="seo-meter__tick" :style="{ left: titleMeter.tick + '%' }"></span>
                </span>
                @error($titleModel) <p id="{{ $id }}-title-e" class="{{ $error }}" x-init="open = true">{{ $message }}</p> @enderror
            </div>

            <div>
                <div class="{{ $labelRow }}">
                    <label for="{{ $id }}-description" class="{{ $label }} text-text">{{ __('admin.seo.description_label') }}@if ($multiLocale && $labelChip !== null) <x-bs-admin::lang-chip :code="$locale" :x="$labelChip" />@endif</label>
                    <span id="{{ $id }}-description-c" class="seo-count" :data-b="descriptionMeter.band" data-b="empty">
                        @foreach ($bandIcons as $band => $icon)
                            <x-bs-admin::icon :name="$icon" x-show="descriptionMeter.band === '{{ $band }}'" x-cloak />
                        @endforeach
                        <span x-text="descriptionMeter.text"></span>
                    </span>
                </div>
                {{-- One line on Google: Enter adds no line break (a pasted one is removed on save). An
                     Enter that confirms a word being composed (Vietnamese, Japanese, Chinese input)
                     is left to the input method. --}}
                <textarea id="{{ $id }}-description" wire:model="{{ $descriptionModel }}" @readonly($readonly) rows="2" maxlength="{{ SeoFields::hardCap('seoDesc') }}" lang="{{ $locale }}"
                          placeholder="{{ __('admin.seo.description_placeholder') }}" aria-describedby="{{ $id }}-description-c @error($descriptionModel) {{ $id }}-description-e @enderror" @error($descriptionModel) aria-invalid="true" @enderror
                          x-on:keydown.enter="if (! $event.isComposing && $event.keyCode !== 229) $event.preventDefault()" class="field {{ $field }} resize-y py-2.5"></textarea>
                <span class="seo-meter" :data-b="descriptionMeter.band" aria-hidden="true">
                    <span class="seo-meter__zone" :style="{ left: descriptionMeter.lo + '%', width: descriptionMeter.zw + '%' }"></span>
                    <span class="seo-meter__fill" :style="{ width: descriptionMeter.pct + '%' }"></span>
                    <span class="seo-meter__tick" :style="{ left: descriptionMeter.tick + '%' }"></span>
                </span>
                @error($descriptionModel) <p id="{{ $id }}-description-e" class="{{ $error }}" x-init="open = true">{{ $message }}</p> @enderror
            </div>

            <x-bs-admin::seo-preview :address="$address['base']" :locale="$locale" :share="$share" />
        </div>
    </section>
    @endif
</div>
