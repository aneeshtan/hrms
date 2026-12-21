{{-- Picks a company and a month for the page it is on. Expects $companies, $company and $month. --}}
<form method="GET" action="{{ url()->current() }}" class="row" style="gap:6px;align-items:end;flex-wrap:wrap">
    <div class="field">
        <label for="pick-company">Company</label>
        <select id="pick-company" name="company">
            @foreach ($companies as $choice)
                <option value="{{ $choice->id }}" @selected($company?->id === $choice->id)>{{ $choice->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="pick-month">Month</label><input id="pick-month" name="month" type="month" value="{{ $month->format('Y-m') }}"></div>
    <button type="submit">Show</button>
</form>
