@php
    use App\Hr\Rewards\MeritMatrix;
    use App\Models\HrBonusRun;
    use App\Models\HrCompany;
    use App\Models\HrCompReview;
    use App\Models\HrSalaryRangeSet;

    $year = \App\Hr\LeaveDesk::today()->year;
    $statusPill = fn (bool $done): string => $done ? 'pill-green' : 'pill-amber';
@endphp
<x-layouts.app title="Rewards">
    @include('hr.rewards.partials.top', ['heading' => 'Rewards', 'intro' => 'Salary ranges and minimum wages, the yearly compensation review and the bonus. Whoever prepares a range set, a review or a bonus never approves it: someone else in HR, or an administrator, does.'])

    <div class="card" id="ranges">
        <h2>Salary ranges</h2>
        <p class="meta">
            Monthly ranges by grade, for the whole group or one company. The ranges in force are those of the latest approved set whose date has come.
            @if ($inForce) In force now: <strong>{{ $inForce->name }}</strong> from {{ $inForce->effective_on->format('j M Y') }}.@else No approved set is in force yet.@endif
        </p>
        @if ($sets->isEmpty())
            <p class="muted">No range sets yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Set</th><th>From</th><th>For</th><th>Ranges</th><th>Status</th><th>Prepared by</th><th>Approved by</th></tr></thead>
                    <tbody>
                        @foreach ($sets as $set)
                            <tr>
                                <td><a href="{{ route('hr.rewards.range-sets.show', $set) }}">{{ $set->name }}</a></td>
                                <td>{{ $set->effective_on->format('j M Y') }}</td>
                                <td>{{ $set->company_kind ? HrCompany::KINDS[$set->company_kind] ?? $set->company_kind : 'Every company' }}{{ $set->city_tier ? ', '.$set->city_tier : '' }}</td>
                                <td>{{ $set->ranges_count }}</td>
                                <td><span class="pill {{ $statusPill($set->isApproved()) }}">{{ HrSalaryRangeSet::STATUSES[$set->status] ?? $set->status }}</span></td>
                                <td>{{ $set->preparer?->name ?? '—' }}</td>
                                <td>{{ $set->approver?->name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <details class="hr-action" @if ($sets->isEmpty()) open @endif>
            <summary>Prepare a range set</summary>
            <form method="POST" action="{{ route('hr.rewards.range-sets.store') }}">
                @csrf
                <div class="fields">
                    <div class="field"><label for="set-name">Name</label><input id="set-name" name="name" maxlength="120" placeholder="Salary ranges {{ $year + 1 }}" required></div>
                    <div class="field"><label for="set-from">In force from</label><input id="set-from" name="effective_on" type="date" value="{{ $year + 1 }}-01-01" required></div>
                    <div class="field">
                        <label for="set-kind">For</label>
                        <select id="set-kind" name="company_kind">
                            <option value="">Every company and branch</option>
                            @foreach (HrCompany::KINDS as $kind => $label)
                                <option value="{{ $kind }}">{{ $label }} only</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field"><label for="set-tier">City tier (optional)</label><input id="set-tier" name="city_tier" maxlength="20" placeholder="Tier 1"></div>
                </div>
                <button type="submit" class="primary">Create the set</button>
            </form>
        </details>
        <p><a href="{{ route('hr.rewards.pay-position') }}">See where each person's pay sits in their range</a></p>
    </div>

    <div class="card" id="minimum-wages">
        <h2>Minimum wages</h2>
        <p class="meta">The lowest monthly pay the law of a country allows. Anyone employed there and paid below it, in the same currency, is flagged.</p>
        @if ($wages->isEmpty())
            <p class="muted">No minimum wages are recorded.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Country</th><th>From</th><th>Monthly amount</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($wages as $wage)
                            <tr>
                                <td>{{ $wage->country }}</td>
                                <td>{{ $wage->effective_on->format('j M Y') }}</td>
                                <td>{{ $wage->currency }} {{ number_format((float) $wage->monthly_amount, 2) }}</td>
                                <td>
                                    <form method="POST" action="{{ route('hr.rewards.wages.destroy', $wage) }}" data-confirm="Remove the minimum wage of {{ $wage->country }} from {{ $wage->effective_on->format('j M Y') }}?">
                                        @csrf @method('DELETE')
                                        <button type="submit">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <details class="hr-action">
            <summary>Add a minimum wage</summary>
            <form method="POST" action="{{ route('hr.rewards.wages.store') }}">
                @csrf
                <div class="fields">
                    <div class="field"><label for="wage-country">Country, two-letter code</label><input id="wage-country" name="country" minlength="2" maxlength="2" required></div>
                    <div class="field"><label for="wage-currency">Currency, three-letter code</label><input id="wage-currency" name="currency" minlength="3" maxlength="3" value="USD" required></div>
                    <div class="field"><label for="wage-amount">Monthly amount</label><x-hr.money-input id="wage-amount" name="monthly_amount" currency="USD" currency-from="#wage-currency" required /></div>
                    <div class="field"><label for="wage-from">From</label><input id="wage-from" name="effective_on" type="date" required></div>
                </div>
                <button type="submit" class="primary">Save minimum wage</button>
            </form>
        </details>
    </div>

    <div class="card" id="reviews">
        <h2>Compensation reviews</h2>
        <p class="meta">Each person's increase is inflation, plus merit from the matrix, plus any market correction and promotion increase, plus what their manager and HR adjust. Finalising needs a second person and turns each increase into a pay change in Movements.</p>
        @if ($reviews->isEmpty())
            <p class="muted">No reviews yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Review</th><th>For</th><th>Year</th><th>New pay from</th><th>People</th><th>Status</th><th>Opened by</th><th>Finalised by</th></tr></thead>
                    <tbody>
                        @foreach ($reviews as $review)
                            <tr>
                                <td><a href="{{ route('hr.rewards.reviews.show', $review) }}">{{ $review->name }}</a></td>
                                <td>{{ $review->company_id === null ? 'The whole group' : ($companyNames[$review->company_id] ?? '—') }}</td>
                                <td>{{ $review->year }}</td>
                                <td>{{ $review->effective_on->format('j M Y') }}</td>
                                <td>{{ $review->lines_count }}</td>
                                <td><span class="pill {{ $statusPill($review->isFinalised()) }}">{{ HrCompReview::STATUSES[$review->status] ?? $review->status }}</span></td>
                                <td>{{ $review->preparer?->name ?? '—' }}</td>
                                <td>{{ $review->finaliser?->name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <details class="hr-action">
            <summary>Open a review</summary>
            <form method="POST" action="{{ route('hr.rewards.reviews.store') }}" data-confirm="Open the review? Everyone on staff with pay gets a line and their managers are told.">
                @csrf
                <div class="fields">
                    <div class="field"><label for="review-year">Year rewarded (ratings of this year are used)</label><input id="review-year" name="year" type="number" min="2000" max="2100" value="{{ old('year', $year) }}" required></div>
                    <div class="field">
                        <label for="review-company">For</label>
                        <select id="review-company" name="company_id">
                            @if ($mayGroup)<option value="">The whole group</option>@endif
                            @foreach ($payCompanies as $choice)
                                <option value="{{ $choice->id }}" @selected((int) old('company_id') === $choice->id)>{{ $choice->name }} with its branches</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                @include('hr.rewards.partials.review-rules', ['key' => 'new-review', 'rules' => [
                    'name' => 'Compensation review '.$year, 'effective_on' => ($year + 1).'-01-01', 'basis' => 'gross', 'inflation_pct' => 0,
                    'inflation_by_country' => [], 'merit_matrix' => MeritMatrix::DEFAULT, 'promotion_pct' => 5, 'budget_pct' => 5, 'manager_points' => 2,
                ]])
                <button type="submit" class="primary">Open the review</button>
            </form>
        </details>
    </div>

    <div class="card" id="bonus">
        <h2>Bonus</h2>
        <p class="meta">A person's bonus is their {{ strtolower(HrBonusRun::BASES[$bonusRules['basis']]) }} × the bonus months of their grade × the multiplier of their rating × the months they served in the year ÷ 12. People who join on or after the cut-off, or leave within the year, get none. Amounts are kept to the cent.</p>
        @if ($bonusRuns->isNotEmpty())
            <div class="scroll">
                <table>
                    <thead><tr><th>Year</th><th>For</th><th>Paid on</th><th>People</th><th>Status</th><th>Prepared by</th><th>Approved by</th></tr></thead>
                    <tbody>
                        @foreach ($bonusRuns as $run)
                            <tr>
                                <td><a href="{{ route('hr.rewards.bonus.show', $run) }}">Bonus {{ $run->year }}</a></td>
                                <td>{{ $run->company_id === null ? 'The whole group' : ($companyNames[$run->company_id] ?? '—') }}</td>
                                <td>{{ $run->pay_on->format('j M Y') }}</td>
                                <td>{{ $run->lines_count }}</td>
                                <td><span class="pill {{ $statusPill($run->isApproved()) }}">{{ HrBonusRun::STATUSES[$run->status] ?? $run->status }}</span></td>
                                <td>{{ $run->preparer?->name ?? '—' }}</td>
                                <td>{{ $run->approver?->name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <details class="hr-action">
            <summary>Prepare a bonus</summary>
            <form method="POST" action="{{ route('hr.rewards.bonus.store') }}">
                @csrf
                <div class="fields">
                    <div class="field"><label for="bonus-year">Year</label><input id="bonus-year" name="year" type="number" min="2000" max="2100" value="{{ old('year', $year) }}" required></div>
                    <div class="field"><label for="bonus-pay">Paid on (December, or by 31 March after)</label><input id="bonus-pay" name="pay_on" type="date" value="{{ old('pay_on', $year.'-12-31') }}" required></div>
                    <div class="field"><label for="bonus-cutoff">Only people who joined before</label><input id="bonus-cutoff" name="joined_before" type="date" value="{{ old('joined_before', $year.'-'.$bonusRules['cutoff']) }}"></div>
                    <div class="field">
                        <label for="bonus-company">For</label>
                        <select id="bonus-company" name="company_id">
                            @if ($mayGroup)<option value="">The whole group</option>@endif
                            @foreach ($payCompanies as $choice)
                                <option value="{{ $choice->id }}" @selected((int) old('company_id') === $choice->id)>{{ $choice->name }} with its branches</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <button type="submit" class="primary">Prepare the bonus</button>
            </form>
        </details>
        <details>
            <summary>Bonus rules</summary>
            <form method="POST" action="{{ route('hr.rewards.bonus.rules') }}">
                @csrf @method('PUT')
                <div class="fields">
                    <div class="field">
                        <label for="rule-basis">Bonus worked out on</label>
                        <select id="rule-basis" name="basis">
                            @foreach (HrBonusRun::BASES as $basis => $label)
                                <option value="{{ $basis }}" @selected($bonusRules['basis'] === $basis)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field"><label for="rule-cutoff">Joiners qualify when they join before (month-day)</label><input id="rule-cutoff" name="cutoff" maxlength="5" value="{{ $bonusRules['cutoff'] }}" required></div>
                    @foreach (MeritMatrix::BONUS_BANDS as $band => $row)
                        <div class="field"><label for="rule-mult-{{ $band }}">Multiplier, rating {{ $row['label'] }}</label><input id="rule-mult-{{ $band }}" name="multipliers[{{ $band }}]" type="number" step="0.01" min="0" max="5" value="{{ $bonusRules['multipliers'][$band] }}" required></div>
                    @endforeach
                    <div class="field"><label for="rule-mult-none">Multiplier, no rating</label><input id="rule-mult-none" name="multipliers[none]" type="number" step="0.01" min="0" max="5" value="{{ $bonusRules['multipliers']['none'] }}" required></div>
                </div>
                <h3>Bonus months a company gives instead of the grade's</h3>
                <p class="meta">The grade's own bonus months are set on Organisation.</p>
                @php
                    $overrides = [];
                    foreach ($bonusRules['months_override'] as $companyId => $byGrade) {
                        foreach ((array) $byGrade as $gradeId => $months) {
                            $overrides[] = ['company_id' => (int) $companyId, 'grade_id' => (int) $gradeId, 'months' => $months];
                        }
                    }
                    $overrides = array_pad($overrides, count($overrides) + 3, ['company_id' => null, 'grade_id' => null, 'months' => null]);
                @endphp
                <div class="fields">
                    @foreach ($overrides as $index => $override)
                        <div class="field">
                            <label for="ov-company-{{ $index }}">Company</label>
                            <select id="ov-company-{{ $index }}" name="months_override[{{ $index }}][company_id]">
                                <option value="">—</option>
                                @foreach ($companies as $company)
                                    <option value="{{ $company->id }}" @selected($override['company_id'] === $company->id)>{{ $company->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="ov-grade-{{ $index }}">Grade</label>
                            <select id="ov-grade-{{ $index }}" name="months_override[{{ $index }}][grade_id]">
                                <option value="">—</option>
                                @foreach ($grades as $grade)
                                    <option value="{{ $grade->id }}" @selected($override['grade_id'] === $grade->id)>{{ $grade->code }} {{ $grade->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="ov-months-{{ $index }}">Bonus months</label><input id="ov-months-{{ $index }}" name="months_override[{{ $index }}][months]" type="number" step="0.01" min="0" max="24" value="{{ $override['months'] }}"></div>
                    @endforeach
                </div>
                <button type="submit" class="primary">Save bonus rules</button>
            </form>
        </details>
    </div>
</x-layouts.app>
