{{-- An incoming transfer (App\Http\Controllers\Hr\LinkTransfersController::show): what the sending install sent, and
     the form to accept (company, department, manager) or decline it. The new person's setup link appears once. --}}
@php
    use App\Models\HrLinkTransfer;

    $data = (array) ($transfer->payload ?? []);
    $person = (array) ($data['person'] ?? []);
    $labels = ['work_email' => 'Work email', 'job_title' => 'Job title', 'grade' => 'Grade', 'employment_type' => 'Employment type', 'employee_no' => 'Employee number there', 'joined_group_on' => 'Joined the group', 'date_of_birth' => 'Date of birth', 'nationality' => 'Nationality', 'gender' => 'Gender', 'personal_phone' => 'Personal phone', 'emergency_contact' => 'Emergency contact'];
@endphp
<x-layouts.app title="Transfer of {{ $transfer->person_name }}">
    @include('hr.partials.nav')
    <div class="hr-head">
        <div>
            <h1>Transfer of {{ $transfer->person_name }}</h1>
            <p class="muted">From {{ $transfer->origin_name }}, effective {{ $transfer->effective_on->format('j M Y') }}. {{ $transfer->statusLabel() }}. <a href="{{ route('hr.links.transfers.index') }}">All transfers</a>.</p>
        </div>
    </div>
    @include('hr.links._head')

    @if ($setupUrl)
        <div class="card hr-secret" role="status">
            <h2>{{ $transfer->person_name }} can now set up their account</h2>
            <p><code class="hr-secret-value">{{ $setupUrl }}</code></p>
            <p class="muted">Copy this one-time setup link now and hand it to them yourself: it is shown only this once and is never emailed. With it they choose a password and an authenticator.</p>
        </div>
    @endif

    @if ($transfer->status === HrLinkTransfer::WAITING)
        <div class="card" id="sent">
            <h2>What was sent</h2>
            <dl class="hr-facts">
                <div><dt>Name</dt><dd>{{ $person['name'] ?? '—' }}</dd></div>
                @foreach ($labels as $key => $label)
                    @if (($person[$key] ?? null) !== null)
                        <div><dt>{{ $label }}</dt><dd>{{ $person[$key] }}</dd></div>
                    @endif
                @endforeach
                <div><dt>Pay</dt><dd>{{ $transfer->pay_included ? 'Included: '.$data['pay']['currency'].' '.number_format((float) $data['pay']['basic'], 2).' basic, with housing, transport and other' : 'Not included: pay does not cross this link.' }}</dd></div>
            </dl>
            @if (($data['balances'] ?? []) !== [])
                <h3>Leave balances, to open with</h3>
                <ul>@foreach ($data['balances'] as $balance)<li>{{ $balance['label'] }}: {{ $balance['left'] }} days</li>@endforeach</ul>
            @endif
        </div>

        <div class="card" id="accept">
            <h2>Accept</h2>
            <p class="muted">Creates their account with no password and their employee file here. Leave balances of kinds this install also has become opening balances. The sending install is told and records their leaving.</p>
            <form method="POST" action="{{ route('hr.links.transfers.accept', $transfer) }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="accept-company">Company</label>
                        <select id="accept-company" name="company_id" required>
                            <option value="">Choose…</option>
                            @foreach ($companies as $company)
                                <option value="{{ $company->id }}">{{ $company->name }}{{ $company->kind === 'branch' ? ' (branch)' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="accept-department">Department</label>
                        <select id="accept-department" name="department_id">
                            <option value="">None</option>
                            @foreach ($departments as $department)
                                <option value="{{ $department->id }}">{{ $department->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="accept-manager">Reports to</label>
                        <select id="accept-manager" name="reports_to_id">
                            <option value="">Nobody yet</option>
                            @foreach ($managers as $manager)
                                <option value="{{ $manager->id }}">{{ $manager->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <button type="submit" class="primary">Accept and create the account</button>
            </form>
        </div>

        <div class="card" id="decline">
            <h2>Decline</h2>
            <form method="POST" action="{{ route('hr.links.transfers.decline', $transfer) }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="decline-reason">Reason the sender sees</label>
                        <textarea id="decline-reason" name="reason" rows="2" maxlength="500" required></textarea>
                    </div>
                </div>
                <button type="submit">Decline</button>
            </form>
        </div>
    @else
        <div class="card" id="outcome">
            <h2>Outcome</h2>
            @if ($transfer->status === HrLinkTransfer::DECLINED)
                <p>Declined: {{ $transfer->decline_reason }}. What was sent has been discarded.</p>
            @elseif ($createdUser)
                <p>Accepted. {{ $createdUser->name }} has an account here.</p>
            @endif
            @if (($data['documents'] ?? []) !== [])
                <h3>Documents on file at {{ $transfer->origin_name }}</h3>
                <p class="muted">Listed only; the files and their numbers were not sent. Ask the person for copies.</p>
                <ul>@foreach ($data['documents'] as $document)<li>{{ ucfirst(str_replace('_', ' ', $document['kind'])) }}@if ($document['expires_on']), expires {{ $document['expires_on'] }}@endif</li>@endforeach</ul>
            @endif
            @if (($data['balances_carried'] ?? []) !== [])
                <h3>Leave balances</h3>
                <ul>@foreach ($data['balances_carried'] as $balance)<li>{{ $balance['label'] }}: {{ $balance['days'] }} days{{ $balance['carried'] ? ', opened here' : ', not opened here (no such kind of leave, or nothing left)' }}</li>@endforeach</ul>
            @endif
        </div>
    @endif
</x-layouts.app>
