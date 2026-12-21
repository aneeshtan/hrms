{{-- Whose data an API client or webhook endpoint reaches: the whole group, one country, or one company with its
     branches, read the way an HR access grant is. --}}
<div class="fields">
    <div class="field">
        <label for="{{ $prefix }}-level">Whose data</label>
        <select id="{{ $prefix }}-level" name="data_level" required>
            @foreach ($levels as $value => $label)
                <option value="{{ $value }}" @selected(old('data_level', 'group') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="{{ $prefix }}-country">Country, when one country</label>
        <select id="{{ $prefix }}-country" name="data_country">
            <option value="">Choose</option>
            @foreach ($countries as $country)
                <option value="{{ $country }}" @selected(old('data_country') === $country)>{{ $country }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="{{ $prefix }}-company">Company, when one company</label>
        <select id="{{ $prefix }}-company" name="data_company_id">
            <option value="">Choose</option>
            @foreach ($companies as $company)
                <option value="{{ $company->id }}" @selected((string) old('data_company_id') === (string) $company->id)>{{ $company->name }} ({{ $company->country }})</option>
            @endforeach
        </select>
    </div>
</div>
