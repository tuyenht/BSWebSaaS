{{-- «Kiểm định»: the score, each criterion with what may be done about it, what the platform does once the post is out, and
     the parts that go into the page. All it says of the draft is AiDraftCheck's. --}}
@php
    use App\Modules\Admin\Support\Ai\AiSeoRun;

    $sm = 'size-(--icon-sm) shrink-0';
    $md = 'size-(--icon-md) shrink-0';
    $t = static fn (string $key, array $with = []): string => (string) __('entries.ai_check.'.$key, $with);
    $least = $check['least'];
    $average = $check['average'];
    $all = count($check['criteria']);
    $looking = count(array_filter($check['criteria'], static fn (array $one): bool => $one['state'] === 'looking'));
    $unread = count(array_filter($check['criteria'], static fn (array $one): bool => $one['score'] === null));
    $fixes = count($check['all']['keys']);
    $head = match (true) {
        $looking > 0 => $t('head_looking', ['n' => $all - $looking, 'all' => $all]),
        $check['low'] > 0 => trans_choice('entries.ai_check.head_low', $check['low'], ['n' => $check['low'], 'least' => $least]),
        $unread > 0 => trans_choice('entries.ai_check.head_unread', $unread, ['n' => $unread]),
        default => $t('head_ok', ['all' => $all]),
    };
    $card = 'overflow-hidden rounded-lg border border-border bg-surface';
    $bar = 'flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-border px-3 py-2.5';
    $h3 = 'm-0 min-w-0 flex-1 basis-40 text-small font-semibold text-text-strong';
@endphp
<section data-aw-score data-aw-keep tabindex="-1" aria-labelledby="aw-l-score" class="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-3.5">
    <span title="{{ $t('average_tip') }}" @class(['flex size-[calc(3.25rem+var(--user-text-boost))] shrink-0 items-center justify-center rounded-full text-body font-bold tabular-nums', 'bg-surface-hover text-text-muted' => $average === null, 'bg-success-soft text-success-text' => $average !== null && $average >= $least, 'bg-warning-soft text-warning-text' => $average !== null && $average < $least && $average >= 8, 'bg-danger-soft text-danger-text' => $average !== null && $average < 8])><span aria-hidden="true">{{ $average === null ? '…' : number_format($average, 1) }}</span><span class="sr-only">{{ $average === null ? $t('score_none') : $t('average', ['score' => number_format($average, 1)]) }}</span></span>
    <div class="flex min-w-0 flex-[1_1_13.75rem] flex-col gap-0.5">
        <h3 id="aw-l-score" class="m-0 text-body font-semibold text-text-strong">{{ $head }}</h3>
        <span class="text-caption text-text-muted">{{ $t($check['low'] > 0 ? 'sub_low' : 'sub_ok') }}</span>
        @if ($endsRun && $busyFix === '')<span class="text-caption text-text-muted">{{ $t('undo_ends') }}</span>@endif
    </div>
    @if ($fixes > 0)
        <x-bs-admin::button variant="soft" class="max-w-full !whitespace-normal" wire:click="fix('all', drawnCheck())" wire:loading.attr="disabled" wire:target="fix,tidy,undoFix,useFix" :disabled="$busyFix !== ''" data-aw-fix="all"><x-bs-admin::icon name="ri-sparkling-2" :class="$sm" /><span>{{ trans_choice('entries.ai_check.all', $fixes, ['n' => $fixes, 'price' => AiSeoRun::number($check['all']['most'])]) }}</span></x-bs-admin::button>
    @else
        <span class="text-caption font-semibold text-text-muted">{{ $t($check['low'] > 0 ? 'all_by_hand' : 'all_none') }}</span>
    @endif
</section>
@include('admin::livewire.entries.partials.ai-writer.check-run')
@if ($check['refusal'] !== '')
    <x-bs-admin::alert color="warning" icon="ri-error-warning" data-aw-check-refusal>{{ \App\Modules\Admin\Support\Ai\AiDraftCheck::sentence($check['refusal']) }}</x-bs-admin::alert>
@endif

<section class="{{ $card }}" aria-labelledby="aw-l-criteria">
    <div class="{{ $bar }}"><x-bs-admin::icon name="ri-award" :class="$md.' text-primary-text'" /><h3 id="aw-l-criteria" class="{{ $h3 }}">{{ $t('criteria_title') }}</h3><span class="ms-auto text-end text-caption text-text-muted">{{ $t('criteria_least', ['least' => $least]) }}</span></div>
    <ul class="m-0 flex list-none flex-col divide-y divide-border p-0">
        @foreach ($check['criteria'] as $one)
            @include('admin::livewire.entries.partials.ai-writer.check-row')
        @endforeach
    </ul>
    <div class="flex flex-col gap-1.5 border-t border-border px-3 py-2.5 text-caption text-text-muted">
        <p class="m-0 flex items-start gap-1.5"><x-bs-admin::icon name="ri-edit" :class="$sm.' mt-0.5'" /><span class="min-w-0">{{ $t('note_no_fix') }}</span></p>
        <p class="m-0 flex items-start gap-1.5"><x-bs-admin::icon name="ri-time" :class="$sm.' mt-0.5'" /><span class="min-w-0">{{ $t('note_later') }}</span></p>
    </div>
</section>

<section class="{{ $card }}" aria-labelledby="aw-l-after">
    <div class="{{ $bar }}"><x-bs-admin::icon name="ri-rocket-2" :class="$md.' text-primary-text'" /><h3 id="aw-l-after" class="{{ $h3 }}">{{ $t('after_title') }}</h3><span title="{{ $t('after_tip') }}" class="ms-auto inline-flex items-center gap-1 text-caption text-text-muted"><x-bs-admin::icon name="ri-information" :class="$sm" />{{ $t('after_by') }}</span></div>
    <ul class="m-0 flex list-none flex-col divide-y divide-border p-0">
        @foreach ($afterPublish as $key)
            @php($auto = $key !== 'robots')
            <li wire:key="aw-after-{{ $key }}" data-aw-after="{{ $key }}" class="flex flex-wrap items-start gap-2.5 px-3 py-2.5">
                <x-bs-admin::icon :name="['robots' => 'ri-robot-2', 'pictures' => 'ri-image'][$key] ?? 'ri-send-plane'" :class="$sm.' mt-0.5 text-primary-text'" />
                <div class="flex min-w-0 flex-[1_1_12rem] flex-col gap-0.5"><h4 class="m-0 text-small font-medium text-text-strong">{{ $t('after_'.$key) }}</h4><p class="m-0 text-caption text-text-muted">{{ $t('after_'.$key.'_hint') }}</p></div>
                <span @class(['shrink-0 rounded-full px-2 py-0.5 text-caption font-bold', 'bg-success-soft text-success-text' => $auto, 'bg-warning-soft text-warning-text' => ! $auto])>{{ $t($auto ? 'after_auto' : 'after_look') }}</span>
            </li>
        @endforeach
    </ul>
</section>

<div class="@container">
    <div class="grid items-start gap-3 @min-[41.25rem]:grid-cols-[minmax(0,1fr)_16.75rem]">
        <section class="{{ $card }}" aria-labelledby="aw-l-data">
            <div class="{{ $bar }}"><x-bs-admin::icon name="ri-code-box" :class="$md.' text-primary-text'" /><h3 id="aw-l-data" class="{{ $h3 }}">{{ $t('data_title') }}</h3><span title="{{ $t('data_tip') }}" class="ms-auto inline-flex items-center gap-1 text-caption text-text-muted"><x-bs-admin::icon name="ri-information" :class="$sm" />{{ $t('data_by') }}</span></div>
            <ul class="m-0 flex list-none flex-col divide-y divide-border p-0">
                @foreach ($check['data'] as $kind)
                    <li wire:key="aw-data-{{ $kind['key'] }}" class="flex items-start gap-2.5 px-3 py-2.5"><x-bs-admin::icon name="ri-checkbox-circle-fill" :class="$sm.' mt-0.5 text-success-text'" /><div class="flex min-w-0 flex-col gap-0.5"><span class="text-small text-text-strong">{{ $kind['label'] }}</span><span class="text-caption text-text-muted">{{ $t('data_'.$kind['key'].'_hint') }}</span></div></li>
                @endforeach
            </ul>
            <p class="m-0 border-t border-border px-3 py-2 text-caption text-text-muted">{{ $t('data_note') }}</p>
        </section>
        <section class="{{ $card }}" aria-labelledby="aw-l-going">
            <div class="{{ $bar }}"><x-bs-admin::icon name="ri-file-history" :class="$md.' text-primary-text'" /><h3 id="aw-l-going" class="{{ $h3 }}">{{ $t('going_title') }}</h3></div>
            <div class="flex flex-col gap-2 px-3 py-2.5 text-caption">
                <ul class="m-0 flex list-none flex-col gap-2 p-0">
                    @foreach ($held as $part)
                        @php($in = in_array($part, $picked, true))
                        <li data-aw-going="{{ $part }}" @class(['flex items-start gap-1.5', 'text-success-text' => $in, 'text-text-muted' => ! $in])><x-bs-admin::icon :name="$in ? 'ri-checkbox-circle-fill' : 'ri-checkbox-blank-circle'" :class="$sm" /><span>{{ $in ? __('entries.write_ai.part_'.$part) : $t('going_not', ['part' => __('entries.write_ai.part_'.$part)]) }}</span></li>
                    @endforeach
                </ul>
                <p class="m-0 text-text-muted">{{ $t('going_note') }}</p>
            </div>
        </section>
    </div>
</div>
