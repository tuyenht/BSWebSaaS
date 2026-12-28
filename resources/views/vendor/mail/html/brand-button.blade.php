@props(['url', 'color', 'align' => 'center'])
{{-- The frame's button (Admin\Support\MailButton): white 16px bold words on the colour, darkened when white would not read on it at 4.5:1 (MailBrand::buttonFill); a VML shape for Outlook on Windows. Keep it on unbroken lines: the body is Markdown. --}}
@php($fill = \App\Modules\Admin\Support\MailBrand::buttonFill($color))
@php($label = html_entity_decode(strip_tags((string) $slot), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
<table class="action" align="{{ $align }}" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<!--{!! \App\Modules\Admin\Support\MailButton::vml($url, trim($label), $fill) !!}-->
<!--[if !mso]><!-->
<table border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td bgcolor="{{ $fill }}" style="{{ \App\Modules\Admin\Support\MailButton::cellStyle($fill) }}">
<a href="{{ $url }}" class="button" target="_blank" rel="noopener" style="{{ \App\Modules\Admin\Support\MailButton::linkStyle($fill) }}">{!! $slot !!}</a>
</td>
</tr>
</table>
<!--<![endif]-->
</td>
</tr>
</table>
