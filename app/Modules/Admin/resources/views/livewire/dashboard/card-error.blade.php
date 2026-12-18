{{--
    A dashboard card whose read failed: plain words and "Thử lại" (the next render reads it again).
    While the retry runs, the card shows a skeleton in place of the message; the message and the
    button are only hidden from sight then (sr-only), so the focus stays on "Thử lại". How the
    retry went is said by the screen's shared toast (Dashboard::afterRetry): read again, the focus
    moves to the card's heading; still failing, the toast says so and stays until closed.
    A figure card passes its own words ($message), padding ($pad: it draws its label above) and
    $figure, for the board's figure skeleton (label, number, line) with «Đang tải …» said once.
--}}
<div class="{{ $pad ?? 'p-4' }}">
    <div wire:loading.class="sr-only" wire:target="retry('{{ $card }}')" class="flex flex-col items-start gap-2.5 py-2">
        <p role="alert" class="flex items-start gap-1.5 text-small leading-normal text-danger-text">
            <x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-ic shrink-0" />
            <span>{{ $message ?? __('dash.card_error') }}</span>
        </p>
        <x-bs-admin::button variant="outline" color="neutral" wire:click="retry('{{ $card }}')" wire:loading.attr="aria-disabled" wire:target="retry('{{ $card }}')" class="max-w-full shrink-0">
            <x-bs-admin::icon name="ri-refresh" class="size-ic" /><span>{{ __('dash.retry') }}</span>
        </x-bs-admin::button>
    </div>
    @if ($figure ?? false)
        {{-- A figure card's skeleton (board 02): its label, its number and its line, and «Đang tải …» said once. --}}
        <div wire:loading.flex wire:target="retry('{{ $card }}')" aria-busy="true" class="flex-col items-start gap-1.5 py-2">
            <x-bs-admin::sr-live>{{ __('dash.m_loading', ['label' => $label]) }}</x-bs-admin::sr-live>
            <span aria-hidden="true" class="h-3.5 w-3/5 animate-pulse rounded bg-surface-hover"></span>
            <span aria-hidden="true" class="h-[1.875rem] w-[45%] animate-pulse rounded bg-surface-hover"></span>
            <span aria-hidden="true" class="h-3 w-4/5 animate-pulse rounded bg-surface-hover"></span>
        </div>
    @else
        <div wire:loading.flex wire:target="retry('{{ $card }}')" aria-hidden="true" class="flex-col gap-2.5">
            <span class="h-[1.125rem] w-1/2 animate-pulse rounded bg-surface-hover"></span>
            <span class="h-3.5 w-[90%] animate-pulse rounded bg-surface-hover"></span>
            <span class="h-3.5 w-3/4 animate-pulse rounded bg-surface-hover"></span>
        </div>
    @endif
</div>
