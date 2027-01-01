{{--
    Lead-capture form block (Forms\Components\FormComponent). SSR Blade; the only client JS is the
    Cloudflare Turnstile widget, ONLY when a site_key is configured (prod) — so dev/test render no
    third-party JS — and sf-turnstile.js fetches Cloudflare's script only once the visitor starts on
    the form (a send before the check answers waits for it). The widget appears only when the visitor has to act
    (data-appearance="interaction-only"): a check that passes on its own leaves no empty box above
    the button. Anti-spam: hidden honeypot (off-screen, a11y-hidden) + Turnstile + server-side rate-limit. POSTs same-origin to /forms/{key} (form-action 'self').
    Optional: a `description` line under the heading, and a `map_embed` (host-checked against
    cms.map_hosts like the contact block) that puts the form in a card beside the map (loaded when the
    visitor presses its button, partials.sf-map-load), or `map_source: branches`,
    which puts the site's branches there instead (partials.branch-map; one map per page is enough).

    One script of its own (sf-lead-form.js, a few hundred bytes): a send made while the device is offline stays on
    the page, keeps what was typed and shows the hidden offline line with its «Gửi lại»; without the script the
    form sends as before.

    A file field is the browser's own file box; sf-lead-files.js (fetched by sf-lead-form.js only for a form that has
    one) lays that box, unseen, over a drop frame, lists the chosen files and refuses a wrong one before the send. In a
    form that requires a CV it also shows the main button off while the CV or the consent tick is missing.

    A send that goes out shows «Đang gửi…» on the main button and puts the «Chưa gửi được» banner away (sf-lead-form.js).

    States, all server-side: a save that failed on the server gives the form back with a banner and its own
    «Thử lại», a submit button of this form; after a send the form gives way to a thank-you card with a link back to
    an empty form; after a failed send one alert sits above the button (tied to it when the button is
    what takes the focus), each bad field carries its own
    message, what was typed comes back, and the first bad field (else the button) takes the focus.
    Every id is prefixed with the form's own id, so two forms on a page never clash and only the
    form that was sent shows the outcome. Text and phone fields pair up two per row from sm; a field without a partner takes the full row.
    In the admin's preview of a page the form is drawn switched off: no address, a disabled button, no outcome.
--}}
@php
    $sfMap = \App\Modules\Shared\Support\SafeLink::href($props['map_embed'] ?? null, config('cms.map_hosts'));
    // `map_source: branches` draws the site's branches (chooser, card, buttons) in the map's place; a site
    // with no branch to show falls back to the map address above, so the card never loses its map.
    $sfBranches = is_array($branchMap ?? null) ? array_values($branchMap) : [];
    $sfCard = $sfBranches !== [] || $sfMap !== null;
    $sfFormKey = basename((string) $action);
    // The same form may sit twice on a page: only the first copy shows the send's outcome. Ids are
    // registered per request (nothing leaks between requests under Octane): the key reduced to
    // [a-z0-9_] (runs of anything else become one "_", so "__" and "-" never occur inside it), and
    // "--n" when that base is already taken by a copy or by another key reducing to the same text.
    // A form of the footer (`$sfSlot['place']`) is on every page and is drawn before the page's body: it counts
    // apart, its ids start with the place, and each of its copies shows its own outcome.
    $sfPlace = is_string($sfSlot['place'] ?? null) ? $sfSlot['place'] : '';
    $sfSeen = 'lead_form_seen.'.($sfPlace === '' ? '' : $sfPlace.':').$sfFormKey;
    $sfNth = (int) request()->attributes->get($sfSeen, 0);
    if ($sfFormKey !== '') {
        request()->attributes->set($sfSeen, $sfNth + 1);
    }
    $sfFrom = $sfPlace === '' ? '' : $sfPlace.($sfNth > 0 ? $sfNth + 1 : '');
    $sfName = \App\Modules\Forms\Components\FormComponent::sentName($sfFormKey, $sfFrom);
    $sfShows = $sfPlace !== '' || $sfNth === 0;
    $sfBase = ($sfPlace === '' ? '' : $sfPlace.'_').\App\Modules\Forms\Components\FormComponent::domId($sfFormKey);
    $sfTaken = (int) request()->attributes->get('lead_form_ids.'.$sfBase, 0);
    request()->attributes->set('lead_form_ids.'.$sfBase, $sfTaken + 1);
    $sfFormId = $sfBase.($sfTaken > 0 ? '--'.($sfTaken + 1) : '');
    // Field ids inside the form: "__" + the field key reduced the same way ("--n" on a clash), and the
    // error, hint, alert, choose-again, wrong-file and still-missing ids add "--error", "--hint", "--alert", "--lost",
    // "--wrong", "--need", which no reduced key can hold.
    $sfFieldIds = [];
    foreach ($fields as $sfField) {
        $sfF = trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($sfField['key'])), '_');
        $sfF = in_array($sfF, $sfFieldIds, true) ? $sfF.'--'.(count($sfFieldIds) + 1) : $sfF;
        $sfFieldIds[$sfField['key']] = $sfF;
    }
    $sfFid = fn (string $key): string => $sfFormId.'__'.($sfFieldIds[$key] ?? 'x');
    // A send's outcome (errors, typed values, thank-you) belongs to the form it came from only: the
    // server names the posted form in the flashed input (StoreLeadRequest), so nothing is guessed.
    // The admin's preview draws the form switched off: no address, a disabled button, no outcome.
    $sfPreview = ! empty($preview);
    $sfMine = ! $sfPreview && $sfShows && $sfFormKey !== '' && old('lead_form') === $sfName;
    $sfErr = $sfMine ? $errors : new \Illuminate\Support\MessageBag();
    // What was typed, back into a one-value box: text only. A crafted post can flash a list under any key; a list
    // is never a value to print (e() and strval() would fail on it), so it comes back as nothing.
    $sfOldAny = fn (string $name): mixed => $sfMine ? old($name) : null;
    $sfOld = function (string $name) use ($sfOldAny): ?string {
        $kept = $sfOldAny($name);

        return is_scalar($kept) ? (string) $kept : null;
    };
    // A field's message: its own, else one of its picks' («Chọn nhiều» checks each pick as key.n).
    $sfFieldErr = fn (string $key): string => $sfErr->first($key) ?: $sfErr->first($key.'.*');
    // A visitor who brings no session cookie has no session at all (StorefrontSession): nothing to read.
    $sfSession = request()->hasSession() ? request()->session() : null;
    $sfSent = ! $sfPreview && $sfShows && $sfSession?->get('form_success_key') === $sfName ? $sfSession?->get('form_success') : null;
    $sfFirstBad = null;
    foreach ($fields as $sfField) {
        if ($sfFieldErr($sfField['key']) !== '') {
            $sfFirstBad = $sfField['key'];
            break;
        }
    }
    $sfFailed = $sfMine && (bool) $sfSession?->get('form_send_failed');
    // The file fields that carried a file in the failed send (a browser keeps none): key => label.
    $sfLostKeys = $sfFailed ? (array) $sfSession?->get('form_files_lost', []) : [];
    $sfLost = [];
    foreach ($fields as $sfField) {
        if ($sfField['type'] === 'file' && in_array($sfField['key'], $sfLostKeys, true)) {
            $sfLost[$sfField['key']] = $sfField['label'];
        }
    }
    $sfAlert = $sfErr->first('form') ?: ($sfFirstBad !== null ? $sfFieldErr($sfFirstBad) : $sfErr->first());
    $sfKeys = array_column($fields, 'key');
    // The "phone or email" rule (StoreLeadRequest) is told once, under the later of the two fields.
    $sfOneOfHint = in_array('email', $sfKeys, true) && in_array('phone', $sfKeys, true)
        ? $sfKeys[max(array_search('email', $sfKeys, true), array_search('phone', $sfKeys, true))]
        : null;
    // When both fail on that rule, its message shows once (under the hint) and both fields point to it.
    $sfErrorAt = [];
    foreach ($sfKeys as $sfKey) {
        if ($sfFieldErr($sfKey) !== '') {
            $sfErrorAt[$sfKey] = $sfFid($sfKey).'--error';
        }
    }
    $sfQuiet = null;
    if ($sfOneOfHint !== null && isset($sfErrorAt['email'], $sfErrorAt['phone']) && $sfErr->first('email') === $sfErr->first('phone')) {
        $sfQuiet = $sfOneOfHint === 'email' ? 'phone' : 'email';
        $sfErrorAt[$sfQuiet] = $sfErrorAt[$sfOneOfHint];
    }
    $sfPolicy = in_array('consent', $sfKeys, true) && ! $sfSent
        ? app(\App\Modules\Storefront\Support\PrivacyPolicyLink::class)->url((string) ($locale ?? ''))
        : null;
    // Two short fields share a row; one with no short neighbour to pair with spans the row.
    $sfHalf = [];
    $sfPending = null;
    foreach ($fields as $sfIndex => $sfField) {
        if (in_array($sfField['type'], ['text', 'email', 'tel'], true)) {
            if ($sfPending === null) {
                $sfPending = $sfIndex;
            } else {
                $sfHalf[$sfPending] = $sfHalf[$sfIndex] = true;
                $sfPending = null;
            }
        } else {
            $sfPending = null;
        }
    }
    // A form with a file field sends its files with the lead (multipart); the others stay plain.
    $sfFiles = in_array('file', array_column($fields, 'type'), true);
    $sfCv = array_filter($fields, fn (array $field): bool => $field['type'] === 'file' && $field['file_kind'] === \App\Modules\Forms\Support\CvKeepingPeriod::KIND);
    $sfNeedsCv = ! $sfPreview && in_array(true, array_column($sfCv, 'is_required'), true);
    $sfMissed = $sfSent ? (int) $sfSession?->get('form_files_missed', 0) : 0;
    // «Đã nhận hồ sơ» heads the thank-you card of a form that requires a CV, unless the website wrote its own sentence
    // or a file did not come through.
    $sfSentTitle = $sfNeedsCv && $sfMissed === 0 && $sfSent === __('forms.submit_success') ? __('forms.success_title_cv') : __('forms.success_title');
    [$sfNoteBefore, $sfNoteAfter] = array_pad(explode('__MARK__', __('forms.required_note', ['mark' => '__MARK__']), 2), 2, '');
