{{-- The box under an about block's picture (board 27): the frame's shape and corners as rows of buttons, and
     where the picture's description comes from. Drawn only with a picture chosen. Takes $i, $block, $fgSchema
     and $idp from block-form. --}}
<div class="flex min-w-0 flex-col gap-2 rounded-md border border-border bg-surface-muted p-2.5">
    @foreach (\App\Modules\Admin\Support\Builder\LookRows::frame((string) ($block['type'] ?? ''), $fgSchema, is_array($block['props'] ?? null) ? $block['props'] : []) as $row)
        @include('admin::livewire.entries.partials.look-choice', ['row' => $row])
    @endforeach
    <p class="m-0 text-caption text-text-muted">{{ __('entries.pb.frame_alt') }}</p>
</div>
