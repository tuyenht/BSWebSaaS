@php
    // One card above the step: a draft from an earlier time, no writer for this website, a step that waits
    // or runs, or one that failed or was stopped before there was an outline. The suggestion for Google drops no draft.
    $status = $seen['status'] ?? '';
    $before = $step === 'outline' && $order === [];
    $kind = match (true) {
        $asks => 'waiting',
        $refusal !== '' => $refusal,
        $step === 'brief' && $seen !== null && ! $seoOnly => 'waiting_brief',
        $step === 'brief' && $left < 1 => 'out',
        $before && $active => $busy ? 'busy' : 'outlining',
        $before && $status === 'stopped' => 'stopped',
        $before => 'fault',
        default => null,
    };
    $glyph = ['waiting' => 'ri-draft', 'waiting_brief' => 'ri-draft', 'plan' => 'ri-lock', 'other' => 'ri-lock', 'out' => 'ri-sparkling-2', 'busy' => 'ri-time', 'outlining' => 'ri-list-check-2', 'stopped' => 'ri-draft', 'fault' => 'ri-error-warning'][$kind] ?? null;
    $text = match ($kind) {
        'plan' => __($mayBuy ? 'entries.write_ai.card_plan_text' : 'entries.write_ai.card_plan_ask'),
        'other' => $refusalText,
        'out' => \App\Modules\Admin\Support\Ai\AiWordsShort::out(),
        'fault' => $draft['message'] ?? '',
        null => '',
        default => __('entries.write_ai.card_'.$kind.'_text'),
    };
    $sm = 'size-(--icon-sm) shrink-0';
@endphp
<x-bs-admin::sr-live>@if ($kind !== null){{ __('entries.write_ai.card_'.$kind) }}@endif</x-bs-admin::sr-live>
@if ($kind !== null)
    <section data-aw-card="{{ $kind }}" wire:key="aw-card-{{ $kind }}" @if ($before && $active) aria-busy="true" @endif class="flex flex-col gap-2.5 rounded-lg border border-border bg-surface p-4">
        <div class="flex items-start gap-2.5">
            <x-bs-admin::icon :name="$glyph" class="size-[calc(1.25rem+var(--user-text-boost))] shrink-0 text-primary-text" />
            <div class="flex min-w-0 flex-col gap-1 [overflow-wrap:anywhere]">
                <strong class="text-body text-text-strong">{{ __('entries.write_ai.card_'.$kind) }}</strong>
                <span class="text-small text-text-muted">{{ $text }}</span>
            </div>
        </div>
        @if ($before && $active)
            <div class="h-1.5 overflow-hidden rounded bg-border" aria-hidden="true"><x-bs-admin::skeleton radius="" ground="bg-primary" class="h-full w-2/5" /></div>
        @endif
        <div class="flex flex-wrap gap-2 empty:hidden">
            @if ($kind === 'waiting' || $kind === 'waiting_brief')
                <x-bs-admin::button wire:click="resumeDraft"><x-bs-admin::icon name="ri-play-line" :class="$sm" />{{ __('entries.write_ai.continue_draft') }}</x-bs-admin::button>
            @endif
            @if ($kind === 'waiting')
                <x-bs-admin::button variant="outline" wire:click="startOver"><x-bs-admin::icon name="ri-add" :class="$sm" />{{ __('entries.write_ai.start_over') }}</x-bs-admin::button>
            @endif
            @if (($kind === 'plan' || $kind === 'out') && $plansUrl !== null)
                <x-bs-admin::button :href="$plansUrl"><x-bs-admin::icon name="ri-arrow-up-circle-line" :class="$sm" />{{ __('entries.write_ai.see_plans') }}</x-bs-admin::button>
            @endif
            @if ($kind === 'plan' && ! $mayBuy)
                <x-bs-admin::button variant="outline" wire:click="askForPlan" data-aw-ask-plan><x-bs-admin::icon name="ri-mail-send-line" :class="$sm" />{{ __('entries.write_ai.ask_plan') }}</x-bs-admin::button>
            @endif
            @if ($kind === 'fault' || $kind === 'stopped')
                <x-bs-admin::button wire:click="goOn(drawn())" wire:loading.attr="disabled" wire:target="goOn"><x-bs-admin::icon name="ri-refresh" :class="$sm" />{{ __('entries.write_ai.retry_price', ['price' => \App\Modules\Admin\Support\Ai\AiSeoRun::number($outlinePrice)]) }}</x-bs-admin::button>
                <x-bs-admin::button variant="outline" wire:click="goTo('brief')"><x-bs-admin::icon name="ri-arrow-left" :class="$sm" />{{ __('entries.write_ai.back_to_brief') }}</x-bs-admin::button>
            @endif
            @if ($before && $active)
                <x-bs-admin::button variant="outline" color="neutral" wire:click="stop"><x-bs-admin::icon name="ri-close" :class="$sm" />{{ __('entries.write_ai.stop') }}</x-bs-admin::button>
            @endif
        </div>
    </section>
@endif
