@php
    use App\Modules\Admin\Support\Ai\AiSeoRun;
    use App\Modules\Shared\Ai\Writing\{PostAudience, PostExtra, PostKind, PostLength, PostTone, StyleRule};

    $sm = 'size-(--icon-sm) shrink-0';
    $say = fn (string $key): string => (string) __('entries.write_ai.'.$key);
    $words = fn (PostLength $length): string => (string) __('entries.write_ai.about_words', ['n' => AiSeoRun::number($kind->words($length))]);
    $chips = [
        'kind' => ['ri-article', $say('chip_kind'), [...array_map(fn (PostKind $case): array => [$case->value, $say('kind_'.$case->value), $say('kind_'.$case->value.'_hint')], PostKind::cases()), ['seo', $say('kind_seo'), $say('kind_seo_hint')]]],
        'audience' => ['ri-group', $say('chip_audience'), array_map(fn (PostAudience $case): array => [$case->value, $say('audience_'.$case->value), $say('audience_'.$case->value.'_hint')], PostAudience::cases())],
        'tone' => ['ri-mic-line', $say('chip_tone'), array_map(fn (PostTone $case): array => [$case->value, $say('tone_'.$case->value), $say('tone_'.$case->value.'_hint')], PostTone::cases())],
        'length' => ['ri-text-wrap', $say('chip_length'), array_map(fn (PostLength $case): array => [$case->value, $words($case), $say('length_'.$kind->value.'_'.$case->value)], PostLength::cases())],
    ];
    // the suggestion for Google reads the text of the post and nothing of the brief: only its kind is left to choose
    $chips = $seoOnly ? ['kind' => $chips['kind']] : $chips;
    $chosen = $seoOnly ? ['kind' => 'seo'] : $form;
    $extraIcons = ['tldr' => 'ri-flashlight', 'def' => 'ri-chat-check', 'tbl' => 'ri-table-2', 'chk' => 'ri-list-check', 'faq' => 'ri-question-answer', 'take' => 'ri-bookmark-line', 'src' => 'ri-verified-badge-line', 'cta' => 'ri-cursor'];
    $ruleIcons = ['cliche' => 'ri-scissors-cut-line', 'hype' => 'ri-volume-down-line', 'data' => 'ri-file-list-3', 'short' => 'ri-text-spacing', 'ans' => 'ri-paragraph', 'we' => 'ri-user-voice-line'];
    // some kinds of post have a name of their own for a part
    $partName = fn (PostExtra $extra): string => (string) (\Illuminate\Support\Facades\Lang::has($own = 'entries.write_ai.extra_'.$kind->value.'_'.$extra->value) ? __($own) : $say('extra_'.$extra->value));
    $offered = array_filter(PostExtra::cases(), $kind->offers(...));
    $bad = fn (string ...$fields): string => in_array($problem['field'] ?? '', $fields, true) ? $problem['text'] : '';
    $pill = fn (bool $on): string => 'hit-area inline-flex min-h-control-row items-center gap-1.5 rounded-full border px-2.5 text-caption font-medium '.($on ? 'border-primary-text bg-primary-soft text-primary-text' : 'border-dashed border-border-input bg-surface text-text-muted hover:text-text');
@endphp
@if (! $seoOnly)
<div class="flex flex-col gap-1.5">
    <div class="flex flex-wrap items-center gap-2">
        <label for="aw-topic" class="text-small font-semibold text-text-strong">{{ __('entries.write_ai.topic') }}</label>
        @if ($fromTitle)<span class="inline-flex items-center gap-1 rounded-full bg-info-soft px-2 text-caption font-semibold text-info-text"><x-bs-admin::icon name="ri-magic" :class="$sm" />{{ __('entries.write_ai.from_title') }}</span>@endif
    </div>
    <x-bs-admin::textarea id="aw-topic" rows="2" wire:model="form.topic" :placeholder="__('entries.write_ai.topic_ph')" :aria-describedby="$bad('topic') !== '' ? 'aw-topic-bad aw-topic-help' : 'aw-topic-help'" :aria-invalid="$bad('topic') !== '' ? 'true' : null" />
    @if ($bad('topic') !== '')<x-bs-admin::field-error id="aw-topic-bad">{{ $bad('topic') }}</x-bs-admin::field-error>@endif
    <span id="aw-topic-help" class="text-caption text-text-muted">{{ __('entries.write_ai.topic_help') }}</span>
</div>
@endif

