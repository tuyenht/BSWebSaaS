{{-- One step of «Làm tiếp» that names support: `text` has «:contact» where the phone, the Zalo and the
     email go, each only when the platform has one. With none the sentence stands without them. --}}
@php
    $s = \App\Modules\Admin\Errors\SupportChannels::all();
    $ways = array_values(array_filter([
        [$s['tel'], $s['phone']],
        [$s['zaloHref'], $s['zalo'] === '' ? '' : __('errors.zalo', ['zalo' => $s['zalo']])],
        [$s['mailto'], $s['email']],
    ], static fn (array $way): bool => $way[0] !== ''));
    [$before, $after] = [...explode(':contact', $ways === [] ? (string) preg_replace('/\s*[(（]?:contact[)）]?/u', '', $text) : $text, 2), ''];
@endphp
<li>{{ $before }}@foreach ($ways as [$href, $label])@if (! $loop->first), @endif<a href="{{ $href }}">{{ $label }}</a>@endforeach{{ $after }}</li>
