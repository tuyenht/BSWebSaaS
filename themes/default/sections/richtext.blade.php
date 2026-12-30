@php
    $sfParagraphs = array_map(
        static fn (mixed $sfParagraph) => \App\Modules\Theme\Components\SectionText::marked(is_scalar($sfParagraph) ? (string) $sfParagraph : ''),
        (array) ($props['paragraphs'] ?? []),
    );
@endphp<section class="richtext">
    @if (! empty($props['heading']))
        <h2>{{ $props['heading'] }}</h2>
    @endif
    @if (! is_string($props['html'] ?? null))@foreach ($sfParagraphs as $paragraph)
        <p>{{ $paragraph }}</p>
    @endforeach
@else
{{-- Cleaned on every write and prepared for printing by BlockRenderer (RichHtml), like the formatted-text block's. --}}
{!! trim($props['html']) !!}
@endif
</section>
