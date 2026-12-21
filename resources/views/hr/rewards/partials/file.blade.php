{{-- Added to the staff file page: the person's allowances and benefits, job description and their increment,
     promotion and bonus letters. Shown to HR and the person only, never to their manager. Amounts only to the person and
     to whoever sees their pay (Pay::canSee). Expects $person, $own, $manages, $seesAll. --}}
@if ($own || $manages)
    @php
        $rewardBenefits = app(\App\Hr\Rewards\Benefits::class)->of($person);
        $rewardLetters = app(\App\Hr\Rewards\RewardLetters::class)->issuedTo($person);
        $rewardJdId = \App\Models\EmployeeProfile::query()->where('user_id', $person->id)->value('jd_id');
        $rewardJd = $rewardJdId === null ? null : \App\Models\HrJobDescription::query()->with('suggestedGrade:id,code')->find($rewardJdId);
    @endphp
    <div class="card" id="benefits">
        <h2>Allowances and benefits</h2>
        <p class="meta">{{ $own ? 'Only you and HR see this.' : 'Only HR and '.$person->name.' see this.' }}@if ($manages) Kept on <a href="{{ route('hr.rewards.benefits') }}">Allowances and benefits</a>.@endif</p>
        @if ($rewardBenefits->isEmpty())
            <p class="muted">{{ $own ? 'You are' : $person->name.' is' }} not enrolled in any allowance or benefit.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Benefit</th>@if ($own || $seesAll)<th>Amount</th>@endif<th>How often</th><th>From</th><th>Until</th></tr></thead>
                    <tbody>
                        @foreach ($rewardBenefits as $enrolment)
                            <tr>
                                <td>{{ $enrolment->benefit?->name }}</td>
                                @if ($own || $seesAll)
                                    <td>{{ $enrolment->amount === null ? '—' : $enrolment->currency.' '.number_format((float) $enrolment->amount, 2) }}</td>
                                @endif
                                <td>{{ \App\Models\HrBenefit::FREQUENCIES[$enrolment->benefit?->frequency] ?? '—' }}</td>
                                <td>{{ $enrolment->starts_on->format('j M Y') }}</td>
                                <td>{{ $enrolment->ends_on?->format('j M Y') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @unless ($own || $seesAll)
                <p class="meta">Amounts are shown to HR whose access includes pay.</p>
            @endunless
        @endif
        @if ($rewardJd)
            <h3>Job description: {{ $rewardJd->title }}</h3>
            <p class="meta">{{ $rewardJd->points }} points{{ $rewardJd->suggestedGrade ? ', grade '.$rewardJd->suggestedGrade->code : '' }}.</p>
            <details><summary>Read it</summary><p style="white-space:pre-line">{{ $rewardJd->body }}</p></details>
        @endif
    </div>

    <div class="card" id="reward-letters">
        <h2>Increment, promotion and bonus letters</h2>
        @forelse ($rewardLetters as $letter)
            <p>{{ $letter->kindLabel() }} {{ $letter->reference }}, issued {{ $letter->issued_at?->format('j M Y') }} · <a href="{{ route('hr.rewards.letters.download', $letter) }}">Download</a></p>
        @empty
            <p class="muted">No letters yet.</p>
        @endforelse
    </div>
@endif
