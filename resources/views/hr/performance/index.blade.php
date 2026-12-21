@php
    use App\Hr\Performance\Cycles;
    use App\Hr\Performance\PerformanceAccess;
    use App\Hr\Performance\Scoring;
    use App\Models\HrAppraisal;
    use App\Models\HrAppraisalCycle;

    $rating = fn (?float $value): string => $value === null ? '—' : number_format($value, 1);
    $goalPill = [HrAppraisal::GOALS_DRAFT => 'gray', HrAppraisal::GOALS_SUBMITTED => 'amber', HrAppraisal::GOALS_APPROVED => 'green', HrAppraisal::GOALS_RETURNED => 'red'];
    $phasePill = [HrAppraisalCycle::DRAFT => 'gray', HrAppraisalCycle::CLOSED => 'gray'];
@endphp
<x-layouts.app title="Performance">
    @include('hr.partials.nav')
    <h1>Performance</h1>
    <p class="muted">Set your goals with your manager, check in at mid-year, and rate the year. Only you, your manager chain and HR see your appraisal.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="mine">
        <h2>My goals and appraisal</h2>
        @if ($cycle === null)
            <p class="muted">No appraisal cycle is open yet. HR will tell you in the bell when goal setting starts.</p>
        @else
            <p>
                {{ $cycle->name }} <span class="pill pill-{{ $phasePill[$cycle->status] ?? 'blue' }}">{{ $cycle->phaseLabel() }}</span>
            </p>
            @if ($mine === null)
                <p class="muted">You are not in this cycle. People who joined on or after {{ $cycle->cut_off_on->format('j M Y') }}, and consultants, are not appraised this year. Ask HR if this looks wrong.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Goals</th><th>Weights</th><th>Self rating</th><th>Manager rating</th><th>Final rating</th><th></th></tr></thead>
                        <tbody>
                            <tr>
                                <td><span class="pill pill-{{ $goalPill[$mine->goals_status] ?? 'gray' }}">{{ HrAppraisal::GOAL_STATUSES[$mine->goals_status] ?? $mine->goals_status }}</span> {{ $mine->goals->count() }} {{ $mine->goals->count() === 1 ? 'goal' : 'goals' }}</td>
                                <td>{{ $mine->goals->sum('weight') }}%</td>
                                <td>{{ $mine->self_submitted_at ? 'Sent '.$mine->self_submitted_at->format('j M Y') : 'Not sent' }}</td>
                                <td>{{ $mine->manager_submitted_at ? 'Sent '.$mine->manager_submitted_at->format('j M Y') : 'Not sent' }}</td>
                                <td>{{ $mine->final_rating === null ? 'Not final yet' : number_format($mine->final_rating, 1).' '.Scoring::meaning($mine->final_rating) }}</td>
                                <td><a href="{{ route('hr.performance.show', $mine) }}">Open my appraisal</a></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
        @if ($myRatings->isNotEmpty())
            <h3>My final ratings</h3>
            <div class="scroll">
                <table>
                    <thead><tr><th>Year</th><th>Rating</th><th>Meaning</th></tr></thead>
                    <tbody>
                        @foreach ($myRatings as $myRating)
                            <tr><td>{{ $myRating->year }}</td><td>{{ $rating($myRating->rating) }}</td><td>{{ Scoring::meaning($myRating->rating) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @include('hr.performance._scale')
    </div>

    @if ($team->isNotEmpty())
        <div class="card" id="team">
            <h2>My team ({{ $team->count() }})</h2>
            <p class="muted">Your direct reports and the people who report to them.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Goals</th><th>Self rating</th><th>Manager rating</th><th>Rating</th><th>Potential</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($team as $appraisal)
                            <tr>
                                <td>{{ $appraisal->user->name }}</td>
                                <td><span class="pill pill-{{ $goalPill[$appraisal->goals_status] ?? 'gray' }}">{{ HrAppraisal::GOAL_STATUSES[$appraisal->goals_status] ?? $appraisal->goals_status }}</span></td>
                                <td>{{ $appraisal->self_submitted_at ? 'Sent' : 'Not sent' }}</td>
                                <td>{{ $appraisal->manager_submitted_at ? 'Sent' : 'Not sent' }}</td>
                                <td>{{ $rating($appraisal->currentRating()) }}</td>
                                <td>{{ HrAppraisal::POTENTIALS[$appraisal->potential] ?? '—' }}</td>
                                <td><a href="{{ route('hr.performance.show', $appraisal) }}">Open</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <h3>Goal tree</h3>
            @if ($goalTree->isEmpty())
                <p class="muted">Your own goals are listed here with the team goals that sit under each of them, once you have goals in this cycle.</p>
            @else
                <ul>
                    @foreach ($goalTree as $goal)
                        <li>
                            <strong>{{ $goal->title }}</strong> <span class="meta">{{ $goal->weight }}%</span>
                            @if ($goal->children->isNotEmpty())
                                <ul>
                                    @foreach ($goal->children as $child)
                                        <li>{{ $child->title }} <span class="meta">{{ $child->appraisal->user->name }}, {{ $child->weight }}%</span></li>
                                    @endforeach
                                </ul>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            <h3>9-box</h3>
            @include('hr.performance._nine-box', ['box' => $teamBox])
        </div>
    @endif

    @if ($calibrate->isNotEmpty())
        <div class="card" id="calibrate">
            <h2>Ratings waiting for your calibration ({{ $calibrate->count() }})</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Overall rating</th><th>Now</th><th>Level</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($calibrate as $appraisal)
                            <tr>
                                <td>{{ $appraisal->user->name }}</td>
                                <td>{{ $rating($appraisal->overall_rating) }}</td>
                                <td>{{ $rating($appraisal->calibrated_rating) }}</td>
                                <td>{{ PerformanceAccess::LEVELS[$appraisal->calibration_level] ?? $appraisal->calibration_level }}</td>
                                <td><a href="{{ route('hr.performance.show', $appraisal) }}#calibration">Calibrate</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($pipDecisions->isNotEmpty())
        <div class="card" id="pip-decisions">
            <h2>Improvement plan to consider ({{ $pipDecisions->count() }})</h2>
            <p class="muted">Ratings of {{ number_format(Scoring::PIP_AT_OR_BELOW, 1) }} or below. Decide on each whether an improvement plan starts.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Rating</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($pipDecisions as $appraisal)
                            <tr><td>{{ $appraisal->user->name }}</td><td>{{ $rating($appraisal->currentRating()) }}</td><td><a href="{{ route('hr.performance.show', $appraisal) }}#pip">Decide</a></td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($manages)
        <div class="card" id="cycles">
            <h2>Appraisal cycles</h2>
            <p class="muted">A cycle moves through goal setting, mid-year check-in, appraisal and calibration to closed. Each move tells the people who must act. Active staff who joined before the cut-off date are in the cycle; consultants are not. A cycle covers the whole group, one country or one company with its branches, and nobody is in two cycles of the same year.</p>
            @if ($cycles->isNotEmpty())
                <div class="scroll">
                    <table>
                        <thead><tr><th>Year</th><th>Cycle</th><th>For</th><th>Phase</th><th>People</th><th>Cut-off</th><th>Weights</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($cycles as $listed)
                                <tr>
                                    <td>{{ $listed->year }}</td>
                                    <td>{{ $listed->name }}</td>
                                    <td>{{ $cycleAudience[$listed->id] ?? 'Whole group' }}</td>
                                    <td><span class="pill pill-{{ $phasePill[$listed->status] ?? 'blue' }}">{{ $listed->phaseLabel() }}</span></td>
                                    <td>{{ $listed->appraisals_count }}</td>
                                    <td>{{ $listed->cut_off_on->format('j M Y') }}</td>
                                    <td>Goals {{ $listed->goal_weight }}%, competencies {{ $listed->competency_weight }}%</td>
                                    <td>
                                        @if ($listed->nextPhase() !== null && in_array($listed->id, $manageableCycles, true))
                                            <form method="POST" action="{{ route('hr.performance.cycles.advance', $listed) }}" data-confirm="Move {{ $listed->name }} to {{ lcfirst(HrAppraisalCycle::PHASES[$listed->nextPhase()]) }}? The people who must act are told." style="display:inline">
                                                @csrf @method('PUT')
                                                <button type="submit">{{ $listed->nextPhase() === HrAppraisalCycle::CLOSED ? 'Close the cycle' : 'Move to '.lcfirst(HrAppraisalCycle::PHASES[$listed->nextPhase()]) }}</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @foreach ($cycles->where('status', '!=', HrAppraisalCycle::CLOSED)->whereIn('id', $manageableCycles) as $listed)
                    <details class="hr-action">
                        <summary>Change {{ $listed->name }}</summary>
                        <form method="POST" action="{{ route('hr.performance.cycles.update', $listed) }}">
                            @csrf @method('PUT')
                            <div class="fields">
                                <div class="field"><label for="cycle-name-{{ $listed->id }}">Name</label><input id="cycle-name-{{ $listed->id }}" name="name" maxlength="120" value="{{ $listed->name }}" required></div>
                                <div class="field"><label for="cycle-cut-off-{{ $listed->id }}">Joined before (cut-off)</label><input id="cycle-cut-off-{{ $listed->id }}" type="date" name="cut_off_on" value="{{ $listed->cut_off_on->toDateString() }}" required></div>
                                @foreach (Cycles::DATES as $column => $label)
                                    <div class="field"><label for="cycle-{{ $column }}-{{ $listed->id }}">{{ $label }}</label><input id="cycle-{{ $column }}-{{ $listed->id }}" type="date" name="{{ $column }}" value="{{ $listed->{$column}?->toDateString() }}"></div>
                                @endforeach
                                <div class="field"><label for="cycle-gw-{{ $listed->id }}">Goals weight %</label><input id="cycle-gw-{{ $listed->id }}" type="number" min="0" max="100" name="goal_weight" value="{{ $listed->goal_weight }}" required></div>
                                <div class="field"><label for="cycle-cw-{{ $listed->id }}">Competencies weight %</label><input id="cycle-cw-{{ $listed->id }}" type="number" min="0" max="100" name="competency_weight" value="{{ $listed->competency_weight }}" required></div>
                            </div>
                            <div class="field">
                                <label for="cycle-competencies-{{ $listed->id }}">Competencies, one on each line</label>
                                <textarea id="cycle-competencies-{{ $listed->id }}" name="competencies" rows="5" class="hrc-input" style="width:100%" required>{{ implode("\n", $listed->competencies) }}</textarea>
                            </div>
                            <button type="submit" class="primary">Save the cycle</button>
                        </form>
                    </details>
                @endforeach
            @endif
            @if ($audiences !== [])
                <details class="hr-action" @if ($cycles->isEmpty()) open @endif>
                    <summary>Set up a cycle</summary>
                    <form method="POST" action="{{ route('hr.performance.cycles.store') }}">
                        @csrf
                        <div class="fields">
                            <div class="field"><label for="new-cycle-year">Year</label><input id="new-cycle-year" type="number" name="year" min="2020" max="2100" value="{{ old('year', \App\Hr\LeaveDesk::today()->year) }}" required></div>
                            <div class="field">
                                <label for="new-cycle-audience">For</label>
                                <select id="new-cycle-audience" name="audience">
                                    @foreach ($audiences as $value => $label)
                                        <option value="{{ $value }}" @selected(old('audience') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="new-cycle-name">Name (optional)</label><input id="new-cycle-name" name="name" maxlength="120" placeholder="Performance appraisal {{ \App\Hr\LeaveDesk::today()->year }}"></div>
                            <div class="field"><label for="new-cycle-cut-off">Joined before (cut-off)</label><input id="new-cycle-cut-off" type="date" name="cut_off_on"><span class="meta">Leave empty for 1 October of the year.</span></div>
                            @foreach (Cycles::DATES as $column => $label)
                                <div class="field"><label for="new-cycle-{{ $column }}">{{ $label }}</label><input id="new-cycle-{{ $column }}" type="date" name="{{ $column }}"></div>
                            @endforeach
                        </div>
                        <p class="meta">Goals weigh 70% and competencies 30%, rated on {{ implode(', ', HrAppraisalCycle::DEFAULT_COMPETENCIES) }}. You can change these before the appraisal phase.</p>
                        <button type="submit" class="primary">Set up the cycle</button>
                    </form>
                </details>
            @endif
        </div>
    @endif

    @if ($reads && $hrCycle !== null)
        <div class="card" id="company">
            <h2>{{ $hrCycle->name }}: everyone ({{ (int) ($allCounts->people ?? 0) }})</h2>
            @if ($isViewer)
                <p class="muted">Where each of your people stands, and their final rating once the cycle closes. Appraisals themselves stay with the person, their managers and HR.</p>
            @endif
            <form method="GET" action="{{ route('hr.performance.index') }}#company" class="row" style="gap:6px;flex-wrap:wrap">
                @if ($cycles->count() > 1)
                    <label for="filter-cycle">Cycle</label>
                    <select id="filter-cycle" name="cycle">
                        @foreach ($cycles as $listed)
                            <option value="{{ $listed->id }}" @selected($listed->id === $hrCycle->id)>{{ $listed->name }} ({{ $cycleAudience[$listed->id] ?? 'Whole group' }})</option>
                        @endforeach
                    </select>
                @endif
                @if ($filterCompanies->count() > 1)
                    <label for="filter-company">Company</label>
                    <select id="filter-company" name="company">
                        <option value="">All</option>
                        @foreach ($filterCompanies as $company)
                            <option value="{{ $company->id }}" @selected($filters['company'] === $company->id)>{{ $company->name }}</option>
                        @endforeach
                    </select>
                @endif
                <label for="filter-department">Department</label>
                <select id="filter-department" name="department">
                    <option value="">All</option>
                    @foreach ($filterDepartments as $listedDepartment)
                        <option value="{{ $listedDepartment->id }}" @selected($filters['department'] === $listedDepartment->id)>{{ $listedDepartment->name }}</option>
                    @endforeach
                </select>
                <label for="filter-manager">Manager</label>
                <select id="filter-manager" name="manager">
                    <option value="">All</option>
                    @foreach ($filterManagers as $listedManager)
                        <option value="{{ $listedManager->id }}" @selected($filters['manager'] === $listedManager->id)>{{ $listedManager->name }}</option>
                    @endforeach
                </select>
                <label for="filter-q">Name</label>
                <input id="filter-q" name="q" value="{{ $filters['q'] }}" maxlength="80">
                <button type="submit">Show</button>
            </form>
            <p>Goals approved: <strong>{{ (int) ($allCounts->goals_approved ?? 0) }}</strong> · Self ratings sent: <strong>{{ (int) ($allCounts->self_sent ?? 0) }}</strong> · Manager ratings sent: <strong>{{ (int) ($allCounts->manager_sent ?? 0) }}</strong></p>
            @if ($hrConfirm->isNotEmpty())
                <h3>Waiting for HR's calibration confirmation ({{ $hrConfirm->count() }})</h3>
                <p class="muted">Ratings above {{ number_format(Scoring::HR_CONFIRM_ABOVE, 1) }} must be confirmed by HR before the cycle can close.</p>
                <ul>
                    @foreach ($hrConfirm as $appraisal)
                        <li><a href="{{ route('hr.performance.show', $appraisal) }}#calibration">{{ $appraisal->user->name }}</a> {{ $rating($appraisal->calibrated_rating) }}</li>
                    @endforeach
                </ul>
            @endif
            <details @if (array_filter($filters) !== [] || request()->has('people')) open @endif>
                <summary>Everyone in the cycle</summary>
                <div class="scroll">
                    <table>
                        @if ($isViewer)
                            <thead><tr><th>Person</th><th>Goals</th><th>Self</th><th>Manager</th><th>Final rating</th></tr></thead>
                        @else
                            <thead><tr><th>Person</th><th>Goals</th><th>Self</th><th>Manager</th><th>Rating</th><th>Calibration</th><th></th></tr></thead>
                        @endif
                        <tbody>
                            @forelse ($all as $appraisal)
                                <tr>
                                    <td>{{ $appraisal->user->name }}</td>
                                    <td>{{ HrAppraisal::GOAL_STATUSES[$appraisal->goals_status] ?? $appraisal->goals_status }}</td>
                                    <td>{{ $appraisal->self_submitted_at ? 'Sent' : 'Not sent' }}</td>
                                    <td>{{ $appraisal->manager_submitted_at ? 'Sent' : 'Not sent' }}</td>
                                    @if ($isViewer)
                                        <td>{{ $rating($appraisal->final_rating) }}</td>
                                    @else
                                        <td>{{ $rating($appraisal->currentRating()) }}</td>
                                        <td>{{ $appraisal->calibration_level === 'done' ? 'Finished' : ($appraisal->calibration_level === PerformanceAccess::CLOSED_WITHOUT_RATING ? 'Closed without a rating' : (PerformanceAccess::LEVELS[$appraisal->calibration_level] ?? '—')) }}</td>
                                        <td><a href="{{ route('hr.performance.show', $appraisal) }}">Open</a></td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="{{ $isViewer ? 5 : 7 }}" class="muted">Nobody matches.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @include('hr.performance._pager', ['rows' => $all])
            </details>
            @if ($allBox !== null)
                <h3>9-box</h3>
                @include('hr.performance._nine-box', ['box' => $allBox])
            @endif
        </div>
    @endif

    @if ($manages && $pips->isNotEmpty())
        <div class="card" id="pips">
            <h2>Improvement plans ({{ $pips->count() }})</h2>
            <p class="muted">Each time someone other than the person opens a plan, it is written to the audit log.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Started</th><th>Outcome</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($pips as $pip)
                            <tr><td>{{ $pip->user->name }}</td><td>{{ $pip->created_at?->format('j M Y') }}</td><td>{{ $pip->outcomeLabel() }}</td><td><a href="{{ route('hr.performance.pips.show', $pip) }}">Open</a></td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($reads)
        <div class="card" id="reports">
            <h2>Rating reports {{ $report['year'] }}</h2>
            @if (count($years) > 1)
                <form method="GET" action="{{ route('hr.performance.index') }}#reports" class="row" style="gap:6px">
                    <label for="report-year">Year</label>
                    <select id="report-year" name="year">
                        @foreach ($years as $listedYear)
                            <option value="{{ $listedYear }}" @selected($listedYear === $report['year'])>{{ $listedYear }}</option>
                        @endforeach
                    </select>
                    <button type="submit">Show</button>
                </form>
            @endif
            <p>{{ $report['rated'] }} of {{ $report['people'] }} {{ $report['people'] === 1 ? 'person has' : 'people have' }} a final rating for {{ $report['year'] }}.</p>
            @foreach (['by_company' => 'Company', 'by_department' => 'Department'] as $key => $heading)
                <h3>Completion by {{ lcfirst($heading) }}</h3>
                <div class="scroll">
                    <table>
                        <thead><tr><th>{{ $heading }}</th><th>People</th><th>With a final rating</th><th>Complete</th></tr></thead>
                        <tbody>
                            @forelse ($report[$key] as $row)
                                <tr><td>{{ $row['label'] }}</td><td>{{ $row['people'] }}</td><td>{{ $row['rated'] }}</td><td>{{ $row['percent'] === null ? '—' : number_format($row['percent'], 1).'%' }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="muted">Nobody to report on.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endforeach

            <h3>Distribution of final ratings</h3>
            @php $peak = max(1, max($report['bands'])); $bandIndex = 0; @endphp
            <svg viewBox="0 0 520 190" role="img" aria-labelledby="ratings-chart-title" style="width:100%;max-width:560px;height:auto">
                <title id="ratings-chart-title">Final ratings for {{ $report['year'] }} by band</title>
                <line x1="0" y1="150.5" x2="520" y2="150.5" stroke="currentColor" stroke-opacity="0.25"/>
                @foreach ($report['bands'] as $band => $count)
                    @php $height = round($count / $peak * 120, 1); @endphp
                    <rect x="{{ $bandIndex * 100 + 20 }}" y="{{ 150 - $height }}" width="60" height="{{ $height }}" rx="2" fill="var(--blue, #2563eb)"/>
                    <text x="{{ $bandIndex * 100 + 50 }}" y="{{ 144 - $height }}" text-anchor="middle" font-size="12" fill="currentColor">{{ $count }}</text>
                    <text x="{{ $bandIndex * 100 + 50 }}" y="170" text-anchor="middle" font-size="12" fill="currentColor" fill-opacity="0.7">{{ $band }}</text>
                    @php $bandIndex++; @endphp
                @endforeach
            </svg>
            <div class="scroll">
                <table>
                    <thead><tr><th>Band</th><th>People</th></tr></thead>
                    <tbody>
                        @foreach ($report['bands'] as $band => $count)
                            <tr><td>{{ $band }}</td><td>{{ $count }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

    @endif

    @if ($manages)
        <div class="card" id="import">
            <h2>Load earlier ratings</h2>
            <p class="muted">Upload a CSV file with the columns email, year and rating, for example to load {{ \App\Hr\LeaveDesk::today()->year }} ratings for calibration and pay review. The file is checked first and nothing is saved until you apply it. A rating that came from an appraisal is never replaced.</p>
            <p><a href="{{ route('hr.performance.ratings.template') }}">Download the template</a></p>
            <form method="POST" action="{{ route('hr.performance.ratings.check') }}" enctype="multipart/form-data">
                @csrf
                <div class="field"><label for="ratings-file">CSV file</label><input id="ratings-file" type="file" name="file" accept=".csv,text/csv" required></div>
                <button type="submit" class="primary">Check the file</button>
            </form>
        </div>
    @endif
</x-layouts.app>