@endphp
@if (! empty($action))
@if ($sfCard)
    <section class="lead-form lead-form--map" id="{{ $sfFormId }}">
        <div class="lead-form__main">
@else
    <section class="lead-form" id="{{ $sfFormId }}">
@endif
        @if (! empty($heading))
            <h2 class="lead-form__heading"@if ($sfCard && $sfBranches === []) id="{{ $sfFormId }}--heading"@endif>{{ $heading }}</h2>
        @endif
@if (! empty($props['description']))
        <p class="lead-form__description">{{ $props['description'] }}</p>
@endif

        @if ($sfSent)
            <div class="lead-form__sent" role="status" tabindex="-1" autofocus>
                <span class="lead-form__sent-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 13l4 4L19 7"/></svg></span>
                <p class="lead-form__sent-title">{{ $sfSentTitle }}</p>
                <p class="lead-form__sent-text">{{ $sfSent }}</p>
                @if ($sfMissed > 0)
                    <p class="lead-form__sent-text">{{ trans_choice('forms.files_missed', $sfMissed, ['count' => $sfMissed]) }}</p>
                @endif
                <a class="lead-form__again" href="{{ request()->getPathInfo() }}#{{ $sfFormId }}">{{ __('forms.send_another') }}</a>
            </div>
        @else
        <form class="lead-form__form"@if (! $sfPreview) method="POST" action="{{ $action }}"@if ($sfFiles) enctype="multipart/form-data"@endif
