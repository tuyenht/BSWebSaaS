{{-- What may be done about one check ($one): its fix at its price, the question once more, what a fix changed and its way
     back. $busyFix: nothing starts while a fix runs or its last text is on its way; the card of the run says so. --}}
@php
    use App\Modules\Admin\Support\Ai\AiDraftCheck;
    use App\Modules\Admin\Support\Ai\AiSeoRun;

    $sm = 'size-(--icon-sm) shrink-0';
    $t = static fn (string $key, array $with = []): string => (string) __('entries.ai_check.'.$key, $with);
    $fix = $one['fix'];
    $asked = in_array($one['key'], ['intent', 'call'], true) && in_array($one['state'], ['unasked', 'failed'], true);
    $why = match (true) {
        $asked && $check['reading']['why'] !== '' => AiDraftCheck::sentence($check['reading']['why']),
        $asked => $whyUnasked,
        $fix['why'] !== '' => AiDraftCheck::sentence($fix['why']),
        ($one['job']['error'] ?? '') !== '' => AiDraftCheck::sentence($one['job']['error']),
        default => '',
    };
    $press = match ($fix['by']) {
        'ai' => "fix('".$fix['key']."', drawnCheck())",
        'code' => "tidy('".$fix['key']."', drawnCheck())",
        default => null,
    };
    $made = array_values(array_filter($one['changes'], static fn (array $change): bool => $change['stands']));
    $back = array_values(array_filter($one['changes'], static fn (array $change): bool => ! $change['stands'] && ! $change['kept']));
@endphp
@if ($why !== '')<span class="text-caption text-warning-text">{{ $why }}</span>@endif
@if ($one['state'] === 'fixing')
    <span class="flex items-center gap-1.5 text-caption font-medium text-primary-text"><x-bs-admin::icon name="ri-loader-4" :class="$sm.' animate-spin motion-reduce:animate-none'" />{{ $t('fixing') }}</span>
@elseif ($press !== null)
    <x-bs-admin::button variant="soft" size="sm" class="max-w-full self-start !whitespace-normal text-start" wire:click="{{ $press }}" wire:loading.attr="disabled" wire:target="fix,tidy,undoFix,useFix" :disabled="$busyFix !== ''" :title="$fix['tip']" data-aw-fix="{{ $fix['key'] }}">
        <x-bs-admin::icon name="ri-sparkling-2" :class="$sm" /><span>{{ $fix['by'] === 'ai' ? $t('with_price', ['fix' => $fix['label'], 'price' => AiSeoRun::number($fix['most'])]) : $fix['label'] }}<span class="sr-only">: {{ $one['label'] }}</span></span>
    </x-bs-admin::button>
@elseif ($fix['by'] === 'suggest')
    <x-bs-admin::button variant="soft" size="sm" class="max-w-full self-start !whitespace-normal text-start" x-on:click="toSuggestion()" :title="$fix['tip']"><x-bs-admin::icon name="ri-sparkling-2" :class="$sm" /><span>{{ $fix['label'] }}<span class="sr-only">: {{ $one['label'] }}</span></span></x-bs-admin::button>
@elseif ($asked && $check['reading']['may_ask'])
    <x-bs-admin::button variant="outline" color="neutral" size="sm" class="self-start" wire:click="readAgain(drawnCheck())" wire:loading.attr="disabled" wire:target="readAgain" :disabled="$busyFix !== ''" :title="$t('read_tip')"><x-bs-admin::icon name="ri-refresh" :class="$sm" /><span>{{ $t($one['state'] === 'failed' ? 'read_again' : 'read') }}<span class="sr-only">: {{ $one['label'] }}</span></span></x-bs-admin::button>
@elseif ($why === '' && $one['term'] !== '' && in_array($one['state'], ['low', 'fixed_low'], true))
    <span class="inline-flex items-center gap-1.5 self-start rounded bg-surface-muted px-2 py-0.5 text-caption text-text-muted"><x-bs-admin::icon name="ri-edit" :class="$sm" />{{ $t('no_fix') }}</span>
@endif
@if ($made !== [] || $back !== [])
    <div class="flex min-w-0 flex-col gap-1.5" data-aw-made="{{ $one['work'] }}">
        @foreach ([...$made, ...$back] as $change)
            @include('admin::livewire.entries.partials.ai-writer.check-change', ['open' => false])
        @endforeach
        @if ($made !== [])
            <x-bs-admin::button variant="outline" color="neutral" size="sm" class="self-start" wire:key="aw-undo-{{ $one['key'] }}" wire:click="undoFix('{{ $one['work'] }}', drawnCheck())" wire:loading.attr="disabled" wire:target="fix,tidy,undoFix,useFix" :disabled="$busyFix !== ''"><x-bs-admin::icon name="ri-arrow-go-back" :class="$sm" /><span>{{ __('entries.upgrade_ai.give_back') }}<span class="sr-only">: {{ $one['label'] }}</span></span></x-bs-admin::button>
        @else
            <x-bs-admin::button variant="outline" color="neutral" size="sm" class="self-start" wire:key="aw-use-{{ $one['key'] }}" wire:click="useFix('{{ $one['work'] }}', drawnCheck())" wire:loading.attr="disabled" wire:target="fix,tidy,undoFix,useFix" :disabled="$busyFix !== ''"><x-bs-admin::icon name="ri-check" :class="$sm" /><span>{{ __('entries.upgrade_ai.keep') }}<span class="sr-only">: {{ $one['label'] }}</span></span></x-bs-admin::button>
        @endif
    </div>
@endif
