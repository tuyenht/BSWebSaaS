{{-- The framework's footer, with Outlook on Windows's ghost table (it ignores max-width): a fixed 570px there. --}}
<tr>
<td>
<!--[if mso]><table role="presentation" width="570" align="center" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
<table class="footer" align="center" width="570" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="content-cell" align="center">
{{ Illuminate\Mail\Markdown::parse($slot) }}
</td>
</tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