@endif novalidate>
            @if ($sfFailed)
                @php
                    [$sfCallBefore, $sfCallAfter] = array_pad(explode('__PHONE__', __('forms.send_failed_call', ['phone' => '__PHONE__']), 2), 2, '');
                @endphp
                <div class="lead-form__fail lead-form__wide" id="{{ $sfFormId }}--failed" role="alert">
                    <p class="lead-form__fail-title"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16.5v.5"/></svg>{{ __('forms.send_failed_heading') }}</p>
                    <p>@if (! empty($callLine)){{ $sfCallBefore }}<a href="{{ $callLine['href'] }}">{{ $callLine['label'] }}</a>{{ $sfCallAfter }}@else{{ __('forms.send_failed_wait') }}@endif</p>
@if ($sfLost !== [])
                    <p class="lead-form__fail-files"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 11l-8.6 8.6a5.5 5.5 0 0 1-7.8-7.8l8.9-8.9a3.7 3.7 0 0 1 5.2 5.2l-8.9 8.9a1.8 1.8 0 0 1-2.6-2.6L15 6.6"/></svg><span>{{ __('forms.send_failed_files', ['field' => implode(__('forms.send_failed_files_join'), $sfLost)]) }}</span></p>
@endif
                    <button type="submit" class="lead-form__fail-retry" aria-describedby="{{ $sfFormId }}--failed" autofocus><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 12a8 8 0 1 1-2.5-5.8M20 3v5h-5"/></svg>{{ __('forms.send_failed_retry') }}</button>
                </div>
            @endif
            {{-- The language the visitor is reading, so errors and the thank-you come back in it
                 (the POST URL carries no locale prefix). The server accepts only a public locale. --}}
            <input type="hidden" name="locale" value="{{ $locale ?? '' }}">
