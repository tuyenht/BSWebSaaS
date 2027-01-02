{{-- The company's own lines ($rwLines: RowsView), one under another. --}}
<ul class="sf-rw__lines" role="list">
    @foreach ($rwLines as $rwLine)
    <li>@if ($rwLine['name'])<strong>{{ $rwLine['text'] }}</strong>@else{{ $rwLine['label'] !== null ? $rwLine['label'].': ' : '' }}@if ($rwLine['href'] !== null)<a class="sf-rw__inline" href="{{ $rwLine['href'] }}"@if (str_starts_with($rwLine['href'], 'tel:')) dir="ltr"@endif>{{ $rwLine['text'] }}</a>@else{{ $rwLine['text'] }}@endif @endif</li>
    @endforeach
</ul>
