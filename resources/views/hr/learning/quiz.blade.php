{{-- The quiz form. It carries the questions and choices only: the right answers never reach the browser. --}}
<x-layouts.app title="Quiz: {{ $course->title }}">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.learning.courses.show', $course) }}">Back to the course</a></p>
    <h1>Quiz: {{ $course->title }}</h1>
    <p class="muted">Answer every question, then hand the quiz in. You pass with {{ $course->pass_mark }}% or more. Where it says "choose all that apply", tick every right answer.</p>

    <form method="POST" action="{{ route('hr.learning.attempts.submit', $attempt) }}" data-confirm="Hand in your answers?">
        @csrf
        @foreach ($questions as $question)
            <div class="card">
                <p><strong>{{ $loop->iteration }}. {{ $question['prompt'] }}</strong>@if ($question['kind'] === 'multiple') <span class="meta">Choose all that apply</span>@endif</p>
                @foreach ($question['options'] as $index => $option)
                    <label style="display:block">
                        @if ($question['kind'] === 'multiple')
                            <input type="checkbox" name="answers[{{ $question['id'] }}][]" value="{{ $index }}">
                        @else
                            <input type="radio" name="answers[{{ $question['id'] }}]" value="{{ $index }}">
                        @endif
                        {{ $option }}
                    </label>
                @endforeach
            </div>
        @endforeach
        <button type="submit" class="primary">Hand in</button>
    </form>
</x-layouts.app>
