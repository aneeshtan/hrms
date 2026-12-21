@php
    $statePill = ['to_sign' => 'pill-amber', 'lapsed' => 'pill-amber', 'signed' => 'pill-green', 'read' => 'pill-gray'];
    $stateLabel = ['to_sign' => 'Waiting for your signature', 'lapsed' => 'Sign again: a year has passed', 'signed' => 'Signed', 'read' => 'To read'];
    $toSign = $mine->filter(fn (array $row): bool => in_array($row['state'], ['to_sign', 'lapsed'], true));
@endphp
<x-layouts.app title="Policies">
    @include('hr.partials.nav')
    <h1>Policies and handbooks</h1>
    <p class="muted">The company policies and handbooks that apply to you. Open each one, read it, and accept the ones that ask for your signature.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert">
            @if (session('hr_error'))<li>{{ session('hr_error') }}</li>@endif
        </ul>
    @endif

    @if ($toSign->isNotEmpty())
        <div class="card" id="waiting">
            <h2>Waiting for your signature ({{ $toSign->count() }})</h2>
            @foreach ($toSign as $row)
                @php $policy = $row['policy']; $version = $policy->currentVersion; @endphp
                <details open>
                    <summary>
                        {{ $policy->title }}
                        @if ($policy->important)<span class="pill pill-red">Important</span>@endif
                        @if ($row['state'] === 'lapsed')<span class="pill pill-amber">Sign again: a year has passed</span>@endif
                    </summary>
                    @if ($policy->summary)<p>{{ $policy->summary }}</p>@endif
                    <p class="meta">{{ $policy->categoryLabel() }} · Version {{ $version->version_label }} · In force from {{ $version->effective_on->format('j M Y') }}</p>
                    @if ($version->document_id)
                        <p><a href="{{ route('hr.policies.open', $version) }}" target="_blank" rel="noopener">Open the PDF</a> · <a href="{{ route('hr.policies.download', $version) }}">Download</a></p>
                    @endif
                    <form method="POST" action="{{ route('hr.policies.sign', $policy) }}">
                        @csrf
                        <p><label><input type="checkbox" name="accept" value="1" required> I have read and accept this policy</label></p>
                        <button type="submit" class="primary">Sign</button>
                        <span class="meta">Your name, the version, the time and your network address are recorded. A signature cannot be taken back.</span>
                    </form>
                </details>
            @endforeach
        </div>
    @endif

    <div class="card" id="mine">
        <h2>My policies and handbooks</h2>
        @if ($mine->isEmpty())
            <p class="muted">No policy has been published for you yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Title</th><th>Type</th><th>Version</th><th>In force from</th><th>Status</th><th>PDF</th></tr></thead>
                    <tbody>
                        @foreach ($mine as $row)
                            @php $policy = $row['policy']; $version = $policy->currentVersion; @endphp
                            <tr>
                                <td>{{ $policy->title }}@if ($policy->summary)<br><span class="meta">{{ $policy->summary }}</span>@endif</td>
                                <td>{{ $policy->categoryLabel() }}</td>
                                <td>{{ $version->version_label }}</td>
                                <td>{{ $version->effective_on->format('j M Y') }}</td>
                                <td>
                                    <span class="pill {{ $statePill[$row['state']] }}">{{ $stateLabel[$row['state']] }}</span>
                                    @if ($row['signed_at'])<br><span class="meta">Signed on {{ $row['signed_at']->format('j M Y') }}</span>@endif
                                </td>
                                <td>
                                    @if ($version->document_id)
                                        <a href="{{ route('hr.policies.open', $version) }}" target="_blank" rel="noopener">Open</a> · <a href="{{ route('hr.policies.download', $version) }}">Download</a>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($manages)
        <div class="card" id="library">
            <h2>Policy library ({{ $policies->whereNull('archived_at')->count() }})</h2>
            <p class="muted">Upload the final PDF of each policy, say who it is for and whether it must be signed. Only HR sees this part of the page.</p>

            <form method="POST" action="{{ route('hr.policies.campaign') }}" class="row" data-confirm="Remind {{ $campaignPeople }} {{ $campaignPeople === 1 ? 'person' : 'people' }} about every policy they still have to sign?">
                @csrf
                <button type="submit" @disabled($campaignPeople === 0)>Start a sign-all campaign</button>
                <span class="meta">{{ $campaignPeople === 0 ? 'Every policy is signed by everyone it is for.' : $campaignPeople.' '.($campaignPeople === 1 ? 'person has' : 'people have').' policies left to sign. Each gets one reminder in the bell listing them.' }}</span>
            </form>

            <details class="hr-action" @if ($policies->isEmpty() || $errors->any()) open @endif>
                <summary>Add a policy or handbook</summary>
                <form method="POST" action="{{ route('hr.policies.store') }}" enctype="multipart/form-data">
                    @csrf
                    @include('hr.policies._fields', ['policy' => null])
                    <button type="submit" class="primary">Add to the library</button>
                </form>
            </details>
        </div>

        @foreach ($policies as $policy)
            @php
                $count = $counts[$policy->id] ?? ['for' => 0, 'signed' => 0];
                $keepsThis = $keeps[$policy->id] ?? false;
                $current = $policy->versions->firstWhere('id', $policy->current_version_id);
                $audience = array_filter([
                    $policy->department_id ? ($policy->department?->name ?? 'A removed department') : null,
                    $policy->country_code,
                    $policy->company_id ? ($names['companies'][$policy->company_id] ?? 'Company #'.$policy->company_id) : null,
                    $policy->gradesText($names['grades']),
                ]);
            @endphp
            <div class="card" id="policy-{{ $policy->id }}">
                <h2>{{ $policy->title }}</h2>
                <p>
                    <span class="pill pill-gray">{{ $policy->categoryLabel() }}</span>
                    @if ($policy->isArchived())<span class="pill pill-gray">Archived</span>@endif
                    @if ($policy->important)<span class="pill pill-red">Important</span>@endif
                    @if ($policy->requires_signature)
                        <span class="pill {{ $count['signed'] === $count['for'] ? 'pill-green' : 'pill-amber' }}">{{ $count['signed'] }} of {{ $count['for'] }} signed</span>
                    @else
                        <span class="pill pill-gray">No signature asked</span>
                    @endif
                    @if ($policy->resign_yearly)<span class="pill pill-blue">Signed again every year</span>@endif
                </p>
                <p class="meta">
                    For {{ $audience === [] ? 'everyone' : implode(' · ', $audience) }}
                    @if ($current) · Version {{ $current->version_label }}, in force from {{ $current->effective_on->format('j M Y') }}@endif
                </p>

                @if ($policy->requires_signature && ! $policy->isArchived())
                    <form method="POST" action="{{ route('hr.policies.remind', $policy) }}" class="row" data-confirm="Remind everyone who has not signed {{ $policy->title }}?">
                        @csrf
                        <button type="submit" @disabled($count['signed'] === $count['for'])>Remind everyone who has not signed</button>
                    </form>
                @endif

                @if ($policy->requires_signature)
                    <p><a href="{{ route('hr.policies.people', $policy) }}">Who has signed and who has not</a> <span class="meta">({{ $count['for'] - $count['signed'] }} still to sign{{ $wholeGroup ? '' : ', among the people you look after' }})</span></p>
                @endif

                <details>
                    <summary>Versions ({{ $policy->versions->count() }})</summary>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Version</th><th>In force from</th><th>Uploaded on</th><th>PDF</th><th></th></tr></thead>
                            <tbody>
                                @foreach ($policy->versions as $version)
                                    <tr>
                                        <td>{{ $version->version_label }}</td>
                                        <td>{{ $version->effective_on->format('j M Y') }}</td>
                                        <td>{{ $version->created_at?->format('j M Y') }}</td>
                                        <td>
                                            @if ($version->document)
                                                <a href="{{ route('hr.policies.open', $version) }}" target="_blank" rel="noopener">Open</a> · <a href="{{ route('hr.policies.download', $version) }}">Download</a>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td>@if ($version->id === $policy->current_version_id)<span class="pill pill-green">In force</span>@else<span class="pill pill-gray">History</span>@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>

                @if ($keepsThis)
                <details class="hr-action">
                    <summary>Change the details or upload a new version</summary>
                    <form method="POST" action="{{ route('hr.policies.update', $policy) }}" enctype="multipart/form-data">
                        @csrf @method('PUT')
                        @include('hr.policies._fields', ['policy' => $policy])
                        <button type="submit" class="primary">Save</button>
                        @if ($policy->requires_signature)<span class="meta">Uploading a new version asks everyone it is for to sign again.</span>@endif
                    </form>
                </details>

                <form method="POST" action="{{ route('hr.policies.archive', $policy) }}" class="row" @if (! $policy->isArchived()) data-confirm="Archive {{ $policy->title }}? Nobody will be asked to read or sign it. Signatures already given are kept." @endif>
                    @csrf @method('PUT')
                    <input type="hidden" name="archived" value="{{ $policy->isArchived() ? 0 : 1 }}">
                    <button type="submit">{{ $policy->isArchived() ? 'Put back in the library' : 'Archive' }}</button>
                </form>
                @else
                    <p class="meta">This policy is the whole group's, kept by group HR. You follow who has signed it among the people you look after.</p>
                @endif
            </div>
        @endforeach
    @endif
</x-layouts.app>
