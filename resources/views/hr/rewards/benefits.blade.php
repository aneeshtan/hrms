@php use App\Models\HrBenefit; @endphp
<x-layouts.app title="Allowances and benefits">
    @include('hr.rewards.partials.top', ['heading' => 'Allowances and benefits', 'intro' => 'The catalogue of allowances and benefits, who each is for, and who is enrolled. A person is enrolled only when their country and grade fit the benefit. Opening this page is recorded in the audit log.'])

    <div class="card" id="catalogue">
        <h2>Catalogue ({{ $benefits->count() }})</h2>
        @forelse ($benefits as $benefit)
            <details>
                <summary>
                    {{ $benefit->name }}
                    <span class="meta">{{ $benefit->country ?? 'Every country' }} · grades {{ $benefit->gradeFrom?->code ?? 'any' }} to {{ $benefit->gradeTo?->code ?? 'any' }} ·
                        {{ $benefit->amount === null ? 'amount varies' : ($benefit->is_limit ? 'up to ' : '').$benefit->currency.' '.number_format((float) $benefit->amount, 2) }} · {{ strtolower(HrBenefit::FREQUENCIES[$benefit->frequency] ?? $benefit->frequency) }} · {{ $benefit->enrolments_count }} enrolled</span>
                    @unless ($benefit->is_active) <span class="pill pill-gray">No longer offered</span>@endunless
                </summary>
                <form method="POST" action="{{ route('hr.rewards.benefits.update', $benefit) }}">
                    @csrf @method('PUT')
                    @include('hr.rewards.partials.benefit-fields', ['benefit' => $benefit, 'key' => 'benefit-'.$benefit->id])
                    <button type="submit" class="primary">Save</button>
                </form>
            </details>
        @empty
            <p class="muted">The catalogue is empty.</p>
        @endforelse
        <details class="hr-action" @if ($benefits->isEmpty()) open @endif>
            <summary>Add an allowance or benefit</summary>
            <form method="POST" action="{{ route('hr.rewards.benefits.store') }}">
                @csrf
                @include('hr.rewards.partials.benefit-fields', ['benefit' => null, 'key' => 'benefit-new'])
                <button type="submit" class="primary">Add to the catalogue</button>
            </form>
        </details>
    </div>

    <div class="card" id="enrolments">
        <h2>Enrolled now ({{ $enrolments->total() }})</h2>
        @if ($enrolments->isEmpty())
            <p class="muted">Nobody is enrolled.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Benefit</th><th>Amount</th><th>From</th><th>Until</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($enrolments as $enrolment)
                            <tr>
                                <td>{{ $enrolment->user?->name }}</td>
                                <td>{{ $enrolment->benefit?->name }}</td>
                                <td>{{ $enrolment->amount === null ? '—' : $enrolment->currency.' '.number_format((float) $enrolment->amount, 2) }}</td>
                                <td>{{ $enrolment->starts_on->format('j M Y') }}</td>
                                <td>{{ $enrolment->ends_on?->format('j M Y') ?? '—' }}</td>
                                <td>
                                    <details class="hr-action">
                                        <summary>End</summary>
                                        <form method="POST" action="{{ route('hr.rewards.enrolments.end', $enrolment) }}">
                                            @csrf @method('PUT')
                                            <div class="fields"><div class="field"><label for="end-{{ $enrolment->id }}">Last day</label><input id="end-{{ $enrolment->id }}" name="ends_on" type="date" required></div></div>
                                            <button type="submit">End enrolment</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @include('hr.rewards.partials.pager', ['rows' => $enrolments])
            </div>
        @endif
        <details class="hr-action">
            <summary>Enrol someone</summary>
            <form method="POST" action="{{ route('hr.rewards.enrolments.store') }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="enrol-member">Person</label>
                        <select id="enrol-member" name="member" required>
                            @foreach ($staff as $member)<option value="{{ $member->id }}">{{ $member->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="enrol-benefit">Benefit</label>
                        <select id="enrol-benefit" name="benefit_id" required>
                            @foreach ($benefits->where('is_active', true) as $benefit)<option value="{{ $benefit->id }}">{{ $benefit->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field"><label for="enrol-amount">Amount (for a fixed benefit, its own amount is used)</label><x-hr.money-input id="enrol-amount" name="amount" :currency="null" /></div>
                    <div class="field"><label for="enrol-from">From</label><input id="enrol-from" name="starts_on" type="date" required></div>
                    <div class="field"><label for="enrol-note">Note (optional)</label><input id="enrol-note" name="note" maxlength="200"></div>
                </div>
                <button type="submit" class="primary">Enrol</button>
            </form>
        </details>
    </div>
</x-layouts.app>
