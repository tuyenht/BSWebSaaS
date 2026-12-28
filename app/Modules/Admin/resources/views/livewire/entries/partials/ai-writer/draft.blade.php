@php
    // The draft: the titles to choose from, the excerpt, and the rows with what each is waiting for. Every text
    // stands as the AI or the customer wrote it, so all of it is printed escaped, and an address as text only.
    use App\Modules\Admin\Support\Ai\AiSeoRun;

    $n = AiSeoRun::number(...);
    $sm = 'size-(--icon-sm) shrink-0';
    $status = $draft['status'];
    $say = fn (string $key, array $with = []): string => (string) __('entries.write_ai.'.$key, $with);
    $working = $active && $rowAt !== null && $status === 'writing';
    $sub = match (true) {
        $draft['message'] !== '' => $draft['message'],
        $active => $say($busy ? 'card_busy' : 'card_outlining_text'),
        $status === 'done' => $say('job_done_sub', ['used' => $n($draft['words_charged']), 'left' => $n($left)]),
        default => $say('job_stopped_sub'),
    };
    $card = 'overflow-hidden rounded-lg border border-border bg-surface';
    $box = 'my-1 flex flex-col gap-1.5 rounded-md border px-3 py-2.5';
@endphp
{{-- beside its checks once it is finished, under each other where the panel is narrow --}}
<div class="@container">
<div @class(['flex flex-col gap-3', '@min-[41.25rem]:grid @min-[41.25rem]:grid-cols-[minmax(0,1fr)_16.75rem] @min-[41.25rem]:items-start' => $check !== null])>
<div class="flex min-w-0 flex-col gap-3">
@foreach (['title', 'excerpt'] as $part)
    <section wire:key="aw-part-{{ $part }}" data-aw-part="{{ $part }}" class="{{ $card }}" aria-labelledby="aw-l-{{ $part }}">
        @include('admin::livewire.entries.partials.ai-writer.part-head', ['aside' => $part === 'title' && in_array($part, $held, true) ? $say('titles_n', ['n' => count($draft['titles'])]) : ''])
        @if (! in_array($part, $held, true))
            <p class="m-0 px-3 py-2.5 text-caption text-text-muted">{{ $say('part_later') }}</p>
        @elseif ($part === 'title')
            <div class="flex flex-col p-1" role="radiogroup" aria-labelledby="aw-l-title">
                @foreach ($draft['titles'] as $i => $title)
                    <label wire:key="aw-t-{{ $i }}" class="flex cursor-pointer items-start gap-2.5 rounded-md px-2 py-2 hover:bg-surface-hover has-checked:bg-primary-soft">
                        <input type="radio" name="aw-title" value="{{ $i }}" wire:model="titleAt" class="tick-box mt-0.5">
                        <span class="flex min-w-0 flex-1 flex-col gap-0.5 [overflow-wrap:anywhere]">
                            <span class="text-small font-medium text-text-strong">{{ $title }}</span>
                            <span class="text-caption text-text-muted">{{ $say('chars', ['n' => mb_strlen($title)]) }}</span>
                            @include('admin::livewire.entries.partials.ai-writer.figures', ['figures' => $finishFigures[$i] ?? []])
                        </span>
                    </label>
                @endforeach
            </div>
        @else
            <div class="flex flex-col gap-0.5 px-3 py-2.5 [overflow-wrap:anywhere]">
                <p class="m-0 text-small text-text">{{ $draft['excerpt'] }}</p>
                <span class="text-caption text-text-muted">{{ $say('chars', ['n' => mb_strlen($draft['excerpt'])]) }}</span>
                @include('admin::livewire.entries.partials.ai-writer.figures', ['figures' => $finishFigures[3]])
            </div>
        @endif
    </section>
@endforeach

