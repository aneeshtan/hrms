@php
    use App\Hr\Rewards\CompReviews;
    use App\Models\HrCompReview;

    $pct = fn ($value): string => rtrim(rtrim(number_format((float) $value, 2), '0'), '.').'%';
    $mayFinalise = $review->isOpen() && $review->prepared_by !== $viewer->id;
@endphp
<x-layouts.app title="{{ $review->name }}">
    @include('hr.rewards.partials.top', ['heading' => $review->name, 'intro' => 'Proposed increases for '.$review->year.', new pay from '.$review->effective_on->format('j M Y').'. Opening this page is recorded in the audit log.'])

    <div class="card">
        <p>
            <span class="pill {{ $review->isFinalised() ? 'pill-green' : 'pill-amber' }}">{{ HrCompReview::STATUSES[$review->status] ?? $review->status }}</span>
            Last prepared by {{ $review->preparer?->name ?? '—' }}.@if ($review->isFinalised()) Finalised by {{ $review->finaliser?->name ?? '—' }} on {{ $review->finalised_at?->format('j M Y') }}.@endif
            Increase applied to {{ strtolower(HrCompReview::BASES[$review->basis] ?? $review->basis) }}. Inflation {{ $pct($review->inflation_pct) }}, promotion {{ $pct($review->promotion_pct) }}, managers may adjust by up to {{ rtrim(rtrim(number_format((float) $review->manager_points, 2), '0'), '.') }} points.
        </p>
        <h2>Budget</h2>
        @if ($budget === [])
            <p class="muted">Nobody is in the review.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Currency</th><th>People</th><th>Monthly payroll</th><th>Pool ({{ $pct($review->budget_pct) }})</th><th>Proposed spend a month</th><th>Left</th></tr></thead>
                    <tbody>
                        @foreach ($budget as $currency => $figures)
                            <tr>
                                <td>{{ $currency }}</td>
                                <td>{{ $figures['people'] }}</td>
                                <td>{{ number_format($figures['payroll'], 2) }}</td>
                                <td>{{ number_format($figures['pool'], 2) }}</td>
                                <td>{{ number_format($figures['spend'], 2) }}</td>
                                <td><span class="pill {{ $figures['spend'] > $figures['pool'] ? 'pill-red' : 'pill-green' }}">{{ number_format($figures['pool'] - $figures['spend'], 2) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if ($review->isOpen())
            @if ($mayFinalise)
                <form method="POST" action="{{ route('hr.rewards.reviews.finalise', $review) }}" data-confirm="Finalise {{ $review->name }}? Each increase becomes an approved pay change from {{ $review->effective_on->format('j M Y') }}, and the review no longer changes.">
                    @csrf
                    <button type="submit" class="primary">Finalise the review</button>
                </form>
            @else
                <p class="meta">You opened or last changed this review, so someone else in HR, or an administrator, finalises it.</p>
            @endif
        @else
            <p><a href="{{ route('hr.rewards.letters.index') }}#prepare">Prepare the increment and promotion letters</a></p>
        @endif
    </div>

    <div class="card" id="lines">
        <h2>People ({{ $lines->count() }})</h2>
        <p class="meta">Total = inflation + merit + correction + promotion + manager + HR. Increase and new gross are a month.</p>
        <div class="scroll">
            <table>
                <thead><tr><th>Name</th><th>Manager</th><th>Gross now</th><th>Rating</th><th>Compa-ratio</th><th>Inflation</th><th>Merit</th><th>Correction</th><th>Promotion</th><th>Manager</th><th>HR</th><th>Total</th><th>Increase</th><th>New gross</th>@if ($review->isOpen())<th></th>@endif</tr></thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr id="line-{{ $line->id }}">
                            <td>{{ $line->user?->name }}</td>
                            <td>{{ $line->manager?->name ?? '—' }}</td>
                            <td>{{ $line->currency }} {{ number_format($line->gross(), 2) }}</td>
                            <td>{{ $line->rating ?? '—' }}</td>
                            <td>{{ $line->compa_ratio === null ? '—' : number_format((float) $line->compa_ratio, 2) }}</td>
                            <td>{{ $pct($line->inflation_pct) }}</td>
                            <td>{{ $pct($line->merit_pct) }}</td>
                            <td>{{ $pct($line->correction_pct) }}</td>
                            <td>{{ $pct($line->promotion_pct) }}@if ($line->promoted) <span class="pill pill-blue">{{ $line->newGrade?->code ?? 'Promoted' }}</span>@endif</td>
                            <td>{{ $pct($line->manager_adjust_pct) }}@if ($line->manager_reason) <span class="meta">{{ $line->manager_reason }}</span>@endif</td>
                            <td>{{ $pct($line->hr_adjust_pct) }}@if ($line->hr_reason) <span class="meta">{{ $line->hr_reason }}</span>@endif</td>
                            <td><strong>{{ $pct($line->totalPct()) }}</strong></td>
                            <td>{{ number_format((float) $line->increase_amount, 2) }}</td>
                            <td>{{ number_format($line->gross('new'), 2) }}</td>
                            @if ($review->isOpen())
                                <td>
                                    @if ($line->user_id === $viewer->id)
                                        <span class="meta">Your own line</span>
                                    @else
                                        <details class="hr-action">
                                            <summary>Calibrate</summary>
                                            <form method="POST" action="{{ route('hr.rewards.review-lines.calibrate', $line) }}">
                                                @csrf @method('PUT')
                                                <div class="fields">
                                                    <div class="field"><label for="rating-{{ $line->id }}">Rating</label><input id="rating-{{ $line->id }}" name="rating" type="number" step="0.1" min="0" max="5" value="{{ $line->rating }}"></div>
                                                    <div class="field"><label for="corr-{{ $line->id }}">Market correction, %</label><input id="corr-{{ $line->id }}" name="correction_pct" type="number" step="0.01" min="-50" max="50" value="{{ $line->correction_pct }}"></div>
                                                    <div class="field">
                                                        <label for="grade-{{ $line->id }}">Promoted to grade</label>
                                                        <select id="grade-{{ $line->id }}" name="new_grade_id">
                                                            <option value="">—</option>
                                                            @foreach ($grades as $grade)
                                                                <option value="{{ $grade->id }}" @selected($line->new_grade_id === $grade->id)>{{ $grade->code }} {{ $grade->name }}</option>
                                                            @endforeach
                                                        </select>
                                                    </div>
                                                    <div class="field"><label for="hradj-{{ $line->id }}">HR adjustment, points</label><input id="hradj-{{ $line->id }}" name="hr_adjust_pct" type="number" step="0.01" min="-50" max="50" value="{{ $line->hr_adjust_pct }}"></div>
                                                    <div class="field"><label for="hrwhy-{{ $line->id }}">Why (needed with an adjustment)</label><input id="hrwhy-{{ $line->id }}" name="hr_reason" maxlength="300" value="{{ $line->hr_reason }}"></div>
                                                </div>
                                                <p><label><input type="checkbox" name="promoted" value="1" @checked($line->promoted)> Promoted this year</label></p>
                                                <button type="submit" class="primary">Save</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @if ($review->isOpen())
        <div class="card" id="upload">
            <h2>Work on it in Excel</h2>
            <p class="meta">Download every line, change rating, correction_pct, promoted, new_grade, hr_adjust_pct or hr_reason, and upload it again. The other columns are for reading and are ignored. The file is checked first and nothing is saved until you confirm.</p>
            <p><a href="{{ route('hr.rewards.reviews.download', $review) }}">Download the review file</a></p>
            <form method="POST" action="{{ route('hr.rewards.reviews.check', $review) }}" enctype="multipart/form-data">
                @csrf
                <div class="fields">
                    <div class="field"><label for="review-file">Edited CSV file</label><input id="review-file" name="file" type="file" accept=".csv,text/csv" required></div>
                </div>
                <button type="submit" class="primary">Check the file</button>
            </form>
        </div>

        @if ($checked !== null)
            @include('hr.rewards.partials.check-result', ['count' => count($checked['changes']), 'what' => count($checked['changes']) === 1 ? 'proposal' : 'proposals', 'applyRoute' => route('hr.rewards.reviews.apply', $review)])
        @endif

        <div class="card" id="rules">
            <h2>Rules</h2>
            <details class="hr-action">
                <summary>Change the rules</summary>
                <form method="POST" action="{{ route('hr.rewards.reviews.update', $review) }}" data-confirm="Save the rules? Every proposal is worked out again; corrections and adjustments stay.">
                    @csrf @method('PUT')
                    @include('hr.rewards.partials.review-rules', ['key' => 'review-'.$review->id, 'rules' => [
                        'name' => $review->name, 'effective_on' => $review->effective_on->toDateString(), 'basis' => $review->basis,
                        'inflation_pct' => $review->inflation_pct, 'inflation_by_country' => $review->inflation_by_country ?? [],
                        'merit_matrix' => $review->merit_matrix, 'promotion_pct' => $review->promotion_pct, 'budget_pct' => $review->budget_pct,
                        'manager_points' => $review->manager_points,
                    ]])
                    <button type="submit" class="primary">Save rules</button>
                </form>
            </details>
        </div>
    @endif
</x-layouts.app>
