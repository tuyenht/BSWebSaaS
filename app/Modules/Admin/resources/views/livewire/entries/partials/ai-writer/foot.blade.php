@php
    // The step's note and its one main button; what it costs is named before it is pressed.
    use App\Modules\Admin\Support\Ai\AiSeoRun;

    $n = AiSeoRun::number(...);
    $main = match (true) {
        $step === 'brief' => ['start', 'ri-list-check-2', __('entries.write_ai.make_outline'), __('entries.write_ai.foot_brief', ['outline' => $n($outlinePrice), 'total' => $n($price)])],
        $step === 'outline' && $order !== [] && $editable => ['write', 'ri-sparkling-2', __('entries.write_ai.write_all', ['n' => count($order)]), __('entries.write_ai.foot_outline', ['words' => $n($words), 'price' => $n($price), 'per' => $n($perWord), 'rows' => count($order)])],
        default => null,
    };
@endphp
@if ($main !== null)
    <div class="flex shrink-0 flex-wrap items-center gap-2.5 border-t border-border bg-surface px-3 pt-2.5 pb-[max(0.625rem,env(safe-area-inset-bottom))] min-[600px]:px-4">
        <span class="flex min-w-0 flex-[1_1_14rem] flex-col gap-0.5 text-caption text-text-muted">
            <span data-aw-foot>{{ $main[3] }}</span>
            <span class="max-[599.98px]:hidden any-pointer-coarse:hidden">{{ __('entries.write_ai.keys') }}</span>
        </span>
        <x-bs-admin::button data-aw-main class="max-[599.98px]:w-full" wire:click="{{ $main[0] }}" wire:loading.attr="disabled" wire:target="start,write,runStep">
            <x-bs-admin::icon :name="$main[1]" class="size-(--icon-sm) shrink-0" wire:loading.remove wire:target="start,write,runStep" />
            <x-bs-admin::icon name="ri-loader-4" class="size-(--icon-sm) shrink-0 animate-spin motion-reduce:animate-none" wire:loading wire:target="start,write,runStep" />{{ $main[2] }}
        </x-bs-admin::button>
    </div>
@endif
