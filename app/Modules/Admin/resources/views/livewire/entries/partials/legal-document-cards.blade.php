{{-- «Thông tin văn bản» and «Tệp văn bản» (board 07), right under the title card, for a post filed under the «Văn bản»
     section (Editor::legalCard, EditsLegalDocument). The boxes go with the next save; leaving one asks the server for
     its sentence (a day after today, a number another document has). What is missing is marked after the member asked to
     publish. The files are the library's: the shared picker adds and replaces them. The post's «Chuyên mục»
     card is not drawn beside these, so whatever is refused about its categories is said under «Loại văn bản». --}}
@php
    $hint = 'm-0 text-caption text-text-muted [overflow-wrap:anywhere]';
    $box = 'flex min-w-0 flex-col gap-1.5';
    $lack = static fn (string $part): bool => in_array($part, $legalCard['missing'], true);
    $says = static fn (string ...$ids): string => implode(' ', array_filter($ids));
    $star = '<b class="text-danger-text" aria-hidden="true"> *</b>';
    $numberError = $legalClash === null ? $errors->first('legalNumber') : '';
    $readOnly = $legalCard['read'];
    $fieldNote = $legalCard['why'] !== null ? 'entry-legal-ro' : '';
    $typeError = $errors->first('categoryId') ?: ($errors->first('categoryIds') ?: $errors->first('categoryIds.*'));
