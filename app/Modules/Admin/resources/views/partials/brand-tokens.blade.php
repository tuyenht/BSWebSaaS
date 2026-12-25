{{--
    The platform's admin brand colour as ONE :root block (AdminBrandColor, from the table in
    resources/admin-brands.json), over the build-time defaults of app.css @theme. A <style> block,
    never a style attribute on <html>: an inline style would beat the dark scheme's own values.
    Every value is a #rrggbb colour checked by AdminBrandColor; the admin planes carry no CSP.
    With `navigates` (a layout left by wire:navigate) the block differs on every page: a page change
    keeps the styles already in the head and adds only a block it does not hold, so a colour chosen
    again would otherwise stay under the one that came between.
--}}
<style>:root{@foreach (($brandTokens ?? []) as $name => $value)--{{ $name }}:{{ $value }};@endforeach}@if ($navigates ?? false)/*{{ \Illuminate\Support\Str::random(8) }}*/@endif</style>
