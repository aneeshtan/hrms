{{-- The optional sections of HR Centre, which HR for the whole group turns on and off. --}}
@php
    $sections = app(\App\Hr\HrSections::class);
@endphp
<div class="card" id="sections">
    <h2>Sections in use</h2>
    <p class="muted">Turn off what the company does not use: it leaves the sidebar and HR Centre for everyone. Nothing recorded in a section is removed, and turning it on again brings it all back.</p>
    <form method="POST" action="{{ route('hr.setup.sections') }}">
        @csrf @method('PUT')
        <div class="scroll">
            <table>
                <thead><tr><th>On</th><th>Section</th><th>What it covers</th></tr></thead>
                <tbody>
                    @foreach (\App\Hr\HrSections::SECTIONS as $key => $section)
                        <tr>
                            <td><input type="checkbox" id="section-{{ $key }}" name="on[]" value="{{ $key }}" @checked($sections->isOn($key))></td>
                            <td><label for="section-{{ $key }}">{{ $section['label'] }}</label></td>
                            <td class="muted">{{ $section['about'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <button type="submit" class="primary" style="margin-top:10px">Save sections</button>
    </form>
</div>