@endphp
<section class="{{ $card }} flex flex-col gap-3 px-5 py-4" aria-labelledby="entry-legal-h" data-legal-facts>
    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
        <h2 id="entry-legal-h" tabindex="-1" class="{{ $cardTitle }}">{{ __('legal_documents.ed.facts') }}</h2>
        <span class="{{ $hint }}">{{ __('legal_documents.ed.required') }}</span>
    </div>
    @if ($legalCard['why'] !== null)
        <p id="entry-legal-ro" class="{{ $hint }}">{{ $legalCard['why'] }}</p>
    @endif
    @include('admin::livewire.entries.partials.document-newer', ['docCard' => $legalCard])

    <div class="grid grid-cols-1 gap-x-4 gap-y-3.5 @2xl:grid-cols-2">
        <div class="{{ $box }}">
            <label for="entry-legal-type" class="{{ $label }}"><span>{{ __('legal_documents.ed.type') }}{!! $star !!}</span></label>
            <select id="entry-legal-type" wire:key="legal-type-{{ $legalCard['type'] }}" x-on:change="$el.value = await $wire.setLegalType($el.value)" aria-required="true" @disabled($legalCard['typeRead'])
                    @if ($lack('type') || $typeError !== '') aria-invalid="true" @endif
                    aria-describedby="{{ $says('entry-legal-type-h', $lack('type') ? 'entry-legal-miss' : '', $typeError !== '' ? 'entry-legal-type-e' : '') }}" class="field {{ $fieldLook }}">
                <option value="" @selected($legalCard['type'] === '')>{{ __('legal_documents.ed.type_none') }}</option>
                @foreach ($legalCard['types'] as $kind)
                    <option value="{{ $kind['ulid'] }}" @selected($kind['ulid'] === $legalCard['type'])>{{ $kind['label'] }}</option>
                @endforeach
            </select>
            @if ($typeError !== '') <x-bs-admin::field-error id="entry-legal-type-e">{{ $typeError }}</x-bs-admin::field-error> @endif
            <p id="entry-legal-type-h" class="{{ $hint }}">{{ __('legal_documents.ed.type_hint') }}</p>
        </div>

        <div class="{{ $box }}">
            <label for="entry-legal-number" class="{{ $label }}"><span>{{ __('legal_documents.ed.number') }}{!! $star !!}</span></label>
            <input type="text" id="entry-legal-number" wire:model="legalNumber" x-on:change="$wire.checkLegal()" maxlength="100" autocomplete="off" spellcheck="false"
                   placeholder="{{ __('legal_documents.ed.number_ph') }}" aria-required="true" @readonly($readOnly)
                   @if ($lack('number') || $legalClash !== null || $numberError !== '') aria-invalid="true" @endif
                   aria-describedby="{{ $says('entry-legal-number-h', $fieldNote, $lack('number') ? 'entry-legal-miss' : '', $legalClash !== null ? 'entry-legal-dup' : '', $numberError !== '' ? 'entry-legal-number-e' : '') }}"
                   class="field {{ $fieldLook }} font-mono">
            @if ($numberError !== '') <x-bs-admin::field-error id="entry-legal-number-e">{{ $numberError }}</x-bs-admin::field-error> @endif
            <p id="entry-legal-number-h" class="{{ $hint }}">{{ __('legal_documents.ed.number_hint') }}</p>
        </div>

        <div class="{{ $box }}">
            <label for="entry-legal-issued" class="{{ $label }}"><span>{{ __('legal_documents.ed.issued') }}{!! $star !!}</span></label>
            <input type="date" id="entry-legal-issued" wire:model="legalIssued" x-on:change="$wire.checkLegal()" max="{{ $legalCard['today'] }}" aria-required="true" @readonly($readOnly)
                   @if ($lack('issued_on') || $errors->has('legalIssued')) aria-invalid="true" @endif
                   aria-describedby="{{ $says($fieldNote, $lack('issued_on') ? 'entry-legal-miss' : '', $errors->has('legalIssued') ? 'entry-legal-issued-e' : '') }}" class="field {{ $fieldLook }}">
            @error('legalIssued') <x-bs-admin::field-error id="entry-legal-issued-e">{{ $message }}</x-bs-admin::field-error> @enderror
        </div>

        <div class="{{ $box }}">
            <label for="entry-legal-effective" class="{{ $label }}">{{ __('legal_documents.ed.effective') }}</label>
            <input type="date" id="entry-legal-effective" wire:model="legalEffective" x-on:change="$wire.checkLegal()" @readonly($readOnly)
                   @error('legalEffective') aria-invalid="true" @enderror
                   aria-describedby="{{ $says('entry-legal-effective-h', $fieldNote, $errors->has('legalEffective') ? 'entry-legal-effective-e' : '') }}" class="field {{ $fieldLook }}">
            @error('legalEffective') <x-bs-admin::field-error id="entry-legal-effective-e">{{ $message }}</x-bs-admin::field-error> @enderror
            <p id="entry-legal-effective-h" class="{{ $hint }}">{{ $legalCard['effHint'] }}</p>
        </div>

        <div class="{{ $box }} @2xl:col-span-2" x-data="{ names: [] }">
            <label for="entry-legal-issuer" class="{{ $label }}"><span>{{ __('legal_documents.ed.issuer') }}{!! $star !!}</span></label>
            <input type="text" id="entry-legal-issuer" wire:model="legalIssuer" x-on:change="$wire.checkLegal()" maxlength="255" autocomplete="off" list="entry-legal-issuers"
                   @unless ($readOnly) x-on:focus.once="names = await $wire.legalIssuerNames()" @endunless
                   placeholder="{{ __('legal_documents.ed.issuer_ph') }}" aria-required="true" @readonly($readOnly)
                   @if ($lack('issuer') || $errors->has('legalIssuer')) aria-invalid="true" @endif
                   aria-describedby="{{ $says('entry-legal-issuer-h', $fieldNote, $lack('issuer') ? 'entry-legal-miss' : '', $errors->has('legalIssuer') ? 'entry-legal-issuer-e' : '') }}" class="field {{ $fieldLook }}">
            <datalist id="entry-legal-issuers" wire:ignore><template x-for="name in names" :key="name"><option :value="name"></option></template></datalist>
            @error('legalIssuer') <x-bs-admin::field-error id="entry-legal-issuer-e">{{ $message }}</x-bs-admin::field-error> @enderror
            <p id="entry-legal-issuer-h" class="{{ $hint }}">{{ __('legal_documents.ed.issuer_hint') }}</p>
        </div>

        <div class="{{ $box }}">
            <label for="entry-legal-validity" class="{{ $label }}">{{ __('legal_documents.ed.validity') }}</label>
            <select id="entry-legal-validity" wire:model="legalValidity" x-on:change="$wire.checkLegal()" @disabled($readOnly)
                    @error('legalValidity') aria-invalid="true" @enderror
                    aria-describedby="{{ $says('entry-legal-validity-h', $fieldNote, $errors->has('legalValidity') ? 'entry-legal-validity-e' : '') }}" class="field {{ $fieldLook }}">
                @foreach (\App\Modules\Cms\Enums\LegalDocumentValidity::cases() as $case)
                    <option value="{{ $case->value }}">{{ __('legal_documents.validity.'.$case->value) }}</option>
                @endforeach
            </select>
            @error('legalValidity') <x-bs-admin::field-error id="entry-legal-validity-e">{{ $message }}</x-bs-admin::field-error> @enderror
            <p id="entry-legal-validity-h" class="{{ $hint }}">{{ $legalCard['validityHint'] }}</p>
        </div>
    </div>

    @if ($legalClash !== null)
        <x-bs-admin::alert color="danger" icon="ri-error-warning" id="entry-legal-dup">
            <div class="flex flex-wrap items-center gap-2">
                <span class="min-w-0 flex-1 basis-60 [overflow-wrap:anywhere]">{{ $legalClash['text'] }}</span>
                @if ($legalClash['url'] !== null)
                    <x-bs-admin::button variant="outline" color="neutral" size="sm" :href="$legalClash['url']">{{ __($legalClash['trash'] ? 'legal_documents.ed.open_trash' : 'legal_documents.ed.open_other') }}</x-bs-admin::button>
                @endif
            </div>
        </x-bs-admin::alert>
    @endif
    @if ($legalCard['missing'] !== [])
        <x-bs-admin::alert color="danger" icon="ri-error-warning" id="entry-legal-miss">{{ $legalCard['missingText'] }}</x-bs-admin::alert>
    @endif
    @if ($legalCard['warn'] !== null)
        <x-bs-admin::alert color="warning" icon="ri-information" role="status">{{ $legalCard['warn'] }}</x-bs-admin::alert>
    @endif
</section>

@include('admin::livewire.entries.partials.document-files', ['docCard' => $legalCard, 'one' => false])
