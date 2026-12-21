@php
    use App\Hr\Engage\Surveys;
    use App\Models\HrSurveyQuestion;
@endphp
<x-layouts.app :title="'Results: '.$survey->title">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.surveys.index') }}#surveys">Back to surveys</a></p>
    <h1>Results: {{ $survey->title }}</h1>
    <p class="muted">{{ $survey->kindLabel() }} · {{ $survey->is_anonymous ? 'Anonymous answers' : 'Named answers' }}</p>

    <div class="card" id="rate">
        <h2>Response rate</h2>
        <p><strong>{{ $results['rate'] }}%</strong> <span class="muted">{{ $results['answered'] }} of {{ $results['invited'] }} people sent the survey have answered.</span></p>
    </div>

    @if ($results['hidden'])
        <div class="card">
            <h2>Results are hidden for now</h2>
            <p>This survey is anonymous. Its results are shown once at least {{ Surveys::MIN_ANONYMOUS }} people have answered, so that nobody can be picked out from a small group.</p>
        </div>
    @else
        <div class="card" id="summary">
            <h2>Answers by question</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Question</th><th>Type</th><th>Answers</th><th>Average</th><th>Spread</th></tr></thead>
                    <tbody>
                        @foreach ($results['questions'] as $line)
                            <tr>
                                <td>{{ $line['question']->label }}</td>
                                <td>{{ HrSurveyQuestion::TYPES[$line['question']->type] ?? $line['question']->type }}</td>
                                <td>{{ $line['answers'] }}</td>
                                <td>{{ $line['average'] !== null ? number_format($line['average'], 1).' of 5' : '—' }}</td>
                                <td>
                                    @if ($line['question']->type === HrSurveyQuestion::TEXT)
                                        See the comments below
                                    @else
                                        {{ collect($line['counts'])->map(fn (int $count, string $choice): string => $choice.': '.$count)->implode(' · ') }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        @foreach ($results['questions'] as $line)
            @if ($line['question']->type === HrSurveyQuestion::TEXT)
                <div class="card">
                    <h2>{{ $line['question']->label }} ({{ count($line['texts']) }})</h2>
                    @if ($line['texts'] === [])
                        <p class="muted">Nobody wrote anything here.</p>
                    @else
                        <div class="scroll">
                            <table>
                                <thead><tr><th>Comment</th></tr></thead>
                                <tbody>
                                    @foreach ($line['texts'] as $text)
                                        <tr><td>{{ $text }}</td></tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            @endif
        @endforeach

        @if (! $survey->is_anonymous)
            <div class="card" id="people">
                <h2>Who answered ({{ $responses->count() }})</h2>
                @if ($responses->isEmpty())
                    <p class="muted">Nobody has answered yet.</p>
                @else
                    <p class="muted">Opening a person's answers is written to the audit log.</p>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Person</th><th>About</th><th>Answered on</th><th></th></tr></thead>
                            <tbody>
                                @foreach ($responses as $response)
                                    <tr>
                                        <td>{{ $response->invitation?->user?->name ?? 'Former colleague' }}</td>
                                        <td>{{ $response->invitation?->about?->name ?? '—' }}</td>
                                        <td>{{ $response->responded_on->format('j M Y') }}</td>
                                        <td>@if ($response->invitation_id)<a href="{{ route('hr.surveys.response', [$survey, $response]) }}">Open answers</a>@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endif
    @endif
</x-layouts.app>