<section data-aw-part="body" class="{{ $card }}" aria-labelledby="aw-l-body">
    @include('admin::livewire.entries.partials.ai-writer.part-head', ['part' => 'body', 'aside' => $say('rows_done', ['done' => $done, 'all' => $all])])
    <div class="@container px-3 pt-3">
        <x-bs-admin::job-card :tone="['done' => 'done', 'failed' => 'warn', 'stopped' => 'info'][$status] ?? 'wait'" :spin="$active"
                              :icon="['done' => 'ri-check-double', 'failed' => 'ri-error-warning', 'stopped' => 'ri-close-circle'][$status] ?? 'ri-loader-4'" data-aw-job="{{ $status }}">
            <div class="text-small font-semibold text-text-strong">{{ $active && $again ? $say('job_again', ['n' => ($rowAt ?? 0) + 1]) : $say('job_'.($active ? 'running' : $status), ['done' => $done, 'all' => $all]) }}</div>
            <div class="text-caption text-text-muted">{{ $sub }}</div>
            <x-slot:actions>
                @if ($active)
                    <x-bs-admin::button variant="outline" color="neutral" wire:click="stop"><x-bs-admin::icon name="ri-close" :class="$sm" />{{ $say('stop_rest') }}</x-bs-admin::button>
                @elseif ($status !== 'done')
                    <x-bs-admin::button variant="outline" color="neutral" wire:click="goOn(drawn())" wire:loading.attr="disabled" wire:target="goOn" title="{{ $say('go_on_tip', ['n' => $all - $done, 'price' => $n($draft['estimate'])]) }}"><x-bs-admin::icon name="ri-refresh" :class="$sm" />{{ $draft['estimate'] > 0 ? $say('go_on_price', ['price' => $n($draft['estimate'])]) : $say('go_on') }}</x-bs-admin::button>
                @endif
            </x-slot:actions>
        </x-bs-admin::job-card>
    </div>
    <ol class="m-0 flex list-none flex-col divide-y divide-border p-0">
        @foreach ($draft['rows'] as $i => $row)
            @php($now = $i === $rowAt)
            <li wire:key="aw-text-{{ $i }}" data-aw-text="{{ $i }}" data-aw-state="{{ $now && $working ? 'writing' : ($now && $status === 'failed' ? 'fault' : ($row['written'] ? 'written' : 'waiting')) }}" class="flex flex-col gap-2 px-3 py-3 text-small text-text [overflow-wrap:anywhere]">
                <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
                    <h4 class="m-0 min-w-0 flex-[1_1_12rem] text-body font-semibold text-text-strong">{{ $row['heading'] }}</h4>
                    @if ($row['written'])
                        <x-bs-admin::button variant="outline" color="neutral" size="sm" class="shrink-0" wire:click="rewrite({{ $i }}, drawn())" wire:loading.attr="disabled" wire:target="rewrite,goOn" :aria-disabled="$active ? 'true' : null" :title="$say('rewrite_tip', ['price' => $n($prices[$i]), 'left' => $n($after[$i])])"><x-bs-admin::icon name="ri-sparkling-2" :class="$sm" /><span>{{ $say('rewrite', ['price' => $n($prices[$i])]) }}<span class="sr-only">: {{ $row['heading'] }}</span></span></x-bs-admin::button>
                    @endif
                </div>
                @if ($now && $working)
                    <p class="m-0 flex items-center gap-1.5 text-caption font-medium text-primary-text"><x-bs-admin::icon name="ri-loader-4" :class="$sm.' animate-spin motion-reduce:animate-none'" />{{ $say($again ? 'row_again' : 'row_writing') }}</p>
                @elseif ($now && $status === 'failed')
                    <p class="m-0 flex items-center gap-1.5 text-caption font-medium text-warning-text"><x-bs-admin::icon name="ri-error-warning" :class="$sm" />{{ $say($row['written'] ? 'row_again_fault' : 'row_fault') }}</p>
                @elseif (! $row['written'])
                    <p class="m-0 flex items-center gap-1.5 text-caption text-text-muted"><x-bs-admin::icon name="ri-time" :class="$sm" />{{ $say($active ? 'row_waits' : 'row_not_written') }} · {{ $say('about_words', ['n' => $n($row['words'])]) }}</p>
                @endif
                @foreach ($row['blocks'] as $block)
                    @switch($block['kind'])
                        @case('heading')<h5 class="m-0 text-small font-semibold text-text-strong">{{ $block['text'] }}</h5>@break
                        @case('list')<ul class="m-0 flex list-disc flex-col gap-1 ps-5">@foreach ($block['items'] as $item)<li>{{ $item }}</li>@endforeach</ul>@break
                        @case('checklist')
                            <ul class="{{ $box }} list-none border-border bg-surface-muted">@foreach ($block['items'] as $item)<li class="flex items-start gap-2"><x-bs-admin::icon name="ri-checkbox-circle" :class="$sm.' mt-0.5 text-success-text'" /><span class="min-w-0">{{ $item }}</span></li>@endforeach</ul>
                            @break
                        @case('summary')
                        @case('key_points')
                            <div @class([$box, 'border-success-text/30 bg-success-soft' => $block['kind'] === 'summary', 'border-primary-text/25 bg-primary-soft' => $block['kind'] !== 'summary'])>
                                <span @class(['text-caption font-bold', 'text-success-text' => $block['kind'] === 'summary', 'text-primary-text' => $block['kind'] !== 'summary'])>{{ $say($block['kind'] === 'summary' ? 'block_summary' : 'extra_take') }}</span>
                                <ul class="m-0 flex list-disc flex-col gap-1 ps-5">@foreach ($block['items'] as $item)<li>{{ $item }}</li>@endforeach</ul>
                            </div>
                            @break
                        @case('definition')
                            <p class="m-0 rounded-e-md border-s-3 border-primary-text bg-surface-muted px-3 py-2 font-medium text-text-strong"><span class="text-caption font-bold text-primary-text" title="{{ $say('block_answer_tip') }}">{{ $say('block_answer') }}</span> {{ $block['text'] }}</p>
                            @break
                        @case('call_to_action')<p class="m-0 rounded-md border border-primary-text/25 bg-primary-soft px-3 py-2.5 text-text-strong">{{ $block['text'] }}</p>@break
                        @case('questions')
                            <dl class="m-0 flex flex-col gap-2.5">@foreach ($block['pairs'] as $pair)<div><dt class="font-semibold text-text-strong">{{ $pair['question'] }}</dt><dd class="m-0">{{ $pair['answer'] }}</dd></div>@endforeach</dl>
                            @break
                        @case('sources')
                            <div class="flex flex-col gap-1 text-caption text-text-muted"><span class="font-bold">{{ $say('extra_src') }}</span>@foreach ($block['links'] as $link)<span>{{ $link['title'] }} · {{ $link['url'] }}</span>@endforeach</div>
                            @break
                        @case('table')
                            <div class="overflow-x-auto rounded-md border border-border" tabindex="0" role="region" aria-label="{{ $row['heading'] }}">
                                <table class="w-full border-collapse text-caption">
                                    <thead><tr class="bg-surface-muted">@foreach ($block['head'] as $cell)<th scope="col" class="min-w-28 px-2.5 py-2 text-start font-bold text-text">{{ $cell }}</th>@endforeach</tr></thead>
                                    <tbody>@foreach ($block['rows'] as $cells)<tr class="border-t border-border">@foreach ($cells as $cell)<td class="px-2.5 py-2 align-top">{{ $cell }}</td>@endforeach</tr>@endforeach</tbody>
                                </table>
                            </div>
                            @break
                        @default<p class="m-0">{{ $block['text'] ?? '' }}</p>
                    @endswitch
                @endforeach
                @include('admin::livewire.entries.partials.ai-writer.figures', ['figures' => array_values(array_unique(array_column($row['to_read'], 'words')))])
            </li>
        @endforeach
    </ol>
