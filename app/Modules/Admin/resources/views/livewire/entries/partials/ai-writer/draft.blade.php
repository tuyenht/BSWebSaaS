@php
    // The draft: what each row holds, and what the job does. Every text stands as the AI or the customer
    // wrote it, so all of it, the addresses too, is printed escaped and never as a link.
    $all = count($draft['rows']);
    $done = count(array_filter(array_column($draft['rows'], 'written')));
    $status = $draft['status'];
    $texts = static function (array $block): array {
        unset($block['kind']);
        $found = [];
        array_walk_recursive($block, static function (mixed $text) use (&$found): void {
            if (is_string($text) && $text !== '') {
                $found[] = $text;
            }
        });

        return $found;
    };
@endphp
<x-bs-admin::job-card :tone="['done' => 'done', 'failed' => 'warn', 'stopped' => 'info'][$status] ?? 'wait'" :spin="$active"
                      :icon="['done' => 'ri-check-double', 'failed' => 'ri-error-warning', 'stopped' => 'ri-close-circle'][$status] ?? 'ri-loader-4'" data-aw-job="{{ $status }}">
    <div class="text-small font-semibold text-text-strong">{{ __('entries.write_ai.job_'.($active ? 'running' : $status), ['done' => $done, 'all' => $all]) }}</div>
    <div class="text-caption text-text-muted">{{ $draft['message'] !== '' ? $draft['message'] : ($busy ? __('entries.write_ai.card_busy') : ($active ? __('entries.write_ai.card_outlining_text') : '')) }}</div>
    <x-slot:actions>
        @if ($active)
            <x-bs-admin::button variant="outline" color="neutral" wire:click="stop"><x-bs-admin::icon name="ri-close" class="size-(--icon-sm) shrink-0" />{{ __('entries.write_ai.stop_rest') }}</x-bs-admin::button>
        @elseif ($status !== 'done')
            <x-bs-admin::button wire:click="goOn" wire:loading.attr="disabled" wire:target="goOn" title="{{ __('entries.write_ai.go_on_tip', ['n' => $all - $done, 'price' => \App\Modules\Admin\Support\Ai\AiSeoRun::number($draft['estimate'])]) }}"><x-bs-admin::icon name="ri-refresh" class="size-(--icon-sm) shrink-0" />{{ __('entries.write_ai.go_on') }}</x-bs-admin::button>
        @endif
    </x-slot:actions>
</x-bs-admin::job-card>
@foreach ($draft['rows'] as $i => $row)
    @if ($row['written'])
        <section wire:key="aw-text-{{ $i }}" data-aw-text="{{ $i }}" class="flex flex-col gap-2 text-small text-text [overflow-wrap:anywhere]">
            <h3 class="m-0 text-body font-semibold text-text-strong">{{ $row['heading'] }}</h3>
            @foreach ($row['blocks'] as $block)
                @foreach ($texts($block) as $text)<p class="m-0">{{ $text }}</p>@endforeach
            @endforeach
        </section>
    @endif
@endforeach
