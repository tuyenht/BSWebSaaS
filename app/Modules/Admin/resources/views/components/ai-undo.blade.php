{{-- «Hoàn tác bản AI» at a field of the post editor «Trợ lý viết bài» filled (Editor::undoAiInsert): `part` is the field
     (title · excerpt · body), `to` the id of what takes the focus, as this button goes away. The second click of
     a double click is no press of its own: it would find nothing left to undo. --}}
@props(['part', 'to'])
<x-bs-admin::button variant="outline" color="neutral" size="sm" data-ai-undo="{{ $part }}" :title="__('entries.write_ai.undo_tip')" wire:key="ai-undo-{{ $part }}"
                    x-on:click="$event.detail > 1 || $wire.undoAiInsert('{{ $part }}').then(() => document.getElementById('{{ $to }}')?.focus())" {{ $attributes }}><x-bs-admin::icon name="ri-arrow-go-back" class="size-(--icon-sm) shrink-0 text-text-muted" />{{ __('entries.seo_ai.undo') }}<span class="sr-only">: {{ __('entries.write_ai.part_'.$part) }}</span></x-bs-admin::button>