</section>
{{-- The title and description for Google come from the editor's own suggestion, at its price, which stands at its button:
     this one closes the panel and leads there. Drawn only where the editor has that button. --}}
<section data-aw-seo class="{{ $card }}" aria-labelledby="aw-l-seo" x-data="{ ask: null, init() { this.ask = document.querySelector('[data-seo-ask]'); } }" x-show="ask" x-cloak>
    <h3 id="aw-l-seo" class="m-0 border-b border-border bg-surface-muted px-3 py-2 text-small font-semibold text-text-strong">{{ $say('seo_part') }}</h3>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5">
        @php($seoReady = in_array('body', $filled, true))
        <p id="aw-seo-why" class="m-0 min-w-0 flex-[1_1_14rem] text-caption text-text-muted">{{ $say($seoReady ? 'seo_next' : 'seo_first') }}</p>
        <x-bs-admin::button variant="outline" color="neutral" size="sm" :disabled="! $seoReady" aria-describedby="aw-seo-why" x-on:click="toSuggestion()"><x-bs-admin::icon name="ri-google" :class="$sm" />{{ __('entries.seo_ai.btn') }}</x-bs-admin::button>
    </div>
</section>
</div>
<div class="flex min-w-0 flex-col gap-3">
@includeWhen($check !== null, 'admin::livewire.entries.partials.ai-writer.check-lines')
<p class="m-0 flex items-start gap-2 rounded-md border border-border bg-surface-muted px-3 py-2.5 text-caption text-text-muted"><x-bs-admin::icon name="ri-shield-check" :class="$sm.' mt-0.5 text-success-text'" /><span>{{ $check === null ? $say('draft_note') : __('entries.ai_check.draft_note') }}</span></p>
</div>
</div>
</div>
