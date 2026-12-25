@php
    // The step's note and its one main button; what it costs is named before it is pressed. What spends words names
    // the state it is pressed at.
    use App\Modules\Admin\Support\Ai\AiSeoRun;

    $n = AiSeoRun::number(...);
    $main = match (true) {
        $step === 'brief' => ['start(drawn())', 'ri-list-check-2', __('entries.write_ai.make_outline'), __('entries.write_ai.foot_brief', ['outline' => $n($outlinePrice), 'total' => $n($price)])],
        $step === 'outline' && $order !== [] && $editable => ['write(drawn())', 'ri-sparkling-2', __('entries.write_ai.write_all', ['n' => count($order)]), __('entries.write_ai.foot_outline', ['words' => $n($words), 'price' => $n($price), 'per' => $n($perWord), 'rows' => count($order)])],
        $step === 'draft' && ! $active && ($held ?? []) !== [] => ['insert', 'ri-arrow-left-down-line', __('entries.write_ai.insert'), match (true) {
            $handed !== null => __('entries.write_ai.inserting'),
            $inserted !== [] => __('entries.write_ai.inserted', ['parts' => implode(', ', array_map(fn (string $part): string => mb_strtolower(__('entries.write_ai.part_'.$part)), $inserted))]),
            $done < $all => __('entries.write_ai.foot_part', ['done' => $done, 'all' => $all]),
            default => __('entries.write_ai.foot_draft'),
        }],
        default => null,
    };
@endphp
@if ($main !== null)
    <div class="flex shrink-0 flex-wrap items-center gap-2.5 border-t border-border bg-surface px-3 pt-2.5 pb-[max(0.625rem,env(safe-area-inset-bottom))] min-[600px]:px-4">
        @if ($step === 'draft')
            <x-bs-admin::button variant="ghost" color="neutral" size="sm" x-on:click="$wire.pick = $wire.pick.length > 0 ? [] : {{ \Illuminate\Support\Js::from($held) }}">
                <span x-show="$wire.pick.length > 0">{{ __('entries.write_ai.pick_clear') }}</span><span x-show="$wire.pick.length === 0" x-cloak>{{ __('entries.write_ai.pick_all') }}</span>
            </x-bs-admin::button>
        @endif
        <div class="flex min-w-0 flex-[1_1_14rem] flex-col gap-0.5 text-caption text-text-muted">
            @if ($step === 'draft' && $handed !== null)
                {{-- the editor answers in a moment; when nothing comes back, that is said, and the button may be pressed again; what came in is read out by the editor's own message --}}
                <div data-aw-foot data-aw-handed wire:key="aw-handed-{{ $handed['no'] }}" x-data="{ lost: false, timer: null, init() { this.timer = setTimeout(() => { this.lost = true; }, 10000); }, destroy() { clearTimeout(this.timer); } }">
                    <span x-show="! lost">{{ $main[3] }}</span><span x-show="lost" x-cloak class="font-medium text-warning-text">{{ __('entries.write_ai.insert_lost') }}</span>
                    <x-bs-admin::sr-live x-text="lost ? {{ \Illuminate\Support\Js::from(__('entries.write_ai.insert_lost')) }} : ''" />
                </div>
            @else
                <span data-aw-foot wire:key="aw-foot-said" @if ($step !== 'draft') aria-hidden="true" @endif>{{ $main[3] }}</span>
            @endif
            {{-- what the next press costs, read out as it changes; what a draft put in is read out by the editor's own message --}}
            <x-bs-admin::sr-live data-aw-foot-live wire:key="aw-foot-live">{{ $step === 'draft' ? '' : $main[3] }}</x-bs-admin::sr-live>
            <span class="max-[599.98px]:hidden any-pointer-coarse:hidden">{{ __('entries.write_ai.keys') }}</span>
        </div>
        {{-- keyed by what it does: a button that turned into another one under the finger is not pressed --}}
        <x-bs-admin::button data-aw-main wire:key="aw-main-{{ $step }}" class="max-[599.98px]:w-full" wire:click="{{ $main[0] }}" wire:loading.attr="disabled" wire:target="start,write,insert,runStep">
            <x-bs-admin::icon :name="$main[1]" class="size-(--icon-sm) shrink-0" wire:loading.remove wire:target="start,write,insert,runStep" />
            <x-bs-admin::icon name="ri-loader-4" class="size-(--icon-sm) shrink-0 animate-spin motion-reduce:animate-none" wire:loading wire:target="start,write,insert,runStep" />{{ $main[2] }}
        </x-bs-admin::button>
    </div>
@endif
