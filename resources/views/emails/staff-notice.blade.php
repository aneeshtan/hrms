<x-mail::message>
<p class="eyebrow eyebrow-{{ $tone }}">{{ $eyebrow }}</p>

# {{ $headline }}

{{ $greeting }}

{{ $intro }}

@if ($details !== [])
<x-mail::details :rows="$details" />
@endif

@if ($note !== '')
<x-mail::panel>
**{{ $noteLabel }}**<br>
{!! nl2br(e(str_replace('[', '\[', $note))) !!}
</x-mail::panel>
@endif

<x-mail::button :url="$actionUrl" :color="match ($level) { 'success', 'error' => $level, default => 'primary' }">
{{ $actionText }}
</x-mail::button>

@if ($reason !== '')
<p class="reason">{{ $reason }}</p>
@endif

<x-slot:subcopy>
If the button does not open, copy this address into your browser: <span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>
</x-slot:subcopy>
</x-mail::message>
