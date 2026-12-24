{{-- The screen's one question at a time (Index::dialogView), also over the clean-up list under its locked card. --}}
@if ($dialog !== null)
    <x-bs-admin::confirm-dialog model="asking" :title="$dialog['title']" :icon="$dialog['icon']" :danger="$dialog['danger']" :ok="$dialog['ok']"
        confirm="confirmAsk" cancel="cancelAsk" :cancel-label="$dialog['cancel']" :ok-icon="$dialog['icon']">
        @foreach ($dialog['lines'] as $line)
            <x-bs-admin::confirm-line icon="ri-information">{{ $line }}</x-bs-admin::confirm-line>
        @endforeach
    </x-bs-admin::confirm-dialog>
@endif