<div class="flex flex-wrap gap-1.5">
    @foreach ($chips as $field => [$icon, $label, $options])
        @php($now = collect($options)->firstWhere(0, $chosen[$field]) ?? $options[0])
        <x-bs-admin::dropdown wire:key="aw-chip-{{ $field }}" x-on:keydown.escape.capture="if (open) { open = false; $event.stopPropagation(); $el.querySelector('button').focus() }">
            <x-slot:trigger>
                <x-bs-admin::button variant="outline" color="neutral" size="sm" data-aw-chip="{{ $field }}" aria-expanded="false" x-bind:aria-expanded="open ? 'true' : 'false'" :title="__('entries.write_ai.chip_'.$field.'_tip')">
                    <x-bs-admin::icon :name="$icon" :class="$sm.' text-text-muted'" /><span><span class="text-text-muted">{{ $label }}</span> <b class="font-semibold text-text-strong">{{ $now[1] }}</b></span><x-bs-admin::icon name="ri-arrow-down-s" :class="$sm.' text-text-muted'" />
                </x-bs-admin::button>
            </x-slot:trigger>
            @foreach ($options as [$value, $name, $hint])
                <button type="button" wire:click="choose('{{ $field }}', '{{ $value }}')" x-on:click="open = false; $root.querySelector('button').focus()" aria-pressed="{{ $value === $chosen[$field] ? 'true' : 'false' }}"
                        class="w-64 max-w-[calc(100vw-3rem)] gap-2 px-3 py-1.5 text-start hover:bg-surface-hover">
                    <span class="flex min-w-0 flex-1 flex-col"><span class="text-small font-medium text-text-strong">{{ $name }}</span>@if ($hint !== '')<span class="text-caption text-text-muted">{{ $hint }}</span>@endif</span>
                    @if ($value === $chosen[$field])<x-bs-admin::icon name="ri-check" :class="$sm.' text-primary-text'" />@endif
                </button>
            @endforeach
        </x-bs-admin::dropdown>
    @endforeach
    @if ($brand !== null)
        <span title="{{ __('entries.write_ai.brand_tip') }}" class="inline-flex min-h-control-row max-w-full items-center gap-1.5 rounded border border-dashed border-border-input bg-surface-muted px-2.5 text-caption text-text-muted"><x-bs-admin::icon name="ri-store-2" :class="$sm" /><span class="truncate">{{ $brand }}</span></span>
    @endif
    <span title="{{ __('entries.write_ai.language_tip') }}" class="inline-flex min-h-control-row items-center gap-1.5 rounded border border-dashed border-border-input bg-surface-muted px-2.5 text-caption text-text-muted"><x-bs-admin::icon name="ri-translate-2" :class="$sm" />{{ $languageName }}</span>
</div>

@if ($seoOnly)
    <div data-aw-seo-only class="flex items-start gap-2 rounded-lg border border-border bg-surface-muted px-3 py-2.5 text-caption text-text-muted">
        <x-bs-admin::icon name="ri-information" :class="$sm.' mt-0.5'" />
        <span class="flex min-w-0 flex-col gap-0.5"><span>{{ $say('seo_only') }}</span><span>{{ __('entries.seo_ai.intro') }}</span></span>
    </div>
@else
<section class="overflow-hidden rounded-lg border border-border" aria-labelledby="aw-parts">
    <div class="flex flex-wrap items-center gap-2 border-b border-border bg-surface-muted px-3 py-2">
        <x-bs-admin::icon name="ri-robot-2" class="size-(--icon-md) shrink-0 text-primary-text" />
        <h3 id="aw-parts" class="m-0 text-small font-semibold text-text-strong">{{ __('entries.write_ai.parts') }}</h3>
        <span class="ms-auto text-caption text-text-muted">{{ __('entries.write_ai.parts_count', ['on' => count($form['extras']), 'all' => count($offered), 'kind' => mb_strtolower($say('kind_'.$kind->value))]) }}</span>
    </div>
    <div class="flex flex-wrap gap-1.5 px-3 pt-3">
        @foreach ($offered as $extra)
            @php($on = in_array($extra->value, $form['extras'], true))
            <button type="button" wire:key="aw-x-{{ $extra->value }}" wire:click="toggle('extras', '{{ $extra->value }}')" aria-pressed="{{ $on ? 'true' : 'false' }}" title="{{ $say('extra_'.$extra->value.'_tip') }}" class="{{ $pill($on) }}"><x-bs-admin::icon :name="$on ? 'ri-check' : $extraIcons[$extra->value]" :class="$sm" />{{ $partName($extra) }}</button>
        @endforeach
    </div>
    <p class="m-0 flex items-start gap-2 px-3 pt-2 pb-3 text-caption text-text-muted"><x-bs-admin::icon name="ri-lightbulb" :class="$sm.' mt-0.5'" /><span>{{ $say('why_'.$kind->value) }}. {{ __('entries.write_ai.parts_help') }}</span></p>
