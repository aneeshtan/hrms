{{-- The meaning of each point on the rating scale. --}}
<p class="meta">
    Rating scale:
    @foreach (\App\Hr\Performance\Scoring::SCALE as $point => $meaning)
        <strong>{{ $point }}</strong> {{ $meaning }}{{ $loop->last ? '.' : ',' }}
    @endforeach
    Ratings may use one decimal, such as 3.5. A rating of 4.0 or more needs an evidence comment.
</p>
