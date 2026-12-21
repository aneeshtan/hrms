@php
    use App\Hr\Reports\BulkUpload;

    $problems = $checked['errors'] ?? $applied['errors'] ?? [];
    $people = fn (int $count): string => $count.' '.($count === 1 ? 'person' : 'people');
    $rowsWord = fn (int $count): string => $count.' '.($count === 1 ? 'row' : 'rows');
@endphp
<x-layouts.app title="Upload employee files">
    @include('hr.partials.nav')
    <h1>Upload employee files</h1>
    <p class="muted"><a href="{{ route('hr.reports.index') }}">Reports</a> · Fill many employee files from one CSV file instead of opening each person.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card">
        <h2>1. Download a template and fill it in</h2>
        <p class="muted">An upload never creates an account. Each row is matched to a person's existing {{ app(\App\Branding\Branding::class)->productName() }} account by email, so add the account on the Staff accounts page first. An empty cell leaves what is on the file as it is.</p>
        <div class="scroll">
            <table>
                <thead><tr><th>File</th><th>What it does</th><th>Columns</th><th></th></tr></thead>
                <tbody>
                    <tr>
                        <td>New joiners</td>
                        <td>Fills the employee file of people who have just joined.</td>
                        <td>{{ implode(', ', BulkUpload::COLUMNS['joiners']) }}</td>
                        <td><a href="{{ route('hr.reports.upload.template', 'joiners') }}">Download template</a></td>
                    </tr>
                    <tr>
                        <td>Changes</td>
                        <td>Changes the cells you fill in for people already on file.</td>
                        <td>{{ implode(', ', BulkUpload::COLUMNS['changes']) }}</td>
                        <td><a href="{{ route('hr.reports.upload.template', 'changes') }}">Download template</a></td>
                    </tr>
                    <tr>
                        <td>Leavers</td>
                        <td>Records the last working day and why the person left.</td>
                        <td>{{ implode(', ', BulkUpload::COLUMNS['leavers']) }}</td>
                        <td><a href="{{ route('hr.reports.upload.template', 'leavers') }}">Download template</a></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <ul class="muted">
            <li>Dates: YYYY-MM-DD or DD/MM/YYYY.</li>
            <li>company: the name of a confirmed company or branch on Organisation. grade and cost_centre: their codes. manager_email: the manager's account email.</li>
            <li>employment_type: employee, consultant or labour. exit_type: resignation, termination, end of contract or other. rehire_eligible: yes or no.</li>
            <li>Leave employee_no empty to give a person placed in a company that company's next number.</li>
            <li>Up to {{ number_format(BulkUpload::MAX_ROWS) }} rows in one file. Pay and bank details are not uploaded here; they are kept on each person's file.</li>
        </ul>
    </div>

    <div class="card" id="check">
        <h2>2. Check the file</h2>
        <p class="muted">Checking reads every row and lists what is wrong with it. Nothing is saved at this step.</p>
        <form method="POST" action="{{ route('hr.reports.upload.check') }}" enctype="multipart/form-data">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="upload-kind">Kind of file</label>
                    <select id="upload-kind" name="kind" required>
                        @foreach (BulkUpload::KINDS as $key => $label)
                            <option value="{{ $key }}" @selected(old('kind', $kind) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="upload-file">CSV file</label>
                    <input id="upload-file" name="file" type="file" accept=".csv,text/csv" required>
                </div>
            </div>
            <button type="submit" class="primary">Check the file</button>
        </form>
    </div>

    @if ($checked !== null)
        <div class="card" id="result">
            <h2>3. Result of the check: {{ strtolower(BulkUpload::KINDS[$kind]) }}</h2>
            <p>
                <span class="pill pill-gray">{{ $rowsWord($checked['total']) }} read</span>
                <span class="pill {{ $checked['changes'] === [] ? 'pill-gray' : 'pill-green' }}">{{ $people(count($checked['changes'])) }} would change</span>
                @if ($checked['unchanged'] > 0)<span class="pill pill-gray">{{ $checked['unchanged'] }} already up to date</span>@endif
                @if ($checked['with_errors'] > 0)<span class="pill pill-red">{{ $rowsWord($checked['with_errors']) }} with a problem</span>@endif
            </p>
            <p class="muted">Nothing has been saved yet.</p>

            @if ($checked['changes'] !== [])
                <details>
                    <summary>Who would change ({{ count($checked['changes']) }})</summary>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Row</th><th>Name</th><th>Columns that change</th></tr></thead>
                            <tbody>
                                @foreach ($checked['changes'] as $change)
                                    <tr><td>{{ $change['row'] }}</td><td>{{ $change['name'] }}</td><td>{{ implode(', ', $change['columns']) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif

            @if ($token !== null)
                <form method="POST" action="{{ route('hr.reports.upload.apply') }}" data-confirm="Save the changes for {{ $people(count($checked['changes'])) }}?{{ $checked['with_errors'] > 0 ? ' The '.$rowsWord($checked['with_errors']).' with a problem will be left out.' : '' }}">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <button type="submit" class="primary">Apply to {{ $people(count($checked['changes'])) }}</button>
                    <span class="muted">
                        @if ($checked['with_errors'] > 0)The rows with a problem are left out; correct them and upload them again.@endif
                        The checked file is held for 20 minutes.
                    </span>
                </form>
            @else
                <p class="muted">There is nothing to apply. Correct the file and check it again.</p>
            @endif
        </div>
    @endif

    @if ($problems !== [])
        <div class="card" id="problems">
            <h2>Problems in the file ({{ count($problems) }})</h2>
            <p class="muted">Row 1 is the line of column names, so the first person is on row 2.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Row</th><th>Column</th><th>Problem</th></tr></thead>
                    <tbody>
                        @foreach ($problems as $problem)
                            <tr><td>{{ $problem['row'] }}</td><td>{{ $problem['column'] }}</td><td>{{ $problem['problem'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</x-layouts.app>