@if ($sfFrom !== '')
            <input type="hidden" name="{{ \App\Modules\Forms\Components\FormComponent::FROM_FIELD }}" value="{{ $sfFrom }}">
@endif
            {{-- Names this form, so a failed send comes back to it and not to another form on the page. --}}
            {{-- Honeypot: a real field name bots tend to fill, hidden from humans + the a11y tree.
                 A non-empty value flags the submission as spam server-side (SubmitForm). --}}
            <div aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden">
                <label>Website
                    <input type="text" name="company_website" tabindex="-1" autocomplete="off" value="">
                </label>
            </div>

            @foreach ($fields as $sfIndex => $field)
                @php
                    $sfId = $sfFid($field['key']);
                    $sfBad = isset($sfErrorAt[$field['key']]);
                    $sfHint = $sfOneOfHint === $field['key'];
                    $sfDescribed = trim(($sfHint ? $sfId.'--hint ' : '').($sfErrorAt[$field['key']] ?? ''));
                @endphp
                @if ($field['type'] === 'checkbox')
                    {{-- The box precedes its sentence and the whole label is clickable (large tap target). --}}
                    <div class="lead-form__field lead-form__field--checkbox">
                        <label class="lead-form__check" for="{{ $sfId }}">
                            <input id="{{ $sfId }}" type="checkbox" name="{{ $field['key'] }}" value="1"
                                   @checked($sfOld($field['key'])) @if ($field['is_required']) required @endif
                                   @if ($sfBad) aria-invalid="true" aria-describedby="{{ $sfDescribed }}" @endif
                                   @if ($sfFirstBad === $field['key']) autofocus @endif>
                            <span>{{ $field['label'] }}@if ($field['key'] === 'consent' && $sfPolicy !== null) <a class="lead-form__policy" href="{{ $sfPolicy }}" target="_blank" rel="noopener">{{ __('forms.privacy_link') }}<span class="sr-only"> {{ __('forms.opens_in_new_tab') }}</span></a>@endif @if ($field['is_required'])<span class="lead-form__required" aria-hidden="true">*</span>@endif</span>
                        </label>
                        @if ($sfBad)
                            <p class="lead-form__field-error" id="{{ $sfId }}--error">{{ $sfErr->first($field['key']) }}</p>
                        @endif
                    </div>
                    @continue
                @endif
