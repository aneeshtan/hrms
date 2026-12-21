@php
    use App\Hr\Performance\PerformanceAccess;
    use App\Hr\Performance\Scoring;
    use App\Models\HrAppraisal;
    use App\Models\HrAppraisalCycle;

    $phase = $cycle->status;
    $rating = fn (?float $value): string => $value === null ? '—' : number_format($value, 1);
    $goalsOpenPhase = in_array($phase, [HrAppraisalCycle::GOAL_SETTING, HrAppraisalCycle::MID_YEAR], true);
    $canEditGoals = $isPerson && $goalsOpenPhase && ! $appraisal->goalsLocked()
        && ! ($phase === HrAppraisalCycle::MID_YEAR && $appraisal->goals_status === HrAppraisal::GOALS_DRAFT);
    $totalWeight = $appraisal->goals->sum('weight');
    $showSelf = $isPerson || $appraisal->self_submitted_at !== null;
    $showManager = ! $isPerson || $appraisal->manager_submitted_at !== null;
    $selfForm = $isPerson && $phase === HrAppraisalCycle::APPRAISAL && $appraisal->goals_status === HrAppraisal::GOALS_APPROVED && $appraisal->self_submitted_at === null;
    $managerForm = $isManager && in_array($phase, [HrAppraisalCycle::APPRAISAL, HrAppraisalCycle::CALIBRATION], true)
        && $appraisal->self_submitted_at !== null && $appraisal->manager_submitted_at === null;
    $ratingsStarted = in_array($phase, [HrAppraisalCycle::APPRAISAL, HrAppraisalCycle::CALIBRATION, HrAppraisalCycle::CLOSED], true);
    $lines = [
        'goals' => $appraisal->goals->map(fn ($goal) => ['model' => $goal, 'label' => $goal->title, 'weight' => $goal->weight.'%']),
        'competencies' => $appraisal->competencies->map(fn ($competency) => ['model' => $competency, 'label' => $competency->name, 'weight' => '']),
    ];
