@php
    use App\Hr\Setup\SetupGuide;

    $steps ??= collect();
    $step ??= null;

    $doneCount = $steps->where('state', SetupGuide::DONE)->count();
    $skippedCount = $steps->where('state', SetupGuide::SKIPPED)->count();
    $keys = $steps->keys();
    $at = $step === null ? null : $keys->search($step['key']);
    $before = $at ? $steps[$keys[$at - 1]] : null;
    $after = $at !== null && $at < $keys->count() - 1 ? $steps[$keys[$at + 1]] : null;
    $mine = $step !== null && $canDo($step['key']);
    $stateWord = ['done' => 'Done', 'skipped' => 'Skipped', 'open' => 'To do'];
@endphp
<x-layouts.app title="Setup guide">
    @include('hr.partials.nav', ['hrLinks' => false])
    <header class="hr-head">
        <div>
            <h1>Set up HR Centre</h1>
            @if ($guide)
                <p class="muted">Do one step at a time. You can stop and come back: your progress is kept.</p>
                @if (\Illuminate\Support\Facades\Route::has('hr.integrations.index'))
                    <p class="muted">To connect a payroll provider, an ERP or an identity system, or the door scanner, open <a href="{{ route('hr.integrations.index') }}">Integrations</a>. To join this install with others of the group as a head office and subsidiaries, open <a href="{{ route('hr.links.index') }}">Linked installs</a>.</p>
                @endif
            @else
                <p class="muted">The setup guide is for HR for the whole group. Here you keep the kinds of document for the countries you look after.</p>
            @endif
        </div>
    </header>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @if ($guide)
    {{-- One block for each step, grouped by stage: filled when done. --}}
    <div class="hr-setup-track" role="img" aria-label="{{ $doneCount }} of {{ $steps->count() }} steps done{{ $skippedCount ? ', '.$skippedCount.' skipped' : '' }}">
        @foreach (SetupGuide::STAGES as $stage => $stageTitle)
            @php $stageSteps = $steps->where('stage', $stage); @endphp
            <div class="hr-setup-stage">
                <div class="hr-setup-blocks">
                    @foreach ($stageSteps as $listed)<span data-state="{{ $listed['state'] }}" @if ($step && $listed['key'] === $step['key']) data-here @endif></span>@endforeach
                </div>
                <p><span>{{ $stageTitle }}</span> <b>{{ $stageSteps->where('state', SetupGuide::DONE)->count() }} of {{ $stageSteps->count() }}</b></p>
            </div>
        @endforeach
    </div>

    <div class="hr-setup">
        <section class="hr-setup-step" aria-labelledby="setup-title">
            @if ($step === null)
                <h2 id="setup-title">HR Centre is set up</h2>
                <p class="hr-setup-why">Every step is done{{ $skippedCount ? ' or skipped' : '' }}. {{ $skippedCount ? 'Open a skipped step from the list whenever you are ready for it.' : 'You can open any step from the list to check it again.' }}</p>
                <div class="hr-setup-do"><a class="hr-button hr-button-primary" href="{{ route('hr.index') }}">Go to HR Centre</a></div>
            @else
                <p class="hr-setup-place">Step {{ $step['number'] }} of {{ $steps->count() }}
                    @if ($step['state'] === SetupGuide::DONE)<span class="pill pill-green">Done{{ $step['by'] ? ', marked by '.$step['by'] : '' }}</span>@endif
                    @if ($step['state'] === SetupGuide::SKIPPED)<span class="pill pill-gray">Skipped{{ $step['by'] ? ' by '.$step['by'] : '' }}</span>@endif
                    @if ($step['admin'])<span class="pill pill-blue">Administrator</span>@endif
                </p>
                <h2 id="setup-title">{{ $step['title'] }}</h2>
                <p class="hr-setup-why">{{ $step['why'] }}</p>

                @if ($step['of'])
                    <div class="hr-setup-count">
                        <p><strong>{{ $step['count'] }} of {{ $step['of'] }}</strong> {{ $step['unit'] }}</p>
                        <span class="hr-meter" aria-hidden="true"><span style="width: {{ (int) floor($step['count'] / $step['of'] * 100) }}%"></span></span>
                    </div>
                @endif
                @if ($step['note'])<p class="hr-setup-note">{{ $step['note'] }}</p>@endif

                <ol class="hr-setup-how">
                    @foreach ($step['how'] as $line)<li>{{ $line }}</li>@endforeach
                </ol>

                @foreach ($step['files'] as $file)
                    <a class="hr-setup-file" href="{{ $file['url'] }}" download>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11"/><path d="m7 11 5 5 5-5"/><path d="M4 20h16"/></svg>
                        <span><strong>Download: {{ $file['label'] }}</strong><small>{{ $file['note'] }}</small></span>
                    </a>
                @endforeach

                @if ($mine)
                    <div class="hr-setup-do">
                        <a class="hr-button {{ $step['state'] === SetupGuide::DONE ? '' : 'hr-button-primary' }}" href="{{ route('hr.setup.go', $step['key']) }}">{{ $step['action'] }}</a>
                        <form method="POST" action="{{ route('hr.setup.mark', $step['key']) }}">
                            @csrf
                            @method('PUT')
                            @if ($step['state'] === SetupGuide::OPEN)
                                <button type="submit" name="state" value="done">Mark as done</button>
                                <button type="submit" name="state" value="skipped" class="hr-button-quiet">Skip for now</button>
                            @elseif ($step['by'] !== null)
                                <button type="submit" name="state" value="open" class="hr-button-quiet">{{ $step['state'] === SetupGuide::DONE ? 'Mark as not done' : 'Put it back on the list' }}</button>
                            @endif
                        </form>
                    </div>
                @else
                    <p class="hr-setup-note">An administrator does this step. You can carry on with the next one.</p>
                @endif

                <nav class="hr-setup-turn" aria-label="Other steps">
                    @if ($before)<a href="{{ route('hr.setup.index', ['step' => $before['key']]) }}" rel="prev"><small>Previous</small>{{ $before['title'] }}</a>@else<span></span>@endif
                    @if ($after)<a href="{{ route('hr.setup.index', ['step' => $after['key']]) }}" rel="next"><small>Next</small>{{ $after['title'] }}</a>@endif
                </nav>
            @endif
        </section>

        <nav class="hr-setup-list" aria-label="All steps">
            @foreach (SetupGuide::STAGES as $stage => $stageTitle)
                @php $stageSteps = $steps->where('stage', $stage); @endphp
                <details @if ($step === null || $step['stage'] === $stage) open @endif>
                    <summary>{{ $stageTitle }} <span>{{ $stageSteps->where('state', SetupGuide::DONE)->count() }} of {{ $stageSteps->count() }}</span></summary>
                    <ul>
                        @foreach ($stageSteps as $listed)
                            <li>
                                <a href="{{ route('hr.setup.index', ['step' => $listed['key']]) }}" data-state="{{ $listed['state'] }}" @if ($step && $listed['key'] === $step['key']) aria-current="step" @endif>
                                    <svg width="18" height="18" viewBox="0 0 18 18" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="1" y="1" width="16" height="16"/>@if ($listed['state'] === 'done')<path d="m5 9.3 2.7 2.7L13 6.5"/>@elseif ($listed['state'] === 'skipped')<path d="M5.5 9h7"/>@endif</svg>
                                    <span>{{ $listed['title'] }}<span class="hrc-sr-only">, {{ $stateWord[$listed['state']] }}</span></span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endforeach
        </nav>
    </div>
    @endif

    @if (app(\App\Hr\HrSections::class)->canChange(auth()->user()))
        @include('hr.setup._sections')
    @endif

    @include('hr.setup._document-kinds')
</x-layouts.app>