@if ($field['type'] === 'radio' || $field['type'] === 'checkboxes')
                    {{-- Written at the margin: a false branch prints nothing, not even the line's indent.
                         «Chọn một» / «Chọn nhiều»: the field's label is the group's legend, each choice a row
                         like the consent box (the whole row is clickable). A choice is sent by its stable
                         value, read by its label. Every round box of a required group carries `required`
                         (one pick answers them all); tick boxes never do, one by one (the server asks for a
                         pick), so the legend says «required» in words for a screen reader. --}}
                    @php
                        $sfPicked = $sfOldAny($field['key']);
                        $sfPicked = array_map('strval', array_filter(is_array($sfPicked) ? $sfPicked : [$sfPicked], 'is_scalar'));
                        $sfMany = $field['type'] === 'checkboxes';
                        $sfN = 0;
                    @endphp
                    <fieldset class="lead-form__field lead-form__field--choices" id="{{ $sfId }}"@if ($sfBad) aria-describedby="{{ $sfDescribed }}"@endif>
                        <legend>
                            {{ $field['label'] }}@if ($field['is_required']) <span class="lead-form__required" aria-hidden="true">*</span><span class="sr-only"> {{ __('forms.required_sr') }}</span>@endif
                        </legend>
                        @foreach ($field['choices'] as $sfValue => $sfText)
                            @php $sfN++; @endphp
                            <label class="lead-form__check" for="{{ $sfId }}--o{{ $sfN }}">
                                <input id="{{ $sfId }}--o{{ $sfN }}" type="{{ $sfMany ? 'checkbox' : 'radio' }}" name="{{ $field['key'] }}{{ $sfMany ? '[]' : '' }}" value="{{ $sfValue }}"
                                       @checked(in_array((string) $sfValue, $sfPicked, true)) @if (! $sfMany && $field['is_required']) required @endif
                                       @if ($sfBad) aria-invalid="true" @endif
                                       @if ($sfFirstBad === $field['key'] && $sfN === 1) autofocus @endif>
                                <span>{{ $sfText }}</span>
                            </label>
                        @endforeach
                        @if ($sfBad)
                            <p class="lead-form__field-error" id="{{ $sfId }}--error">{{ $sfFieldErr($field['key']) }}</p>
                        @endif
                    </fieldset>
                    @continue
@endif
                @php
                    // A number takes a decimal point on a phone's keypad; a day is the browser's own date box.
                    // A number is a text box with a decimal keypad, not type=number: a browser sends "" for what it cannot
                    // read ("1e"), and this form has no script, so what was typed would be lost without a word.
                    $inputType = in_array($field['type'], ['email', 'tel', 'text', 'date'], true) ? $field['type'] : 'text';
                    $sfAuto = match (true) {
                        $inputType === 'email' => 'email',
                        $inputType === 'tel' => 'tel',
                        $field['key'] === 'name' => 'name',
                        default => null,
                    };
                @endphp
                <div class="lead-form__field{{ isset($sfHalf[$sfIndex]) ? ' lead-form__field--half' : '' }}">
                    <label for="{{ $sfId }}">
                        {{ $field['label'] }}@if ($field['is_required']) <span class="lead-form__required" aria-hidden="true">*</span>@endif
                    </label>
                    @if ($field['type'] === 'textarea')
                        <textarea id="{{ $sfId }}" name="{{ $field['key'] }}" rows="4"
                                  @if ($field['is_required']) required @endif
@if (($field['placeholder'] ?? '') !== '') placeholder="{{ $field['placeholder'] }}" @endif
                                  @if ($sfBad) aria-invalid="true" @endif
                                  @if ($sfDescribed !== '') aria-describedby="{{ $sfDescribed }}" @endif
                                  @if ($sfFirstBad === $field['key']) autofocus @endif>{{ $sfOld($field['key']) }}</textarea>
                    @elseif ($field['type'] === 'file')
                        {{-- The browser's own file box, which works as it is without the script. It offers only the
                             kind's files (`accept`); the server checks each file again and keeps or refuses it. The
                             hint says which files and how many, and is always read with the box. The script
                             (sf-lead-files.js) shows the frame, then the chosen files, under the box; both labels
                             name the box too, so what is seen is what a voice command can say. The admin's preview
                             runs no script: it draws the frame, with the box switched off like the button. --}}
                        @php
                            $sfLimits = ['types' => strtoupper(str_replace(['.', ','], ['', ', '], $field['accept'])), 'mb' => $field['max_bytes'] / (1024 * 1024)];
                            $sfIsCv = isset($sfCv[$sfIndex]);
                        @endphp
                        <div class="lead-form__pick{{ $sfPreview ? ' lead-form__pick--on' : '' }}"@if ($sfIsCv) data-cv @endif data-max="{{ $field['max_files'] }}" data-bytes="{{ $field['max_bytes'] }}"
                             data-wrong="{{ __($sfIsCv ? 'forms.file_wrong_cv' : 'forms.file_wrong', $sfLimits) }}"
                             data-big="{{ __('forms.file_big', $sfLimits) }}" data-empty="{{ __('forms.file_empty') }}"
                             data-many="{{ trans_choice('forms.file_many', $field['max_files'], ['count' => $field['max_files']]) }}">
                        <input id="{{ $sfId }}" type="file" name="{{ $field['key'] }}[]" accept="{{ $field['accept'] }}"
                               @if (($field['max_files'] ?? 1) > 1) multiple @endif
                               @if ($field['is_required']) required @endif
                               @if ($sfBad) aria-invalid="true" @endif
