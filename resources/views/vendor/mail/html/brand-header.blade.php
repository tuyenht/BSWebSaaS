@props(['brand'])
{{-- A website's mail opens like the system's own: its logo (its name in bold when it has none) centred above the card, linked to its website. --}}
@php($url = $brand['url'] !== '' ? $brand['url'] : null)
<tr>
<td class="header">
@if ($url !== null)<a href="{{ $url }}" target="_blank" rel="noopener" style="display:inline-block;">@endif
@if ($brand['logo'] !== null)
<img src="{{ $brand['logo']['url'] }}" width="{{ $brand['logo']['width'] }}" height="{{ $brand['logo']['height'] }}" alt="{{ $brand['name'] }}" style="display:block;margin:0 auto;border:0;height:{{ $brand['logo']['height'] }}px;width:{{ $brand['logo']['width'] }}px;max-width:100%;">
@elseif ($brand['name'] !== '')
<span style="color:#18181b;font-size:19px;font-weight:bold;">{{ $brand['name'] }}</span>
@endif
@if ($url !== null)</a>@endif
</td>
</tr>
