@props(['url', 'color' => 'primary', 'align' => 'center'])
{{-- The framework's button (a mail with no website, or an error) drawn like the website's own (brand-button), in the framework's colours. --}}
<x-mail::brand-button :url="$url" :color="match ($color) { 'success', 'green' => '#16a34a', 'error', 'red' => '#dc2626', default => '#18181b' }" :align="$align">{!! $slot !!}</x-mail::brand-button>