@if ($sfPreview) disabled @endif
                               aria-describedby="{{ trim($sfId.'--files '.$sfDescribed).(isset($sfLost[$field['key']]) ? ' '.$sfId.'--lost' : '') }}"
                               @if ($sfFirstBad === $field['key']) autofocus @endif>
                            <label class="lead-form__drop" for="{{ $sfId }}"@if (! $sfPreview) hidden @endif><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M7 18a4.5 4.5 0 0 1-.6-8.96 6 6 0 0 1 11.6 1.5A3.8 3.8 0 0 1 17.5 18M12 20v-8M8.8 14.8 12 11.6l3.2 3.2"/></svg><span><strong>{{ __($sfIsCv ? 'forms.file_pick_cv' : 'forms.file_pick') }}</strong> {{ __('forms.file_or_drop') }}</span></label>
                            <div class="lead-form__chosen" hidden>
                                <ul class="lead-form__rows" role="list"></ul>
                                <label class="lead-form__swap" for="{{ $sfId }}">{{ __('forms.file_change') }}</label>
                            </div>
                            <template><li class="lead-form__row"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8zM14 3v5h5M9 13h6M9 17h4"/></svg><span class="lead-form__row-text"><span class="lead-form__row-name"></span><small></small></span></li></template>
                        </div>
                        <p class="lead-form__field-error lead-form__field-error--wrong" id="{{ $sfId }}--wrong" hidden><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16.5v.5"/></svg><span></span></p>
                        <p class="lead-form__hint" id="{{ $sfId }}--files">{{ $field['file_hint'] }}</p>
@if (isset($sfLost[$field['key']]))
                        <p class="lead-form__field-error lead-form__field-error--lost" id="{{ $sfId }}--lost"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16.5v.5"/></svg><span>{{ __('forms.file_choose_again') }}</span></p>
@endif
                        @if (($field['keep_months'] ?? null) !== null)
                            <input type="hidden" name="{{ \App\Modules\Forms\Support\CvKeepingPeriod::POSTED }}[{{ $field['key'] }}]" value="{{ $field['keep_months'] }}">
                        @endif
                    @elseif ($field['type'] === 'select')
                        {{-- The empty pick comes first: it is the answer an optional select leaves, and what a
                             required one asks to change. It reads the field's own example, else the general one.
                             A choice is sent by its stable value, read by its label. --}}
                        <select id="{{ $sfId }}" name="{{ $field['key'] }}" @if ($field['is_required']) required @endif
                                @if ($sfBad) aria-invalid="true" @endif
                                @if ($sfDescribed !== '') aria-describedby="{{ $sfDescribed }}" @endif
                                @if ($sfFirstBad === $field['key']) autofocus @endif>
                            <option value="">{{ ($field['placeholder'] ?? '') !== '' ? $field['placeholder'] : __('forms.select_placeholder') }}</option>
                            @foreach ($field['choices'] as $sfValue => $sfText)
                                <option value="{{ $sfValue }}" @selected($sfOld($field['key']) === (string) $sfValue)>{{ $sfText }}</option>
                            @endforeach
                        </select>
                    @else
                        <input id="{{ $sfId }}" type="{{ $inputType }}"@if ($field['type'] === 'number') inputmode="decimal"@endif name="{{ $field['key'] }}"
                               value="{{ $sfOld($field['key']) }}" @if ($field['is_required']) required @endif
                               @if ($sfAuto !== null) autocomplete="{{ $sfAuto }}" @endif
