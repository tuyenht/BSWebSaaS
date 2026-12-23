{{-- «Trang cảm ơn» on a website with more pages than a select holds (board 15): the chosen page, a search by
     name or address, its status line and the pages found (before anything is typed: the newest changed). --}}
@php
    $typed = $search['query'];
    $count = count($search['rows']);
    $status = match (true) {
        $typed === '' => __('form_builder.thanks_page_many', ['max' => \App\Modules\Admin\Livewire\Forms\FormEditor::THANKS_PICKER_MAX, 'n' => $count]),
        // older pages were left untested: never «no result», and the way to reach them is said
        $search['partial'] => trans_choice('form_builder.thanks_page_found_part', $count, ['n' => $count, 'max' => \Illuminate\Support\Number::format(\App\Modules\Admin\Support\ThanksPageSearch::WALK, locale: app()->getLocale())]),
        $count === 0 => __('form_builder.thanks_page_found_none'),
        $search['more'] => __('form_builder.thanks_page_found_more', ['n' => $count]),
        default => trans_choice('form_builder.thanks_page_found', $count, ['n' => $count]),
    };
    $described = trim('bm-thp-r bm-thp-m '.($err('redirect') ? 'bm-thp-e ' : '').($thanks['state'] === 'live' && $thanks['path'] !== null ? 'bm-thp-h' : ''));
@endphp
{{-- left as a whole (not from the box to a page found), the picker counts as left --}}
<div class="flex min-w-0 flex-col gap-2" x-on:focusout="if (! $el.contains($event.relatedTarget)) { $wire.touchThanksPage() }">
    @if ($search['chosen'] !== null)
        <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2 rounded border border-border bg-surface-muted px-3 py-2.5" data-thanks-chosen>
            <x-bs-admin::icon name="ri-checkbox-circle" class="size-4 shrink-0 text-success-text" />
            <span class="flex min-w-0 flex-[1_1_12.5rem] flex-col gap-0.5 text-body text-text-strong [overflow-wrap:anywhere]">
                <span>{{ $search['chosen']['title'] }}</span>
                @if ($search['chosen']['path'] !== null)
                    <small class="text-small text-text-muted">{{ __('form_builder.thanks_page_selected', ['path' => $search['chosen']['path']]) }}</small>
                @endif
            </span>
        </div>
    @endif
    {{-- the field's name is the search's own, so «required» (the asterisk of the label) is said in its description --}}
    <span id="bm-thp-r" class="sr-only">{{ __('forms.required_sr') }}</span>
    <div @class(['min-w-0', '[&>label]:border-danger-text' => $err('redirect')])>
        <x-bs-admin::search id="bm-thp" :label="__('form_builder.thanks_page_label').': '.__('form_builder.thanks_page_search')" :placeholder="__('form_builder.thanks_page_search')"
            wire:model.live.debounce.300ms="thanksSearch" maxlength="{{ \App\Modules\Admin\Support\Search\SearchQuery::MAX_LENGTH }}" :disabled="$translating"
            :aria-controls="$count > 0 ? 'bm-thp-l' : null" :aria-describedby="$described" :aria-invalid="$err('redirect') ? 'true' : null" />
    </div>
    <div class="flex items-start gap-2 text-small text-text-muted">
        <span class="mt-0.5 shrink-0" wire:loading wire:target="thanksSearch"><x-bs-admin::icon name="ri-loader-4" class="size-4 motion-safe:animate-spin" /></span>
        {{-- the shared status line of a search (a live region), drawn flush and small as the board's hint --}}
        <x-bs-admin::filter-status id="bm-thp-m" alone :summary="$status" class="!min-h-0 min-w-0 !p-0 !text-small !text-text-muted" />
    </div>
    @if ($count > 0)
        <ul id="bm-thp-l" class="m-0 max-h-[17.5rem] list-none divide-y divide-border overflow-auto rounded border border-border bg-surface p-0" wire:loading.attr="aria-busy" wire:target="thanksSearch"
            aria-label="{{ __($typed === '' ? 'form_builder.thanks_page_recent_list' : 'form_builder.thanks_page_match_list') }}">
            @foreach ($search['rows'] as $row)
                @php $on = trim($thanksPage) === $row['ulid']; @endphp
                <li wire:key="bm-thp-{{ $row['ulid'] }}">
                    <button type="button" @class(['flex min-h-hit w-full items-center gap-2.5 px-3 py-2 text-left hover:bg-surface-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-text disabled:opacity-60', 'bg-[color-mix(in_srgb,var(--color-primary-text)_8%,transparent)]' => $on])
                        aria-pressed="{{ $on ? 'true' : 'false' }}" wire:click="$set('thanksPage', {{ \Illuminate\Support\Js::from($row['ulid']) }})" @disabled($translating)>
                        <span class="flex min-w-0 flex-1 flex-col gap-0.5 text-body text-text-strong [overflow-wrap:anywhere]">
                            <span>{{ $row['title'] }}</span>
                            @if ($row['path'] !== null)
                                <small class="text-small text-text-muted">{{ $row['path'] }}</small>
                            @endif
                        </span>
                        @if ($on)
                            <x-bs-admin::icon name="ri-check" class="size-4 shrink-0 text-primary-text" />
                        @endif
                    </button>
                </li>
            @endforeach
        </ul>
    @elseif ($typed !== '' && ! $search['partial'])
        <p class="m-0 rounded border border-dashed border-border-input px-3 py-4 text-center text-small text-text-muted [overflow-wrap:anywhere]">{{ __('form_builder.thanks_page_none', ['q' => $typed]) }}</p>
    @endif
</div>
