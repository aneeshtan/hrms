{{-- The kinds of document HR records an expiry date for: for everywhere (group HR) or for one country (HR for that whole country). --}}
@php
    $keepable = fn ($kind): bool => $kind->country === null ? $mayKeepGlobalKinds : in_array($kind->country, $kindCountries, true);
    $shown = $documentKinds->filter(fn ($kind): bool => $kind->country === null || $mayKeepGlobalKinds || in_array($kind->country, $kindCountries, true));
@endphp
<div class="card" id="document-kinds">
    <h2>Kinds of document</h2>
    <p class="muted">The identity and work documents HR records with an expiry date. A kind for everywhere applies to everyone; a country's kind only to people placed in that country. Warnings go out 60, 30 and 7 days before expiry, starting no earlier than the kind's alert days.</p>
    <div class="scroll">
        <table>
            <thead><tr><th>Kind</th><th>Where</th><th>Alert days</th><th>Everyone needs one</th><th>In use</th><th></th></tr></thead>
            <tbody>
                @foreach ($shown as $kind)
                    <tr>
                        @if ($keepable($kind))
                            <td colspan="6">
                                <form method="POST" action="{{ route('hr.setup.document-kinds.update', $kind) }}" class="row" style="gap:10px;align-items:flex-end;flex-wrap:wrap">
                                    @csrf @method('PUT')
                                    <div class="field" style="margin:0"><label for="kind-label-{{ $kind->id }}">Kind</label><input id="kind-label-{{ $kind->id }}" name="label" value="{{ $kind->label }}" maxlength="80" required></div>
                                    <span>{{ $kind->country ?? 'Everywhere' }}</span>
                                    <div class="field" style="margin:0"><label for="kind-days-{{ $kind->id }}">Alert days</label><input id="kind-days-{{ $kind->id }}" name="alert_days" type="number" min="1" max="365" value="{{ $kind->alert_days }}" required style="width:6em"></div>
                                    <label><input type="hidden" name="is_mandatory" value="0"><input type="checkbox" name="is_mandatory" value="1" @checked($kind->is_mandatory)> Everyone needs one</label>
                                    <label><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked($kind->is_active)> In use</label>
                                    <button type="submit">Save</button>
                                </form>
                            </td>
                        @else
                            <td>{{ $kind->label }}</td>
                            <td>{{ $kind->country ?? 'Everywhere' }}</td>
                            <td>{{ $kind->alert_days }}</td>
                            <td>{{ $kind->is_mandatory ? 'Yes' : 'No' }}</td>
                            <td>{{ $kind->is_active ? 'Yes' : 'No' }}</td>
                            <td></td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($mayKeepGlobalKinds || $kindCountries !== [])
        <details class="hr-action">
            <summary>Add a kind of document</summary>
            <form method="POST" action="{{ route('hr.setup.document-kinds.store') }}">
                @csrf
                <div class="fields">
                    <div class="field"><label for="kind-new-label">Kind</label><input id="kind-new-label" name="label" maxlength="80" required placeholder="Resident card"></div>
                    <div class="field">
                        <label for="kind-new-country">Where</label>
                        <select id="kind-new-country" name="country">
                            @if ($mayKeepGlobalKinds)<option value="">Everywhere</option>@endif
                            @foreach ($kindCountries as $country)<option value="{{ $country }}">{{ $country }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field"><label for="kind-new-days">Alert days</label><input id="kind-new-days" name="alert_days" type="number" min="1" max="365" value="60" required></div>
                </div>
                <p><label><input type="checkbox" name="is_mandatory" value="1"> Everyone it applies to needs one</label></p>
                <p class="muted">A new kind is listed and warned about here at once. Recording a document of a new kind on a person's file needs a later update of the document pages.</p>
                <button type="submit" class="primary">Add</button>
            </form>
        </details>
    @endif
</div>
