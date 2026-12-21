{{-- HR Centre's first tab, the same for everyone: quick actions, what waits for the person, their figures, what is good to know. --}}
<section class="hr-panel" id="tab-home" aria-label="Overview">
    <div class="hr-quick" role="group" aria-label="Quick actions">
        <a class="hr-button hr-button-primary" href="#ask-leave">Ask for leave</a>
        <a class="hr-button" href="{{ route('hr.travel.index') }}#other-claims">Claim an expense</a>
        <a class="hr-button" href="#my-letters">Ask for a letter</a>
        <a class="hr-button" href="{{ route('hr.requests.index') }}#raise">Ask HR or IT</a>
        <a class="hr-button" href="{{ route('hr.people.file', auth()->user()) }}#pay">See my pay</a>
    </div>

    @include('hr.partials.start-card')

    <div class="hr-home">
        <div class="hr-home-main">
            <div class="card" id="to-do">
                <h2>For you to do @if ($overview['todo'] !== [])({{ count($overview['todo']) }})@endif</h2>
                @if ($overview['todo'] === [])
                    <p class="muted">Nothing is waiting for you.</p>
                @else
                    <ul class="hr-todo">
                        @foreach ($overview['todo'] as $item)
                            <li>
                                <span class="hr-todo-text"><strong>{{ $item['title'] }}</strong><span @class(['hr-todo-detail', 'is-'.$item['tone']])>{{ $item['detail'] }}</span></span>
                                <a class="hr-button" href="{{ $item['url'] }}" aria-label="{{ $item['action'] }}: {{ $item['title'] }}">{{ $item['action'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <div class="card" id="my-numbers">
                <h2>My numbers</h2>
                <dl class="hr-figures">
                    @foreach ($overview['figures'] as $figure)
                        <div class="hr-balance">
                            <dt>{{ $figure['label'] }}</dt>
                            <dd>
                                <strong class="hr-balance-left">{{ $figure['value'] }}</strong>
                                @if ($figure['unit'] !== '')<span class="muted">{{ $figure['unit'] }}</span>@endif
                                @foreach ($figure['notes'] as $note)
                                    <span @class(['hr-figure-note', 'is-'.$note['tone'] => $note['tone'] !== ''])>{{ $note['text'] }}</span>
                                @endforeach
                                <a class="hr-figure-link" href="{{ $figure['url'] }}">{{ $figure['link'] }}</a>
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </div>

        <div class="card hr-home-news" id="good-to-know">
            <h2>Good to know</h2>
            @foreach ($overview['news']['announcements'] as $announcement)
                <div class="hr-news">
                    <h3>{{ $announcement->title }}</h3>
                    <p>{{ \Illuminate\Support\Str::limit($announcement->body, 160) }}</p>
                    @if (mb_strlen($announcement->body) > 160)<p><a href="{{ route('hr.recognition.index') }}#announcements">Read it all</a></p>@endif
                </div>
            @endforeach
            @if ($overview['news']['needsEmergencyContact'])
                <div class="hr-news">
                    <h3>Your emergency contact is missing</h3>
                    <p>Tell us who to call if something happens to you. <a href="#own-emergency">Add it</a></p>
                </div>
            @endif
            <div class="hr-news">
                <h3>Your next leave</h3>
                @if ($overview['news']['leave'])
                    <p>{{ $overview['news']['leave']->period() }}</p>
                @else
                    <p class="muted">None approved yet.</p>
                @endif
            </div>
            @if ($holiday = $overview['news']['holiday'])
                <div class="hr-news">
                    <h3>Next public holiday</h3>
                    <p>{{ $holiday['name'] }}, {{ $holiday['date']->format('l j F') }} <span class="meta">{{ $holiday['days'] === 0 ? 'today' : ($holiday['days'] === 1 ? 'tomorrow' : 'in '.$holiday['days'].' days') }}</span></p>
                </div>
            @endif
            <div class="hr-news">
                <h3>Away today</h3>
                @if ($overview['news']['awayToday'] === [])
                    <p class="muted">Nobody.</p>
                @else
                    <p>{{ implode(', ', array_slice($overview['news']['awayToday'], 0, 6)) }}@if (count($overview['news']['awayToday']) > 6) and {{ count($overview['news']['awayToday']) - 6 }} more @endif</p>
                @endif
                <p><a href="#away">See the next {{ \App\Hr\HrOverview::AWAY_DAYS }} days</a></p>
            </div>
            @foreach ($overview['news']['thanks'] as $thanks)
                <div class="hr-news">
                    <h3>Thanks from {{ $thanks->from?->name ?? 'a colleague' }}</h3>
                    <p>{{ $thanks->message }}</p>
                </div>
            @endforeach
            @if ($myBuddy)
                <div class="hr-news">
                    <h3>Your buddy</h3>
                    <p>{{ $myBuddy }}. Ask them anything while you settle in.</p>
                </div>
            @endif
        </div>
    </div>
</section>
