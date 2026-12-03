@props(['rows'])
<table class="details" width="100%" cellpadding="0" cellspacing="0" role="presentation">
@foreach ($rows as [$label, $value])
<tr><td class="details-label" valign="top">{{ $label }}</td><td class="details-value" valign="top">{!! str_replace(["\r\n", "\r", "\n"], '<br>', e($value)) !!}</td></tr>
@endforeach
</table>
