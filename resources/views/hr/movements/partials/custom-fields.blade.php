{{-- Added to the Organisation page: the extra fields HR adds to staff files. Expects $companies. --}}
@php
    use App\Hr\Movements\CustomFields;
    use App\Models\HrCustomField;

    $customFields = app(CustomFields::class)->all();
@endphp
<div class="card" id="custom-fields">
    <h2>Extra staff file fields ({{ $customFields->count() }})</h2>
    <p class="muted">Details a country or company needs on every file, for example Emirates ID in the UAE, PF/UAN in India, SNILS in Russia or CPF in Brazil. Limit a field to a country or a company and only people employed there are asked for it. A private field is seen only by HR and the person themselves. Values are filled in on each person's file.</p>
    @if ($customFields->isNotEmpty())
        <div class="scroll">
            <table>
                <thead><tr><th>Label</th><th>Key</th><th>Kind</th><th>Country</th><th>Company</th><th>Private</th><th>Required</th><th>Order</th><th>Status</th></tr></thead>
                <tbody>
                    @foreach ($customFields as $field)
                        <tr>
                            <td><a href="#custom-field-{{ $field->id }}">{{ $field->label }}</a></td>
                            <td>{{ $field->key }}</td>
                            <td>{{ HrCustomField::TYPES[$field->type] ?? $field->type }}@if ($field->type === 'choice'): {{ implode(', ', $field->options ?? []) }}@endif</td>
                            <td>{{ $field->country ?? 'All' }}</td>
                            <td>{{ $field->company?->name ?? 'All' }}</td>
                            <td>{{ $field->is_sensitive ? 'Yes' : 'No' }}</td>
                            <td>{{ $field->is_required ? 'Yes' : 'No' }}</td>
                            <td>{{ $field->sort_order }}</td>
                            <td><span class="pill {{ $field->is_active ? 'pill-green' : 'pill-gray' }}">{{ $field->is_active ? 'Active' : 'Not active' }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="muted">No extra fields yet.</p>
    @endif

    @foreach ($customFields as $field)
        <details class="hr-action" id="custom-field-{{ $field->id }}">
            <summary>Change {{ $field->label }}</summary>
            <form method="POST" action="{{ route('hr.custom-fields.update', $field) }}">
                @csrf @method('PUT')
                @include('hr.movements.partials.custom-field-fields', ['field' => $field, 'key' => 'f'.$field->id])
                <button type="submit" class="primary">Save {{ $field->label }}</button>
            </form>
        </details>
    @endforeach

    <details class="hr-action">
        <summary>Add a field</summary>
        <form method="POST" action="{{ route('hr.custom-fields.store') }}">
            @csrf
            @include('hr.movements.partials.custom-field-fields', ['field' => null, 'key' => 'new'])
            <button type="submit" class="primary">Add field</button>
        </form>
    </details>
</div>
