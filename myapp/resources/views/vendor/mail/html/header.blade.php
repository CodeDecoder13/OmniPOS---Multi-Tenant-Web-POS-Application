@props(['url'])
<tr>
<td class="header" style="background: linear-gradient(135deg, {{ config('brand.color') }} 0%, {{ config('brand.color_mid') }} 50%, {{ config('brand.color_light') }} 100%); padding: 30px 0; text-align: center;">
<a href="{{ $url }}" style="display: inline-block; text-decoration: none; color: #ffffff;">
<table cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;" role="presentation">
<tr>
<td style="vertical-align: middle;">
<span style="color: #ffffff; font-size: 24px; font-weight: 700; letter-spacing: -0.5px;">{{ config('brand.name') }}</span>
</td>
</tr>
</table>
</a>
</td>
</tr>
