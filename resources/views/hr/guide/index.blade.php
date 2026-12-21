{{-- The guide to the People area (App\Hr\Guide\HrGuide): one entry for each page the person may open, with a picture of
     the page from the sample company, what it is for, who uses it and the steps. --}}
<x-layouts.app title="Guide">
    @include('hr.partials.nav')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-guide.css') }}?v={{ @filemtime(public_path('assets/css/hr-guide.css')) }}">
    @endpush

    <div class="hr-head">
        <div>
            <h1>Guide</h1>
            <p class="muted">What each page is for and how to use it. You see the pages you can open; the pictures are from a sample company.</p>
        </div>
    </div>

    <div class="hr-guide">
        <nav class="hr-guide-contents card" aria-label="In this guide">
            <h2>In this guide</h2>
            @foreach ($guide as $group)
                <h3>{{ $group['label'] }}</h3>
                <ul>
                    @foreach ($group['entries'] as $entry)
                        <li><a href="#{{ $entry['anchor'] }}">{{ $entry['label'] }}</a></li>
                    @endforeach
                </ul>
            @endforeach
        </nav>

        <div class="hr-guide-entries">
            @foreach ($guide as $group)
                <h2 class="hr-guide-group">{{ $group['label'] }}</h2>
                @foreach ($group['entries'] as $entry)
                    <article class="card hr-guide-entry" id="{{ $entry['anchor'] }}">
                        <header>
                            <h3>{{ $entry['label'] }}</h3>
                            <a class="hr-guide-open" href="{{ $entry['url'] }}">Open {{ $entry['label'] }}</a>
                        </header>
                        <p class="hr-guide-summary">{{ $entry['summary'] }}</p>
                        @if ($entry['image'])
                            <a class="hr-guide-shot" href="{{ $entry['image'] }}" target="_blank" rel="noopener" aria-label="Open the picture of {{ $entry['label'] }} at full size">
                                <img src="{{ $entry['image'] }}" alt="The {{ $entry['label'] }} page, with sample data" width="1530" height="1050" loading="lazy">
                            </a>
                        @endif
                        <dl class="hr-guide-facts">
                            <dt>Who uses it</dt>
                            <dd>{{ $entry['who'] }}</dd>
                            <dt>How</dt>
                            <dd>
                                <ol>
                                    @foreach ($entry['steps'] as $step)
                                        <li>{{ $step }}</li>
                                    @endforeach
                                </ol>
                            </dd>
                            @if ($entry['tip'])
                                <dt>Good to know</dt>
                                <dd>{{ $entry['tip'] }}</dd>
                            @endif
                        </dl>
                    </article>
                @endforeach
            @endforeach
        </div>
    </div>
</x-layouts.app>
