{{-- One movement as a block: who, what kind, from when, each change from → to, and the new pay when $row['pay'] is given. --}}
@php
    use App\Hr\Movements\History;
    use App\Models\EmployeeMovement;

    $movement = $row['movement'];
@endphp
<p>
    <strong>{{ $showPerson ?? true ? $movement->user?->name.': ' : '' }}{{ $movement->kindLabel() }}</strong>
    @if ($movement->isCorrection()) <span class="pill pill-amber">Correction</span>@endif
    from {{ $movement->effective_on->format('j M Y') }}
    @if ($movement->status === EmployeeMovement::APPROVED) <span class="pill pill-blue">Approved, not yet in effect</span>@endif
    <br>
    <span class="meta">
        {{ $movement->reason }}
        · Prepared by {{ $movement->maker?->name ?? 'someone no longer on record' }}@if ($movement->decider), approved by {{ $movement->decider->name }}@endif
    </span>
</p>
@if ($row['lines'] !== [] || $row['pay'] !== null || ! empty($row['payHidden']))
    <div class="scroll">
        <table>
            <thead><tr><th>What</th><th>From</th><th>To</th></tr></thead>
            <tbody>
                @foreach ($row['lines'] as $line)
                    <tr><th scope="row">{{ $line['label'] }}</th><td>{{ $line['from'] }}</td><td>{{ $line['to'] }}</td></tr>
                @endforeach
                @if ($row['pay'] !== null)
                    <tr><th scope="row">Pay</th><td>—</td><td>{{ History::payLine($row['pay']) }}</td></tr>
                @endif
                @if (! empty($row['payHidden']))
                    <tr><th scope="row">Pay</th><td>—</td><td>Changes too. Your HR access does not include this pay.</td></tr>
                @endif
            </tbody>
        </table>
    </div>
@endif
