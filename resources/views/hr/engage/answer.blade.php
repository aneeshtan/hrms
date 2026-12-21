@php use App\Models\HrSurveyQuestion; @endphp
<x-layouts.app :title="$survey->title">
    @include('hr.partials.nav')
    <h1>{{ $survey->title }}</h1>
    @if ($invitation->about)
        <p>About <strong>{{ $invitation->about->name }}</strong>.</p>
    @endif
    @if ($survey->intro)
        <p class="muted">{{ $survey->intro }}</p>
    @endif
    <p>
        <span class="pill {{ $survey->is_anonymous ? 'pill-green' : 'pill-gray' }}">{{ $survey->is_anonymous ? 'Anonymous' : 'HR sees your name' }}</span>
        <span class="muted">{{ $survey->is_anonymous ? 'Your answers are saved without your name and cannot be traced back to you.' : 'HR can read your answers together with your name.' }} You answer once and cannot change it afterwards.</span>
    </p>

    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card">
        <form method="POST" action="{{ route('hr.surveys.submit', $invitation) }}" data-confirm="Send your answers? They cannot be changed afterwards.">
            @csrf
            @foreach ($survey->questions as $number => $question)
                @php $given = old('answers.'.$question->id); @endphp
                @if ($question->type === HrSurveyQuestion::TEXT)
                    <div class="field">
                        <label for="answer-{{ $question->id }}">{{ $number + 1 }}. {{ $question->label }}@unless ($question->is_required) <span class="muted">(optional)</span>@endunless</label>
                        <textarea id="answer-{{ $question->id }}" name="answers[{{ $question->id }}]" rows="3" maxlength="2000" class="hrc-input" style="width:100%" @required($question->is_required)>{{ $given }}</textarea>
                    </div>
                @else
                    <fieldset style="border:0;padding:0;margin:0 0 14px">
                        <legend>{{ $number + 1 }}. {{ $question->label }}@unless ($question->is_required) <span class="muted">(optional)</span>@endunless</legend>
                        @if ($question->type === HrSurveyQuestion::RATING)
                            <span class="muted">1 is lowest, 5 is highest.</span>
                        @endif
                        <div class="row" style="gap:14px;flex-wrap:wrap">
                            @foreach ($question->choices() as $choice)
                                <label><input type="radio" name="answers[{{ $question->id }}]" value="{{ $choice }}" @checked($given === $choice) @required($question->is_required)> {{ $choice }}</label>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
            @endforeach
            <button type="submit" class="primary">Send my answers</button>
            <a href="{{ route('hr.surveys.index') }}">Not now</a>
        </form>
    </div>
</x-layouts.app>
