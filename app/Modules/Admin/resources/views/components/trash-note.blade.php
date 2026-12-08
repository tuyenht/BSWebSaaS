@props([
    'text',
])
{{-- The strip over a list's Trash tab (board 05 .ql-note trashNote, board 08): what happens to what is in
     it — gone for good after the list's days — and how to bring a record back. The list-note look of the
     page list's own note, with the clock. --}}
<div {{ $attributes->merge(['class' => 'list-note']) }} data-trash-note>
    <x-bs-admin::icon name="ri-time" class="list-note-i" />
    <span class="list-note-t">{{ $text }}</span>
</div>
