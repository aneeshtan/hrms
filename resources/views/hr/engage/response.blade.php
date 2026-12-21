<x-layouts.app :title="'Answers: '.$survey->title">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.surveys.results', $survey) }}#people">Back to results</a></p>
    <h1>{{ $response->invitation?->user?->name ?? 'Former colleague' }}: {{ $survey->title }}</h1>
    <p class="muted">
        Answered on {{ $response->responded_on->format('j M Y') }}.
        @if ($response->invitation?->about) About {{ $response->invitation->about->name }}. @endif
    </p>

    <div class="card">
        <div class="scroll">
            <table>
                <thead><tr><th>Question</th><th>Answer</th></tr></thead>
                <tbody>
                    @foreach ($survey->questions as $question)
                        @php $answer = $answers->get($question->id); @endphp
                        <tr>
                            <td>{{ $question->label }}</td>
                            <td>{{ $answer?->body ?? $answer?->value ?? 'Not answered' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</x-layouts.app>
