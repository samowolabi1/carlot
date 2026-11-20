@props(['url'])
{{-- The CarYard logo at the top of every email (a PNG at a full URL: many mail apps block SVG and data URIs). --}}
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ \App\Domain\Support\Brand::logoUrl() }}" width="172" height="43" alt="{{ trim($slot) ?: 'CarYard' }}" style="display: block; width: 172px; max-width: 100%; height: auto; border: 0;">
</a>
</td>
</tr>