@endphp
<x-layouts.app title="Appraisal: {{ $appraisal->user->name }}">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.performance.index') }}">Back to Performance</a></p>
    <h1>{{ $isPerson ? 'My appraisal' : $appraisal->user->name.'\'s appraisal' }}</h1>
    <p class="muted">{{ $cycle->name }} <span class="pill pill-blue">{{ $cycle->phaseLabel() }}</span></p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="goals">
        <h2>Goals</h2>
        <p>
            <span class="pill pill-{{ $appraisal->goals_status === HrAppraisal::GOALS_APPROVED ? 'green' : ($appraisal->goals_status === HrAppraisal::GOALS_RETURNED ? 'red' : ($appraisal->goals_status === HrAppraisal::GOALS_SUBMITTED ? 'amber' : 'gray')) }}">{{ HrAppraisal::GOAL_STATUSES[$appraisal->goals_status] ?? $appraisal->goals_status }}</span>
            Weights add up to <strong>{{ $totalWeight }}%</strong>@if ($totalWeight !== 100) <span class="meta">(they must add up to 100%)</span>@endif
        </p>
        @if ($appraisal->goals_comment)
            <p><strong>Manager's comment:</strong> {{ $appraisal->goals_comment }}</p>
        @endif

        @if ($appraisal->goals->isEmpty())
            <p class="muted">{{ $isPerson ? 'You have no goals yet.' : 'No goals yet.' }}</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Goal</th><th>Measure</th><th>Weight</th><th>Due</th><th>Under the manager's goal</th>@if ($canEditGoals)<th></th>@endif</tr></thead>
                    <tbody>
                        @foreach ($appraisal->goals as $goal)
                            <tr>
                                <td>{{ $goal->title }}</td>
                                <td>{{ $goal->measure ?? '—' }}</td>
                                <td>{{ $goal->weight }}%</td>
                                <td>{{ $goal->due_on?->format('j M Y') ?? '—' }}</td>
                                <td>{{ $goal->parent?->title ?? '—' }}</td>
                                @if ($canEditGoals)
                                    <td>
                                        <details class="hr-action">
                                            <summary>Change</summary>
                                            <form method="POST" action="{{ route('hr.performance.goals.update', $goal) }}">
                                                @csrf @method('PUT')
                                                @include('hr.performance._goal-fields', ['goal' => $goal, 'prefix' => 'goal-'.$goal->id])
                                                <button type="submit" class="primary">Save</button>
                                            </form>
                                        </details>
                                        <form method="POST" action="{{ route('hr.performance.goals.destroy', $goal) }}" data-confirm="Remove this goal?" style="display:inline">
                                            @csrf @method('DELETE')
                                            <button type="submit">Remove</button>
                                        </form>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($canEditGoals)
            <details class="hr-action" @if ($appraisal->goals->isEmpty()) open @endif>
                <summary>Add a goal</summary>
                <form method="POST" action="{{ route('hr.performance.goals.store', $appraisal) }}">
                    @csrf
                    @include('hr.performance._goal-fields', ['goal' => null, 'prefix' => 'new-goal'])
                    <button type="submit" class="primary">Add the goal</button>
                </form>
            </details>
            @if ($appraisal->goals->isNotEmpty())
                <form method="POST" action="{{ route('hr.performance.goals.submit', $appraisal) }}" data-confirm="Send your goals to your manager? You cannot change them while they are with your manager.">
                    @csrf @method('PUT')
                    <button type="submit" class="primary">Send my goals to my manager</button>
                </form>
            @endif
        @endif

        @if ($isManager && $goalsOpenPhase && $appraisal->goals_status === HrAppraisal::GOALS_SUBMITTED)
            <form method="POST" action="{{ route('hr.performance.goals.decide', $appraisal) }}">
                @csrf @method('PUT')
                <div class="field"><label for="goals-comment">Comment (needed to return the goals)</label><textarea id="goals-comment" name="comment" rows="2" maxlength="1000" class="hrc-input" style="width:100%"></textarea></div>
                <button type="submit" name="decision" value="approve" class="primary">Approve and lock the goals</button>
                <button type="submit" name="decision" value="return">Return for changes</button>
            </form>
        @endif
        @if ($isManager && $goalsOpenPhase && $appraisal->goals_status === HrAppraisal::GOALS_APPROVED)
            <details class="hr-action">
                <summary>Reopen the goals for changes</summary>
                <form method="POST" action="{{ route('hr.performance.goals.decide', $appraisal) }}">
                    @csrf @method('PUT')
                    <div class="field"><label for="reopen-comment">What should change</label><textarea id="reopen-comment" name="comment" rows="2" maxlength="1000" class="hrc-input" style="width:100%" required></textarea></div>
                    <button type="submit" name="decision" value="reopen">Reopen the goals</button>
                </form>
            </details>
        @endif
    </div>

    @if ($phase !== HrAppraisalCycle::GOAL_SETTING && $phase !== HrAppraisalCycle::DRAFT && $appraisal->goals->isNotEmpty())
        <div class="card" id="check-in">
            <h2>Mid-year check-in</h2>
            @php
                $noteColumn = $isPerson ? 'mid_self_note' : ($isManager ? 'mid_manager_note' : null);
                $canNote = $phase === HrAppraisalCycle::MID_YEAR && $noteColumn !== null;
            @endphp
            @if ($canNote)
                <form method="POST" action="{{ route('hr.performance.check-in', $appraisal) }}">
                    @csrf @method('PUT')
            @endif
            <div class="scroll">
                <table>
                    <thead><tr><th>Goal</th><th>{{ $isPerson ? 'My note' : 'The person\'s note' }}</th><th>{{ $isManager ? 'My note' : 'Manager\'s note' }}</th></tr></thead>
                    <tbody>
                        @foreach ($appraisal->goals as $goal)
                            <tr>
                                <td>{{ $goal->title }}</td>
                                <td>
                                    @if ($canNote && $noteColumn === 'mid_self_note')
                                        <textarea name="notes[{{ $goal->id }}]" rows="2" maxlength="1000" class="hrc-input" style="width:100%" aria-label="Progress note on {{ $goal->title }}">{{ $goal->mid_self_note }}</textarea>
                                    @else
                                        {{ $goal->mid_self_note ?? '—' }}
                                    @endif
                                </td>
                                <td>
                                    @if ($canNote && $noteColumn === 'mid_manager_note')
                                        <textarea name="notes[{{ $goal->id }}]" rows="2" maxlength="1000" class="hrc-input" style="width:100%" aria-label="Manager's note on {{ $goal->title }}">{{ $goal->mid_manager_note }}</textarea>
                                    @else
                                        {{ $goal->mid_manager_note ?? '—' }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($canNote)
                    <button type="submit" class="primary">Save my notes</button>
                </form>
            @endif
        </div>
    @endif

    @if ($ratingsStarted)
        <div class="card" id="ratings">
            <h2>Ratings</h2>
            @include('hr.performance._scale')
            <p class="meta">Overall rating = goals (average weighted by each goal's weight) × {{ $cycle->goal_weight }}% + competencies (average) × {{ $cycle->competency_weight }}%, rounded to one decimal.</p>

            @foreach (['self' => $selfForm, 'manager' => $managerForm] as $side => $formOpen)
                @if ($formOpen)
                    <h3>{{ $side === 'self' ? 'Rate yourself' : 'Your ratings as manager' }}</h3>
                    <form method="POST" action="{{ route($side === 'self' ? 'hr.performance.rate-self' : 'hr.performance.rate-manager', $appraisal) }}">
                        @csrf @method('PUT')
                        <div class="scroll">
                            <table>
                                <thead><tr><th>Goal or competency</th><th>Weight</th>@if ($side === 'manager')<th>Self rating</th>@endif<th>Rating (1 to 5)</th><th>Evidence or comment</th></tr></thead>
                                <tbody>
                                    @foreach ($lines as $group => $groupLines)
                                        @foreach ($groupLines as $line)
                                            @php $model = $line['model']; @endphp
                                            <tr>
                                                <td>{{ $line['label'] }}</td>
                                                <td>{{ $line['weight'] }}</td>
                                                @if ($side === 'manager')
                                                    <td>{{ $rating($model->self_rating) }}@if ($model->self_comment)<br><span class="meta">{{ $model->self_comment }}</span>@endif</td>
                                                @endif
                                                <td><input type="number" step="0.1" min="1" max="5" name="{{ $group }}[{{ $model->id }}][rating]" value="{{ old($group.'.'.$model->id.'.rating', $model->{$side.'_rating'}) }}" style="width:5em" aria-label="Rating for {{ $line['label'] }}"></td>
                                                <td><textarea name="{{ $group }}[{{ $model->id }}][comment]" rows="2" maxlength="2000" class="hrc-input" style="width:100%" aria-label="Comment on {{ $line['label'] }}">{{ old($group.'.'.$model->id.'.comment', $model->{$side.'_comment'}) }}</textarea></td>
                                            </tr>
                                        @endforeach
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <button type="submit">Save as draft</button>
                        <button type="submit" name="submit" value="1" class="primary">Send my ratings (final)</button>
                    </form>
                @endif
            @endforeach

            @if (! $selfForm && ! $managerForm)
                <div class="scroll">
                    <table>
                        <thead><tr><th>Goal or competency</th><th>Weight</th>@if ($showSelf)<th>Self rating</th><th>Self comment</th>@endif @if ($showManager)<th>Manager rating</th><th>Manager comment</th>@endif</tr></thead>
                        <tbody>
                            @foreach ($lines as $groupLines)
                                @foreach ($groupLines as $line)
                                    @php $model = $line['model']; @endphp
                                    <tr>
                                        <td>{{ $line['label'] }}</td>
                                        <td>{{ $line['weight'] }}</td>
                                        @if ($showSelf)<td>{{ $rating($model->self_rating) }}</td><td>{{ $model->self_comment ?? '' }}</td>@endif
                                        @if ($showManager)<td>{{ $rating($model->manager_rating) }}</td><td>{{ $model->manager_comment ?? '' }}</td>@endif
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <p>
                Self rating: {{ $appraisal->self_submitted_at ? 'sent '.$appraisal->self_submitted_at->format('j M Y') : 'not sent yet' }} ·
                Manager rating: {{ $appraisal->manager_submitted_at ? 'sent '.$appraisal->manager_submitted_at->format('j M Y') : 'not sent yet' }}
            </p>
            @if ($isPerson)
                @if ($appraisal->final_rating !== null)
                    <p><strong>Final rating: {{ $rating($appraisal->final_rating) }}</strong> {{ Scoring::meaning($appraisal->final_rating) }}</p>
                @endif
            @elseif ($appraisal->overall_rating !== null)
                <p>Overall rating from the manager: <strong>{{ $rating($appraisal->overall_rating) }}</strong> {{ Scoring::meaning($appraisal->overall_rating) }}</p>
            @endif
        </div>
    @endif

    @if (! $isPerson && $appraisal->manager_submitted_at !== null)
        <div class="card" id="calibration">
            <h2>Calibration</h2>
            <p>
                Rating now: <strong>{{ $rating($appraisal->currentRating()) }}</strong> {{ Scoring::meaning($appraisal->currentRating()) }} ·
                Potential: {{ HrAppraisal::POTENTIALS[$appraisal->potential] ?? 'not set' }} ·
                @if ($appraisal->calibration_level === PerformanceAccess::CLOSED_WITHOUT_RATING)
                    Closed without a rating
                @elseif ($appraisal->calibration_level === 'done' || $appraisal->calibration_level === null)
                    Calibration finished
                @else
                    With the {{ lcfirst(PerformanceAccess::LEVELS[$appraisal->calibration_level] ?? $appraisal->calibration_level) }}
                @endif
                @if ($appraisal->hr_confirmed_at)
                    <span class="pill pill-green">Confirmed by HR</span>
                @elseif ($appraisal->calibrated_rating !== null && $appraisal->calibrated_rating > Scoring::HR_CONFIRM_ABOVE)
                    <span class="pill pill-amber">Needs HR's confirmation</span>
                @endif
            </p>
            <p class="meta">Order: {{ implode(', then ', array_map(fn (string $level): string => PerformanceAccess::LEVELS[$level], array_keys($levels))) }}.</p>

            @if ($appraisal->calibrationSteps->isNotEmpty())
                <div class="scroll">
                    <table>
                        <thead><tr><th>When</th><th>Level</th><th>By</th><th>From</th><th>To</th><th>Potential</th><th>Reason</th></tr></thead>
                        <tbody>
                            @foreach ($appraisal->calibrationSteps as $step)
                                <tr>
                                    <td>{{ $step->created_at?->format('j M Y') }}</td>
                                    <td>{{ $step->level === PerformanceAccess::CLOSED_WITHOUT_RATING ? 'Closed without a rating' : (PerformanceAccess::LEVELS[$step->level] ?? $step->level) }}</td>
                                    <td>{{ $step->actor?->name ?? '—' }}</td>
                                    <td>{{ $rating($step->rating_before) }}</td>
                                    <td>{{ $rating($step->rating_after) }} @if ($step->level === PerformanceAccess::CLOSED_WITHOUT_RATING)<span class="pill pill-gray">No rating</span>@elseif ($step->changed())<span class="pill pill-amber">Changed</span>@else<span class="pill pill-gray">Confirmed</span>@endif</td>
                                    <td>{{ HrAppraisal::POTENTIALS[$step->potential] ?? '—' }}</td>
                                    <td>{{ $step->reason ?? '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($canCalibrate)
                <form method="POST" action="{{ route('hr.performance.calibrate', $appraisal) }}">
                    @csrf
                    <div class="fields">
                        <div class="field"><label for="calibrated-rating">Rating</label><input id="calibrated-rating" type="number" step="0.1" min="1" max="5" name="rating" value="{{ old('rating', $appraisal->calibrated_rating) }}" required></div>
                        <div class="field">
                            <label for="calibrated-potential">Potential</label>
                            <select id="calibrated-potential" name="potential">
                                <option value="">{{ $appraisal->potential ? 'Keep: '.HrAppraisal::POTENTIALS[$appraisal->potential] : 'Choose' }}</option>
                                @foreach (HrAppraisal::POTENTIALS as $key => $label)
                                    <option value="{{ $key }}" @selected(old('potential') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="field"><label for="calibrated-reason">Reason (needed when you change the rating)</label><textarea id="calibrated-reason" name="reason" rows="2" maxlength="1000" class="hrc-input" style="width:100%">{{ old('reason') }}</textarea></div>
                    @if ($inPlaceOfLevel)
                        <p class="meta">Nobody holds the {{ lcfirst(PerformanceAccess::LEVELS[$appraisal->calibration_level]) }} level now, so you act in their place. This is recorded in the history.</p>
                    @endif
                    <button type="submit" class="primary">{{ $appraisal->calibration_level === 'hr' ? 'Confirm as HR and finish' : ($inPlaceOfLevel ? 'Confirm in their place and pass on' : 'Confirm and pass on') }}</button>
                </form>
            @elseif ($appraisal->calibration_level === 'hr' && $manages)
                <p class="meta">Another HR person confirms this rating: you gave the manager's rating or an earlier calibration step on it.</p>
            @endif
        </div>
    @endif

    @if ($canCloseWithoutRating)
        <details class="card" id="close-without-rating">
            <summary>Close without a rating</summary>
            <p class="muted">For someone who cannot be rated this cycle, for example after a long absence. The appraisal leaves calibration and gets no final rating when the cycle closes.</p>
            <form method="POST" action="{{ route('hr.performance.close-without-rating', $appraisal) }}" data-confirm="Close {{ $appraisal->user->name }}'s appraisal without a rating?">
                @csrf
                @method('PUT')
                <div class="field"><label for="close-reason">Reason</label><textarea id="close-reason" name="reason" rows="2" maxlength="1000" required class="hrc-input" style="width:100%">{{ old('reason') }}</textarea></div>
                <button type="submit">Close without a rating</button>
            </form>
        </details>
    @endif

    @if ($appraisal->pip !== null && $canSeePip)
        <div class="card" id="pip">
            <h2>Improvement plan</h2>
            <p>{{ $appraisal->pip->outcomeLabel() }}. <a href="{{ route('hr.performance.pips.show', $appraisal->pip) }}">Open the improvement plan</a></p>
        </div>
    @elseif (! $isPerson && $flagged)
        <div class="card" id="pip">
            <h2>Improvement plan</h2>
            @if ($appraisal->pip_decision === 'no_pip')
                <p class="muted">Decided: no improvement plan.</p>
            @elseif ($appraisal->pip_decision === null)
                <p><span class="pill pill-amber">For improvement plan consideration</span> The rating is {{ number_format(Scoring::PIP_AT_OR_BELOW, 1) }} or below. The head of department or HR decides.</p>
            @endif
            @if ($canDecidePip)
                <form method="POST" action="{{ route('hr.performance.pip.decide', $appraisal) }}">
                    @csrf
                    <div class="field"><label for="pip-objectives">Objectives</label><textarea id="pip-objectives" name="objectives" rows="3" maxlength="3000" class="hrc-input" style="width:100%">{{ old('objectives') }}</textarea></div>
                    <div class="field"><label for="pip-support">Support given</label><textarea id="pip-support" name="support" rows="2" maxlength="3000" class="hrc-input" style="width:100%">{{ old('support') }}</textarea></div>
                    <div class="fields">
                        @for ($review = 0; $review < 3; $review++)
                            <div class="field"><label for="pip-review-{{ $review }}">Review date {{ $review + 1 }}</label><input id="pip-review-{{ $review }}" type="date" name="review_dates[]"></div>
                        @endfor
                    </div>
                    <button type="submit" name="decision" value="pip" class="primary" data-confirm="Start an improvement plan? The person is told.">Start an improvement plan</button>
                    <button type="submit" name="decision" value="no_pip">No improvement plan</button>
                </form>
            @endif
        </div>
    @endif
</x-layouts.app>
