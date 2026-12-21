@php
    use App\Hr\Rewards\SalaryRanges;
    use App\Models\HrCompany;
    use App\Models\HrSalaryRangeSet;
@endphp
<x-layouts.app title="{{ $set->name }}">
    @include('hr.rewards.partials.top', ['heading' => $set->name, 'intro' => 'Monthly salary ranges by grade from '.$set->effective_on->format('j M Y').'. A range for one company wins over the one for the whole group.'])

    <div class="card">
        <p>
            <span class="pill {{ $set->isApproved() ? 'pill-green' : 'pill-amber' }}">{{ HrSalaryRangeSet::STATUSES[$set->status] ?? $set->status }}</span>
            For {{ $set->company_kind ? strtolower(HrCompany::KINDS[$set->company_kind] ?? $set->company_kind).' only' : 'every company and branch' }}{{ $set->city_tier ? ', city tier '.$set->city_tier : '' }}.
            Prepared by {{ $set->preparer?->name ?? '—' }}.@if ($set->isApproved()) Approved by {{ $set->approver?->name ?? '—' }} on {{ $set->approved_at?->format('j M Y') }}.@endif
        </p>
        @if (! $set->isApproved())
            @if ($mayApprove)
                <form method="POST" action="{{ route('hr.rewards.range-sets.approve', $set) }}" data-confirm="Approve {{ $set->name }}? From {{ $set->effective_on->format('j M Y') }} its ranges are the ones in force, and it no longer changes.">
                    @csrf
                    <button type="submit" class="primary">Approve this set</button>
                </form>
            @else
                <p class="meta">You prepared this set, so someone else in HR, or an administrator, approves it.</p>
                <form method="POST" action="{{ route('hr.rewards.range-sets.submit', $set) }}">
                    @csrf
                    <button type="submit">Ask for approval</button>
                </form>
            @endif
        @endif
    </div>

    <div class="card" id="ranges">
        <h2>Ranges ({{ $ranges->count() }})</h2>
        @if ($ranges->isEmpty())
            <p class="muted">No ranges yet. Add them below, one at a time or from a CSV file.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Grade</th><th>Company</th><th>City tier</th><th>Currency</th><th>Minimum</th><th>Midpoint</th><th>Maximum</th>@unless ($set->isApproved())<th></th>@endunless</tr></thead>
                    <tbody>
                        @foreach ($ranges as $range)
                            <tr>
                                <td>{{ $range->grade?->code ?? '—' }} {{ $range->grade?->name }}</td>
                                <td>{{ $range->company?->name ?? 'Whole group' }}</td>
                                <td>{{ $range->city_tier ?? '—' }}</td>
                                <td>{{ $range->currency }}</td>
                                <td>{{ number_format((float) $range->min_monthly, 2) }}</td>
                                <td>{{ number_format((float) $range->mid_monthly, 2) }}</td>
                                <td>{{ number_format((float) $range->max_monthly, 2) }}</td>
                                @unless ($set->isApproved())
                                    <td>
                                        <form method="POST" action="{{ route('hr.rewards.ranges.destroy', $range) }}" data-confirm="Remove this range?">
                                            @csrf @method('DELETE')
                                            <button type="submit">Remove</button>
                                        </form>
                                    </td>
                                @endunless
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @unless ($set->isApproved())
            <details class="hr-action" @if ($ranges->isEmpty()) open @endif>
                <summary>Add or replace a range</summary>
                <form method="POST" action="{{ route('hr.rewards.ranges.store', $set) }}">
                    @csrf
                    <div class="fields">
                        <div class="field">
                            <label for="range-grade">Grade</label>
                            <select id="range-grade" name="grade_id" required>
                                @foreach ($grades as $grade)
                                    <option value="{{ $grade->id }}" @selected((int) old('grade_id') === $grade->id)>{{ $grade->code }} {{ $grade->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="range-company">Company</label>
                            <select id="range-company" name="company_id">
                                @if ($mayGroup)<option value="">Whole group</option>@endif
                                @foreach ($companies as $company)
                                    <option value="{{ $company->id }}" @selected((int) old('company_id') === $company->id)>{{ $company->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="range-tier">City tier (optional)</label><input id="range-tier" name="city_tier" maxlength="20" value="{{ old('city_tier', $set->city_tier) }}"></div>
                        <div class="field"><label for="range-currency">Currency</label><input id="range-currency" name="currency" minlength="3" maxlength="3" value="{{ old('currency', 'USD') }}" required></div>
                        <div class="field"><label for="range-min">Minimum a month</label><x-hr.money-input id="range-min" name="min" :value="old('min')" :currency="old('currency', 'USD')" currency-from="#range-currency" required /></div>
                        <div class="field"><label for="range-mid">Midpoint a month</label><x-hr.money-input id="range-mid" name="mid" :value="old('mid')" :currency="old('currency', 'USD')" currency-from="#range-currency" required /></div>
                        <div class="field"><label for="range-max">Maximum a month</label><x-hr.money-input id="range-max" name="max" :value="old('max')" :currency="old('currency', 'USD')" currency-from="#range-currency" required /></div>
                    </div>
                    <button type="submit" class="primary">Save range</button>
                </form>
            </details>

            <details class="hr-action" id="upload" @if ($checked !== null) open @endif>
                <summary>Upload ranges from a CSV file</summary>
                <p class="meta">Columns: {{ implode(', ', SalaryRanges::COLUMNS) }}. grade_code is the grade's code; company is a company or branch name, empty for the whole group. <a href="{{ route('hr.rewards.range-sets.template') }}">Download the template</a>. The file is checked first and nothing is saved until you confirm.</p>
                <form method="POST" action="{{ route('hr.rewards.range-sets.check', $set) }}" enctype="multipart/form-data">
                    @csrf
                    <div class="fields">
                        <div class="field"><label for="range-file">CSV file</label><input id="range-file" name="file" type="file" accept=".csv,text/csv" required></div>
                    </div>
                    <button type="submit" class="primary">Check the file</button>
                </form>
            </details>
        @endunless
    </div>

    @if ($checked !== null)
        @include('hr.rewards.partials.check-result', ['count' => count($checked['ranges']), 'what' => count($checked['ranges']) === 1 ? 'range' : 'ranges', 'applyRoute' => route('hr.rewards.range-sets.apply', $set)])
    @endif
</x-layouts.app>