@if (($field['placeholder'] ?? '') !== '') placeholder="{{ $field['placeholder'] }}" @endif
                               @if ($sfBad) aria-invalid="true" @endif
                               @if ($sfDescribed !== '') aria-describedby="{{ $sfDescribed }}" @endif
                               @if ($sfFirstBad === $field['key']) autofocus @endif>
                    @endif
                    @if ($sfHint)
                        <p class="lead-form__hint" id="{{ $sfId }}--hint">{{ __('forms.hint_contact_one_of') }}</p>
                    @endif
                    @if ($sfBad && $sfQuiet !== $field['key'])
                        <p class="lead-form__field-error" id="{{ $sfId }}--error">{{ $sfErr->first($field['key']) }}</p>
                    @endif
                </div>
            @endforeach

            @if ($sfAlert !== '')
                {{-- The one summary of a failed send; it leads to the first field to fix. --}}
                <p class="lead-form__alert" id="{{ $sfFormId }}--alert" role="alert">@if ($sfFirstBad !== null)<a href="#{{ $sfFid($sfFirstBad) }}">{{ $sfAlert }}</a>@else{{ $sfAlert }}@endif</p>
            @endif

            @if (! empty($turnstileSiteKey))
                <div class="cf-turnstile lead-form__wide" data-sitekey="{{ $turnstileSiteKey }}" data-appearance="interaction-only"></div>
                {{-- Fetches Cloudflare's script only when the visitor starts on the form. --}}
                @vite(['resources/js/sf-turnstile.js'])
            @endif

            <div class="lead-form__actions">
                <button type="submit" class="lead-form__submit" @if ($sfPreview)disabled @elseif ($sfAlert !== '' && $sfFirstBad === null) aria-describedby="{{ $sfFormId }}--alert" autofocus @endif>{{ __('forms.submit_button') }}</button>
@if ($sfNeedsCv)
                {{-- What the main button still waits for; sf-lead-files.js writes it, and has it read out after a press. --}}
                <p class="lead-form__need" id="{{ $sfFormId }}--need" data-both="{{ __('forms.need_cv_consent') }}" data-cv="{{ __('forms.need_cv') }}" data-consent="{{ __('forms.need_consent') }}"></p>
@endif
                <p class="lead-form__note">{{ $sfNoteBefore }}<span class="lead-form__required">*</span>{{ $sfNoteAfter }}</p>
            </div>
            @if (! $sfPreview)
                {{-- Shown by sf-lead-form.js when the device is offline at the send: the page stays, with what was
                     typed, and «Gửi lại» sends again. After the main button, so it is never the one Enter presses (that is the form's first submit button: the banner's «Thử lại» while it shows, else the main one). The
                     script makes it an alert as it shows it, so the page's one alert stays the failed send's. --}}
                <div class="lead-form__alert" id="{{ $sfFormId }}--offline" hidden>
                    <p>{{ __('forms.offline') }}</p>
                    <button type="submit" class="lead-form__retry">{{ __('forms.retry') }}</button>
                </div>
                {{-- Read out by a screen reader when a send goes out; sf-lead-form.js writes it. --}}
                <p class="lead-form__live sr-only" aria-live="polite" data-sending="{{ __('forms.sending') }}"></p>
                @vite(['resources/js/sf-lead-form.js'])
            @endif
        </form>
        @endif
@if ($sfCard)
        </div>
@if ($sfBranches !== [])
        @include('theme::partials.branch-map', ['places' => $sfBranches, 'callLink' => $callLink ?? null, 'uid' => $sfFormId.'-map'])
@else
        @include('theme::partials.sf-map-load', ['src' => $sfMap, 'title' => __('storefront.map'), 'box' => 'lead-form__map', 'focus' => empty($heading) ? null : $sfFormId.'--heading'])
@endif
@endif
    </section>
@endif