</section>

<div class="flex flex-col gap-1.5">
    <div class="flex flex-wrap items-baseline gap-x-2"><label for="aw-kw" class="text-small font-semibold text-text-strong">{{ __('entries.write_ai.keyword') }}</label><span class="text-caption text-text-muted">{{ __('entries.write_ai.keyword_help') }}</span></div>
    <x-bs-admin::input id="aw-kw" wire:model="form.keyword" :aria-describedby="$bad('keyword') !== '' ? 'aw-kw-bad' : null" :aria-invalid="$bad('keyword') !== '' ? 'true' : null" />
    <div class="flex flex-wrap items-center gap-1.5">
        @foreach ($form['further'] as $i => $word)
            <span wire:key="aw-kw-{{ $i }}-{{ md5($word) }}" class="inline-flex max-w-full items-center gap-1 rounded-full border border-border bg-surface-muted ps-2.5 pe-1 text-caption text-text"><span class="truncate">{{ $word }}</span><button type="button" wire:click="drop('further', {{ $i }})" title="{{ __('entries.write_ai.keyword_drop') }}" aria-label="{{ __('entries.write_ai.keyword_drop') }}: {{ $word }}" class="hit-area flex size-6 items-center justify-center rounded-full text-text-muted hover:bg-surface-hover hover:text-text"><x-bs-admin::icon name="ri-close" :class="$sm" /></button></span>
        @endforeach
        <div class="flex-[1_1_12rem]"><x-bs-admin::input wire:model="keywordDraft" wire:keydown.enter.prevent="addKeyword" :aria-label="__('entries.write_ai.keyword_more')" :placeholder="__('entries.write_ai.keyword_more_ph')" :aria-describedby="$bad('further_keywords') !== '' ? 'aw-kw-bad' : null" :aria-invalid="$bad('further_keywords') !== '' ? 'true' : null" /></div>
    </div>
    @if ($bad('keyword', 'further_keywords') !== '')<x-bs-admin::field-error id="aw-kw-bad">{{ $bad('keyword', 'further_keywords') }}</x-bs-admin::field-error>@endif
</div>

