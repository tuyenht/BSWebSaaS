{{-- The block rows of «Trình dựng» (design 07), shared by the content editor and the reusable block
     editor: the host draws them with EditsBlockList and gives $blocks, $kinds, $schemas, $looks,
     $blockImageUrls, $openBlock, $rowButton, $askDelete, $error, $localeLabel and $unit, and
     may give $emptyText for an empty list. A host that gives $refs (what each placed shared block says, by
     ulid; absent = deleted) draws a shared block placed in the layout (reusable_ref, board 27) with
     shared-block-card; any other host keeps its plain row. A host that gives $opensBuilder (the content
     editor, board 07) has no form under a row: «Sửa nội dung» opens «Trình dựng» with that block chosen. --}}
@error('blocks') <p class="{{ $error }} m-0">{{ $message }}</p> @enderror
@if ($blocks === [])
    <p class="m-0 rounded-md border border-border bg-surface-muted p-4 text-center text-small text-text-muted">{{ $emptyText ?? __('entries.ed.builder_none') }}</p>
@endif
{{-- One row per block (design 07): glyph, name and a glimpse, kind chip, «Sửa nội dung»
     (its content form opens under the row, one at a time) and «Xóa khối». Order changes
     with the form's «Lên trên» / «Xuống dưới»: there is no drag reordering yet. --}}
<ol class="m-0 flex list-none flex-col gap-2 p-0">
    @foreach ($blocks as $i => $block)
        @if (isset($refs) && \App\Modules\Theme\Components\BlockReference::is($block))
            @include('admin::livewire.entries.partials.shared-block-card', ['i' => (int) $i, 'last' => count($blocks) - 1])
            @continue
        @endif
        @php
            $i = (int) $i;
            $kind = $kinds[$block['type']] ?? \App\Modules\Admin\Support\BlockKinds::of($block['type']);
            $peek = \App\Modules\Admin\Support\BlockKinds::preview($block['props']);
            $hidden = \App\Modules\Theme\Components\HiddenBlocks::is($block);
        @endphp
        <li wire:key="block-{{ $i }}" @class(['min-w-0 rounded-lg border border-border', 'bg-surface' => ! $hidden, 'border-dashed bg-surface-hover' => $hidden])@if ($hidden) data-block-hidden @endif>
            <div class="flex min-w-0 items-center gap-3 px-3.5 py-2.5">
                <span class="inline-flex size-9 shrink-0 items-center justify-center rounded-md {{ $kind['tint'] }}{{ $hidden ? ' opacity-50' : '' }}" aria-hidden="true">
                    <x-bs-admin::icon :name="$kind['icon']" class="size-5" />
                </span>
                <span class="flex min-w-0 flex-1 flex-col">
                    <span class="text-small font-semibold text-text-strong">{{ $kind['label'] }}</span>
                    @if ($peek !== '')
                        <span class="truncate text-caption text-text-muted">{{ $peek }}</span>
                    @endif
                    @if ($hidden)
                        @include('admin::livewire.entries.partials.hidden-line', ['text' => __('entries.pb.hidden_tag')])
                    @endif
                </span>
                <span class="hidden shrink-0 rounded-sm px-2 py-0.5 text-caption font-semibold whitespace-nowrap sm:inline {{ $kind['tint'] }}">{{ $kind['chip'] }}</span>
                @if ($opensBuilder ?? false)
                    <button type="button" class="{{ $rowButton }}" title="{{ __('entries.ed.block_edit') }}" aria-label="{{ __('entries.ed.block_edit') }}: {{ $kind['label'] }}"
                            x-on:click="$dispatch('bs-builder-open', { opener: $el, sel: {{ $i }} })" data-block-edit="{{ $i }}">
                        <x-bs-admin::icon name="ri-pencil" class="size-4" />
                    </button>
                @else
                    <button type="button" class="{{ $rowButton }}" title="{{ __('entries.ed.block_edit') }}" aria-label="{{ __('entries.ed.block_edit') }}: {{ $kind['label'] }}"
                            aria-controls="block-form-{{ $i }}" aria-expanded="{{ $openBlock === $i ? 'true' : 'false' }}"
                            x-on:click="openBlock = openBlock === {{ $i }} ? null : {{ $i }}" x-bind:aria-expanded="openBlock === {{ $i }} ? 'true' : 'false'">
                        <x-bs-admin::icon name="ri-pencil" class="size-4" />
                    </button>
                @endif
                <button type="button" class="{{ $rowButton }} hover:border-danger-text hover:text-danger-text"
                        x-on:click="{{ $askDelete(__('entries.ed.del_block_text', ['lang' => $localeLabel, 'unit' => mb_strtolower($unit)])) }}.then(ok => ok && $wire.removeBlock({{ $i }}))"
                        title="{{ __('entries.ed.block_remove') }}" aria-label="{{ __('entries.ed.block_remove') }}: {{ $kind['label'] }}">
                    <x-bs-admin::icon name="ri-delete-bin" class="size-4" />
                </button>
            </div>
            @unless ($opensBuilder ?? false)
                <div id="block-form-{{ $i }}" class="flex min-w-0 flex-col gap-3 border-t border-border px-3.5 py-3"
                     x-show="openBlock === {{ $i }}" @if ($openBlock !== $i) style="display: none" @endif>
                    @include('admin::livewire.entries.partials.builder.block-form')
                </div>
            @endunless
        </li>
    @endforeach
</ol>
