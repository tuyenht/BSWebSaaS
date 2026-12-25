{{-- $text, whose parts are set apart by « · », each part kept on one line where it fits: a line breaks between two parts first. --}}
@foreach (explode(' · ', $text) as $part)<span class="inline-block">{{ $part }}@unless ($loop->last) ·@endunless</span> @endforeach