<section class="rounded-md border border-border" x-data>
    <button type="button" x-on:click="$wire.more = ! $wire.more; if ($wire.more) $wire.$refresh()" x-bind:aria-expanded="$wire.more ? 'true' : 'false'" aria-controls="aw-more" class="flex min-h-hit w-full flex-wrap items-center gap-2 px-3 py-2 text-start hover:bg-surface-hover">
        <x-bs-admin::icon name="ri-arrow-down-s" class="size-(--icon-md) shrink-0 text-text-muted" x-bind:class="$wire.more ? '' : '-rotate-90'" />
        <span class="text-small font-semibold text-text-strong">{{ __('entries.write_ai.more') }}</span>
        <span class="ms-auto text-caption text-text-muted">{{ $summary }}</span>
    </button>
    <div id="aw-more" x-show="$wire.more" @if (! $more) x-cloak @endif class="flex flex-col gap-3 border-t border-border bg-surface-muted p-3">
        <div class="flex flex-col gap-1.5">
            <label for="aw-notes" class="text-caption font-semibold text-text">{{ __('entries.write_ai.notes') }}</label>
            <x-bs-admin::textarea id="aw-notes" wire:model="form.notes" :placeholder="__('entries.write_ai.notes_ph')" :aria-describedby="$bad('notes') !== '' ? 'aw-notes-bad aw-notes-help' : 'aw-notes-help'" :aria-invalid="$bad('notes') !== '' ? 'true' : null" />
            @if ($bad('notes') !== '')<x-bs-admin::field-error id="aw-notes-bad">{{ $bad('notes') }}</x-bs-admin::field-error>@endif
            <span id="aw-notes-help" class="text-caption text-text-muted">{{ __('entries.write_ai.notes_help') }}</span>
        </div>
        <div class="flex flex-col gap-1.5">
            <label for="aw-ref" class="text-caption font-semibold text-text">{{ __('entries.write_ai.refs') }}</label>
            @foreach (['links' => 'ri-link', 'references' => 'ri-file-text'] as $list => $icon)
                @foreach ($form[$list] as $i => $entry)
                    @php($shown = is_array($entry) ? $entry['url'] : \Illuminate\Support\Str::limit($entry, 120))
                    <div wire:key="aw-{{ $list }}-{{ $i }}-{{ md5(is_array($entry) ? $entry['url'] : $entry) }}" class="flex items-center gap-2 rounded border border-border bg-surface px-2.5 py-1"><x-bs-admin::icon :name="$icon" :class="$sm.' text-text-muted'" /><span class="min-w-0 flex-1 truncate text-caption text-text">{{ $shown }}</span><x-bs-admin::button variant="ghost" color="danger" size="sm" icon wire:click="drop('{{ $list }}', {{ $i }})" :title="__('entries.write_ai.ref_drop')" :aria-label="__('entries.write_ai.ref_drop').': '.$shown"><x-bs-admin::icon name="ri-close" :class="$sm" /></x-bs-admin::button></div>
                @endforeach
            @endforeach
            <div class="flex flex-wrap items-start gap-1.5">
                <div class="flex-[1_1_14rem]"><x-bs-admin::textarea id="aw-ref" rows="2" wire:model="materialDraft" :placeholder="__('entries.write_ai.ref_ph')" :aria-describedby="$bad('links', 'references') !== '' ? 'aw-ref-bad aw-ref-help' : 'aw-ref-help'" /></div>
                <x-bs-admin::button variant="outline" color="neutral" wire:click="addMaterial"><x-bs-admin::icon name="ri-add" :class="$sm" />{{ __('entries.write_ai.ref_add') }}</x-bs-admin::button>
            </div>
            @if ($bad('links', 'references') !== '')<x-bs-admin::field-error id="aw-ref-bad">{{ $bad('links', 'references') }}</x-bs-admin::field-error>@endif
            <span id="aw-ref-help" class="text-caption text-text-muted">{{ __('entries.write_ai.ref_help') }}</span>
        </div>
        <div class="flex flex-col gap-1.5" role="group" aria-labelledby="aw-rules">
            <div class="flex flex-wrap items-baseline gap-x-2"><span id="aw-rules" class="text-caption font-semibold text-text">{{ __('entries.write_ai.rules') }}</span><span class="text-caption text-text-muted">{{ __('entries.write_ai.rules_help') }}</span></div>
            <div class="flex flex-wrap gap-1.5">
                @foreach (StyleRule::cases() as $rule)
                    @php($on = in_array($rule->value, $form['rules'], true))
                    <button type="button" wire:key="aw-r-{{ $rule->value }}" wire:click="toggle('rules', '{{ $rule->value }}')" aria-pressed="{{ $on ? 'true' : 'false' }}" title="{{ $say('rule_'.$rule->value.'_tip') }}" class="{{ $pill($on) }}"><x-bs-admin::icon :name="$on ? 'ri-check' : $ruleIcons[$rule->value]" :class="$sm" />{{ $say('rule_'.$rule->value) }}</button>
                @endforeach
            </div>
        </div>
        @if ($voice['site'] !== null || $voice['samples'] !== [])
            <div class="flex flex-col gap-1.5" role="group" aria-labelledby="aw-voice">
                <span id="aw-voice" class="text-caption font-semibold text-text">{{ __('entries.write_ai.voice') }}</span>
                <div class="flex flex-wrap gap-1.5">
                    @if ($voice['site'] !== null)
                        <button type="button" wire:key="aw-v-site" wire:click="toggleSiteVoice" aria-pressed="{{ $voice['site'] ? 'true' : 'false' }}" title="{{ $say($voice['site'] ? 'voice_site_on' : 'voice_site_off') }}" class="{{ $pill($voice['site']) }}"><x-bs-admin::icon :name="$voice['site'] ? 'ri-check' : 'ri-add'" :class="$sm" />{{ __('entries.write_ai.voice_site') }}</button>
                    @endif
                    @foreach ($voice['samples'] as $post)
                        <button type="button" wire:key="aw-v-{{ $post['ulid'] }}" wire:click="toggleSample('{{ $post['ulid'] }}')" aria-pressed="{{ $post['on'] ? 'true' : 'false' }}" title="{{ $post['title'] }}" class="{{ $pill($post['on']) }} max-w-full"><x-bs-admin::icon :name="$post['on'] ? 'ri-check' : 'ri-add'" :class="$sm" /><span class="min-w-0 truncate">{{ $post['title'] }}</span>@if ($post['near'])<span class="shrink-0">· {{ __('entries.write_ai.voice_near') }}</span>@endif</button>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</section>
@endif
