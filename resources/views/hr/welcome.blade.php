@php
    use App\Hr\DocumentKind;
    use App\Hr\Welcome\MyStart;

    $doneCount = $steps->where('state', MyStart::DONE)->count();
    $waitingCount = $steps->where('state', MyStart::WAITING)->count();
    $keys = $steps->keys();
    $at = $step === null ? null : $keys->search($step['key']);
    $before = $at ? $steps[$keys[$at - 1]] : null;
    $after = $at !== null && $at < $keys->count() - 1 ? $steps[$keys[$at + 1]] : null;
    $stateWord = ['done' => 'Done', 'waiting' => 'Being checked', 'open' => 'To do'];
    $linePill = ['done' => 'pill-green', 'waiting' => 'pill-amber', 'open' => 'pill-red'];
    $lineWord = ['done' => 'Done', 'waiting' => 'Being checked', 'open' => 'Needed'];
@endphp
<x-layouts.app title="Getting started">
    @include('hr.partials.nav', ['hrLinks' => false])
    <header class="hr-head">
        <div>
            <h1>Getting started</h1>
            <p class="muted">What your record still needs from you. Do one step at a time; each is saved as you go.</p>
        </div>
    </header>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif
    @if ($errors->any())
        <ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif

    <div class="hr-setup-track hr-start-track" role="img" aria-label="{{ $doneCount }} of {{ $steps->count() }} steps done{{ $waitingCount ? ', '.$waitingCount.' being checked' : '' }}">
        <div class="hr-setup-stage">
            <div class="hr-setup-blocks">
                @foreach ($steps as $listed)<span data-state="{{ $listed['state'] }}" @if ($step && $listed['key'] === $step['key']) data-here @endif></span>@endforeach
            </div>
            <p><span>Your record</span> <b>{{ $doneCount }} of {{ $steps->count() }} done{{ $waitingCount ? ' · '.$waitingCount.' being checked' : '' }}</b></p>
        </div>
    </div>

    <div class="hr-setup">
        <section class="hr-setup-step" aria-labelledby="start-title">
            @if ($step === null)
                <h2 id="start-title">{{ $waitingCount ? 'Nothing more is needed from you now' : 'Your record is complete' }}</h2>
                <p class="hr-setup-why">{{ $waitingCount ? 'You have done your part. '.($waitingCount === 1 ? 'One step is' : $waitingCount.' steps are').' being checked; you will get a notification when that is done.' : 'Every step is done. If something changes, such as a renewed passport or a new bank account, update it from HR Centre.' }}</p>
                <div class="hr-setup-do"><a class="hr-button hr-button-primary" href="{{ route('hr.index') }}">Go to HR Centre</a></div>
            @else
                <p class="hr-setup-place">Step {{ $step['number'] }} of {{ $steps->count() }}
                    @if ($step['state'] === MyStart::DONE)<span class="pill pill-green">Done</span>@endif
                    @if ($step['state'] === MyStart::WAITING)<span class="pill pill-amber">Being checked</span>@endif
                </p>
                <h2 id="start-title">{{ $step['title'] }}</h2>
                <p class="hr-setup-why">{{ $step['why'] }}</p>

                <ul class="hr-start-lines">
                    @foreach ($step['lines'] as $line)
                        <li><span class="pill {{ $linePill[$line['state']] }}">{{ $lineWord[$line['state']] }}</span> {{ $line['text'] }}</li>
                    @endforeach
                </ul>

                @if ($step['form'] === 'contact')
                    <form method="POST" action="{{ route('hr.me.update') }}" class="hr-start-form">
                        @csrf @method('PUT')
                        <input type="hidden" name="back" value="welcome">
                        <div class="fields">
                            <div class="field">
                                <label for="start-phone">Personal phone</label>
                                <input id="start-phone" name="personal_phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="+971 50 123 4567" maxlength="40" value="{{ old('personal_phone', $profile?->personal_phone) }}">
                            </div>
                            <div class="field">
                                <label for="start-emergency">Emergency contact (name and phone)</label>
                                <input id="start-emergency" name="emergency_contact" maxlength="160" placeholder="e.g. Sara Khan, sister, +971 55 765 4321" value="{{ old('emergency_contact', $profile?->emergency_contact) }}">
                            </div>
                        </div>
                        <button type="submit" class="primary">Save and continue</button>
                    </form>
                @elseif ($step['form'] === 'document' && $step['state'] !== MyStart::DONE)
                    @php $firstNeeded = collect($required)->first(fn ($kind) => collect($step['lines'])->contains(fn ($line) => $line['state'] === MyStart::OPEN && str_starts_with($line['text'], $kind->label()))); @endphp
                    <form method="POST" action="{{ route('hr.me.documents.store') }}" enctype="multipart/form-data" class="hr-start-form">
                        @csrf
                        <input type="hidden" name="back" value="welcome">
                        <div class="fields">
                            <div class="field">
                                <label for="start-d-kind">Document</label>
                                <select id="start-d-kind" name="kind" required>
                                    @foreach (DocumentKind::cases() as $kind)
                                        <option value="{{ $kind->value }}" @selected(old('kind', $firstNeeded?->value) === $kind->value)>{{ $kind->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="start-d-no">Number (optional)</label><input id="start-d-no" name="number" maxlength="60" autocomplete="off" spellcheck="false" value="{{ old('number') }}"></div>
                            <div class="field"><label for="start-d-exp">Expires on</label><input id="start-d-exp" name="expires_on" type="date" min="{{ $today->toDateString() }}" value="{{ old('expires_on') }}"></div>
                            <div class="field"><label for="start-d-scan">Scan or clear photo (PDF, JPG or PNG)</label><input id="start-d-scan" name="scan" type="file" accept=".pdf,.jpg,.jpeg,.png" required></div>
                        </div>
                        <button type="submit" class="primary">Send to HR</button>
                        <span class="meta">Send one document at a time. You come back here for the next.</span>
                    </form>
                @elseif ($step['action'] !== null && $step['state'] === MyStart::OPEN)
                    <div class="hr-setup-do"><a class="hr-button hr-button-primary" href="{{ $step['url'] }}">{{ $step['action'] }}</a></div>
                @elseif ($step['action'] !== null)
                    <div class="hr-setup-do"><a class="hr-button" href="{{ $step['url'] }}">{{ $step['action'] }}</a></div>
                @endif

                @if ($step['state'] === MyStart::WAITING)
                    <p class="hr-setup-note">You have done your part here. It is being checked, and you will get a notification when it is done.</p>
                @endif

                <nav class="hr-setup-turn" aria-label="Other steps">
                    @if ($before)<a href="{{ route('hr.welcome', ['step' => $before['key']]) }}" rel="prev"><small>Previous</small>{{ $before['title'] }}</a>@else<span></span>@endif
                    @if ($after)<a href="{{ route('hr.welcome', ['step' => $after['key']]) }}" rel="next"><small>Next</small>{{ $after['title'] }}</a>@endif
                </nav>
            @endif
        </section>

        <nav class="hr-setup-list" aria-label="All steps">
            <details open>
                <summary>Your steps <span>{{ $doneCount }} of {{ $steps->count() }}</span></summary>
                <ul>
                    @foreach ($steps as $listed)
                        <li>
                            <a href="{{ route('hr.welcome', ['step' => $listed['key']]) }}" data-state="{{ $listed['state'] === MyStart::WAITING ? 'skipped' : $listed['state'] }}" @if ($step && $listed['key'] === $step['key']) aria-current="step" @endif>
                                <svg width="18" height="18" viewBox="0 0 18 18" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="1" y="1" width="16" height="16"/>@if ($listed['state'] === 'done')<path d="m5 9.3 2.7 2.7L13 6.5"/>@elseif ($listed['state'] === 'waiting')<path d="M9 5v4l2.5 2"/>@endif</svg>
                                <span>{{ $listed['title'] }}<span class="hrc-sr-only">, {{ $stateWord[$listed['state']] }}</span></span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </details>
        </nav>
    </div>
</x-layouts.app>
