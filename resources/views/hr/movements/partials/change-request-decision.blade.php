{{-- One change request with what is proposed and the buttons to decide it. $item is the request and its lines;
     $from is "centre" on HR Centre, where a manager decides. --}}
@php $asked = $item['request']; @endphp
<p><strong>{{ $asked->user?->name }}: {{ \App\Models\EmployeeChangeRequest::KINDS[$asked->kind] ?? $asked->kind }}</strong> <span class="meta">asked on {{ $asked->created_at->format('j M Y') }}</span></p>
<div class="scroll">
    <table>
        <thead><tr><th>What</th><th>Proposed</th></tr></thead>
        <tbody>
            @foreach ($item['lines'] as $line)
                <tr><th scope="row">{{ $line['label'] }}</th><td>{{ $line['value'] }}</td></tr>
            @endforeach
        </tbody>
    </table>
</div>
@if ($item['blocked'] !== null)
    <p class="meta">{{ $item['blocked'] }}</p>
@else
    <form method="POST" action="{{ route('hr.change-requests.decide', $asked) }}" data-confirm="Approve this and update {{ $asked->user?->name }}'s file?">
        @csrf @method('PUT')
        <input type="hidden" name="action" value="approve">
        <input type="hidden" name="from" value="{{ $from }}">
        <button type="submit" class="primary">Approve and update the file</button>
    </form>
    <details class="hr-action">
        <summary>Decline</summary>
        <form method="POST" action="{{ route('hr.change-requests.decide', $asked) }}">
            @csrf @method('PUT')
            <input type="hidden" name="action" value="decline">
            <input type="hidden" name="from" value="{{ $from }}">
            <div class="fields">
                <div class="field"><label for="cr-decline-{{ $asked->id }}">Why</label><input id="cr-decline-{{ $asked->id }}" name="note" maxlength="300" required></div>
            </div>
            <button type="submit">Decline request</button>
        </form>
    </details>
@endif
