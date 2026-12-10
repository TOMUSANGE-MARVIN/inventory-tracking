<tr>
<td class="header" style="background-color: {{ \App\Models\Setting::first()?->mail_styles['primary_color'] ?? '#2563eb' }};">
<a href="{{ $url }}" style="display: inline-block;">
{{ $slot }}
</a>
</td>
</tr>
