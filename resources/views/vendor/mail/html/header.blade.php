@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ app(\App\Branding\Branding::class)->appIconUrl() }}" class="logo" width="32" height="32" alt="">
<span class="brand">{!! $slot !!}</span>
</a>
</td>
</tr>
