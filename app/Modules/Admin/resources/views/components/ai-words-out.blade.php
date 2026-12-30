@props([
    // whether this member may buy AI words (Support\Ai\AiWordsShort::mayBuy)
    'may' => false,
    // the page that sells them; null: this member gets no link
    'url' => null,
    // the sentence without a link, when the editor says its own; null: the shared one
    'text' => null,
])
@php
    // No AI word left: said on the page itself, under the language bar and under the Google card's button, not
    // only in a tooltip. The sentence with a link is cut at its `:buy` so that both translated parts are escaped.
    [$before, $after] = $url === null
        ? [$text ?? \App\Modules\Admin\Support\Ai\AiWordsShort::out($may), '']
        : array_pad(explode(':buy', __('entries.ai.out_buy'), 2), 2, '');
@endphp
<p {{ $attributes->class('m-0 flex items-start gap-1.5 border-t border-dashed border-border px-3 pt-1.5 pb-2 text-caption leading-[1.55] text-danger-text') }} role="status" data-ai-words-out><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-(--icon-sm) shrink-0" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ $before }}@if ($url !== null)<a href="{{ $url }}" wire:navigate class="font-semibold underline underline-offset-2">{{ __('entries.ai.out_buy_link') }}</a>{{ $after }}@endif</span></p>
