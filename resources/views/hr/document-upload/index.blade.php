@php
    use App\Hr\DocumentKind;
    use App\Hr\DocumentUpload\BulkDocuments;

    $unmatched = $uploads->whereNull('user_id')->count();
@endphp
<x-layouts.app title="Upload staff documents">
    @include('hr.partials.nav')
    <h1>Upload staff documents</h1>
    <p class="muted">Upload many passport, visa, Emirates ID, labour card and insurance scans at once. Each file is read for whose it is and what it is; you check the list, then file them on the employee records. <a href="{{ route('hr.index') }}#tab-people">Back to People</a></p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error') || session('hr_refused'))
        <ul class="errors" role="alert">
            @if (session('hr_error'))<li>{{ session('hr_error') }}</li>@endif
            @foreach (session('hr_refused', []) as $refused)<li>Not taken: {{ $refused }}</li>@endforeach
        </ul>
    @endif

    <div class="card" id="upload">
        <h2>1. Choose the files</h2>
        <p>Name each file <strong>employee number or email name</strong>, then <strong>kind</strong>, then the <strong>expiry date</strong> if there is one, separated by <code>_</code>, <code>-</code> or a space. Capitals do not matter.</p>
        <ul class="muted">
            <li><code>AE0012_passport_2030-05-31.pdf</code>: employee AE0012, passport expiring 31 May 2030</li>
            <li><code>sami.k-eid-2027-01-15.jpg</code>: the person whose email starts sami.k@, Emirates ID</li>
            <li><code>AE0040 visa.png</code>: visa, expiry date to fill in below</li>
            <li><code>AE0040_offer_letter.pdf</code>: an unknown kind is kept as other document</li>
        </ul>
        <p class="muted">Kinds: passport or pp; visa or residence; eid, emiratesid or emirates_id; labour, labor or labour_card; insurance, medical or medical_insurance. PDF, JPG or PNG, up to {{ BulkDocuments::MAX_FILES }} files at a time, each up to {{ (int) round(config('hr.documents.max_bytes') / 1048576) }} MB. Files not filed within {{ BulkDocuments::KEEP_DAYS }} days are deleted.</p>
        <form method="POST" action="{{ route('hr.document-upload.store') }}" enctype="multipart/form-data" class="row">
            @csrf
            <input type="file" name="files[]" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" multiple required aria-label="Document scans">
            <button type="submit" class="primary">Upload and read the names</button>
        </form>
    </div>

    <div class="card" id="review">
        <h2>2. Check and file ({{ $uploads->count() }})</h2>
        @if ($uploads->isEmpty())
            <p class="muted">Nothing waiting. Files you upload appear here to check before they are filed.</p>
        @else
            <p class="muted">
                Pick the person where none was found{{ $unmatched > 0 ? ' ('.$unmatched.' '.($unmatched === 1 ? 'row' : 'rows').' highlighted)' : '' }}.
                Passports, visas, Emirates IDs, labour cards and insurance need an expiry date. A new document replaces the one of the same kind on file; other documents are kept side by side.
                You cannot file documents on your own record here: ask another HR holder.
            </p>
            <form method="POST" action="{{ route('hr.document-upload.update') }}" id="file-documents">
                @csrf
                @method('PUT')
            </form>
            <div class="scroll">
                <table>
                    <thead><tr><th>File</th><th>Person</th><th>Kind</th><th>Expires on</th><th>Document no.</th><th>Note</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($uploads as $upload)
                            @php $field = 'rows['.$upload->id.']'; @endphp
                            <tr @if ($upload->user_id === null) style="background: var(--amber-50, #fffbeb)" @endif>
                                <td>
                                    {{ $upload->document?->original_name }}
                                    @if ($upload->document)<br><a href="{{ route('documents.view', $upload->document_id) }}" target="_blank" rel="noopener">Open</a>@endif
                                </td>
                                <td>
                                    <select name="{{ $field }}[user_id]" form="file-documents" data-search aria-label="Person for {{ $upload->document?->original_name }}">
                                        <option value="">Pick the person</option>
                                        @foreach ($people as $person)
                                            <option value="{{ $person->id }}" @selected($upload->user_id === $person->id)>{{ $person->name }}@if ($person->employeeProfile?->employee_no) ({{ $person->employeeProfile->employee_no }})@endif</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td>
                                    <select name="{{ $field }}[kind]" form="file-documents" aria-label="Kind">
                                        @foreach (DocumentKind::cases() as $kind)
                                            <option value="{{ $kind->value }}" @selected($upload->kind === $kind)>{{ $kind->label() }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td><input type="date" name="{{ $field }}[expires_on]" form="file-documents" value="{{ $upload->expires_on?->toDateString() }}" aria-label="Expires on"></td>
                                <td><input type="text" name="{{ $field }}[number]" form="file-documents" value="{{ $upload->number }}" maxlength="60" aria-label="Document number" placeholder="Optional"></td>
                                <td>
                                    @if ($upload->note)<span class="pill pill-amber">{{ $upload->note }}</span>@endif
                                    @if ($upload->expires_on && $upload->expires_on->lt($today))<span class="pill pill-red">Already expired</span>@endif
                                </td>
                                <td><button type="submit" form="discard-{{ $upload->id }}">Discard</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @foreach ($uploads as $upload)
                <form method="POST" action="{{ route('hr.document-upload.destroy', $upload) }}" id="discard-{{ $upload->id }}" data-confirm="Discard {{ $upload->document?->original_name }}? The file is deleted.">
                    @csrf
                    @method('DELETE')
                </form>
            @endforeach
            <p><button type="submit" form="file-documents" class="primary">File the documents</button></p>
        @endif
    </div>
</x-layouts.app>
